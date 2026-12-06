<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

use App\Exception\ControlFlowException;

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

function config_store_conn(): ?\PgSql\Connection
{
    static $conn = null;
    static $failed = false;

    if ($conn !== null && @pg_connection_status($conn) !== PGSQL_CONNECTION_OK) {
        $conn = null;
    }
    if ($conn === null && !$failed) {
        try {
            $conn = db_connect();
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            $failed = true;
        }
    }
    return $conn;
}

function config_valid_key(string $key): bool
{
    return preg_match('/^[a-z0-9_]{1,64}$/', $key) === 1;
}

const CONFIG_CACHE_ABSENT = ['spw_absent' => true];

function config_cache_key(string $key): string
{
    $databaseConfig = db_config();
    $installationPath = realpath(dirname(__DIR__)) ?: dirname(__DIR__);
    $namespace = hash('sha256', implode("\0", [
        $installationPath,
        (string) ($databaseConfig['host'] ?? DB_HOST),
        (string) ($databaseConfig['port'] ?? DB_PORT),
        (string) ($databaseConfig['dbname'] ?? DB_NAME),
        (string) ($databaseConfig['user'] ?? DB_USER),
        (string) ($databaseConfig['schema'] ?? DB_SCHEMA),
    ]));

    return 'spw_cfg:' . $namespace . ':' . $key;
}

function config_cache(string $key, ?array $row = null, bool $write = false, int $ttlSeconds = 300): ?array
{
    static $cache = [];
    $apcuKey = config_cache_key($key);
    if ($write) {
        $cache[$key] = $row;
        if ($row === null) {
            if (function_exists('apcu_delete')) {
                apcu_delete($apcuKey);
            }
        } elseif (function_exists('apcu_store')) {
            apcu_store($apcuKey, $row, $ttlSeconds);
        }
        return $row;
    }
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    if (function_exists('apcu_fetch')) {
        $cachedEntry = apcu_fetch($apcuKey, $success);
        if ($success && is_array($cachedEntry)) {
            $cache[$key] = $cachedEntry;
            return $cachedEntry;
        }
    }
    return null;
}

function config_get_row(string $key, int $absentTtl = 0): ?array
{
    if (!config_valid_key($key)) {
        return null;
    }
    $cached = config_cache($key);
    if ($cached !== null) {
        return $cached === CONFIG_CACHE_ABSENT ? null : $cached;
    }

    $conn = config_store_conn();
    if ($conn !== null) {
        $configTable = sys_table('config');
        $result = @pg_query_params(
            $conn,
            "SELECT value, version FROM $configTable WHERE config_key = \$1",
            [$key]
        );
        if ($result !== false) {
            $dbRow = pg_fetch_assoc($result);
            pg_free_result($result);
            if ($dbRow !== false && $dbRow !== null) {
                $decoded = json_decode((string) $dbRow['value'], true);
                if (is_array($decoded)) {
                    $row = ['value' => $decoded, 'version' => (int) $dbRow['version']];
                    return config_cache($key, $row, true);
                }
            }
            if ($absentTtl > 0) {
                config_cache($key, CONFIG_CACHE_ABSENT, true, $absentTtl);
            }
        }
    }
    return null;
}

function config_get(string $key, int $absentTtl = 0): ?array
{
    $row = config_get_row($key, $absentTtl);
    return $row['value'] ?? null;
}

function config_save(string $key, array $data, ?int $expectedVersion = null, ?int $userId = null): array
{
    if (!config_valid_key($key)) {
        return ['status' => 'error', 'error' => 'Invalid config key'];
    }
    $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return ['status' => 'error', 'error' => 'Config not serializable'];
    }
    if (defined('CONFIG_FILE_MAX_BYTES') && strlen($json) > CONFIG_FILE_MAX_BYTES) {
        return ['status' => 'error', 'error' => 'Config too large'];
    }

    $conn = config_store_conn();
    if ($conn === null) {
        return ['status' => 'error', 'error' => 'Database unavailable'];
    }
    $configTable = sys_table('config');
    $configLogTable    = sys_table('config_log');

    if (!@pg_query($conn, 'BEGIN')) {
        return ['status' => 'error', 'error' => 'Database error'];
    }
    try {
        $result = @pg_query_params(
            $conn,
            "SELECT value, version FROM $configTable WHERE config_key = \$1 FOR UPDATE",
            [$key]
        );
        if ($result === false) {
            error_log('[config_store] select failed (' . $key . '): ' . pg_last_error($conn));
            throw new RuntimeException('config_save: select failed');
        }
        $current = pg_fetch_assoc($result);
        pg_free_result($result);

        $oldJson = null;
        if ($current !== false && $current !== null) {
            if ($expectedVersion !== null && (int) $current['version'] !== $expectedVersion) {
                pg_query($conn, 'ROLLBACK');
                return ['status' => 'conflict'];
            }
            $oldJson    = (string) $current['value'];
            $newVersion = (int) $current['version'] + 1;
            $success = @pg_query_params(
                $conn,
                "UPDATE $configTable SET value = \$2::jsonb, version = \$3, updated_by = \$4, updated_at = now()
                 WHERE config_key = \$1",
                [$key, $json, $newVersion, $userId]
            );
        } else {
            if ($expectedVersion !== null && $expectedVersion !== 0) {
                pg_query($conn, 'ROLLBACK');
                return ['status' => 'conflict'];
            }
            $newVersion = 1;
            $success = @pg_query_params(
                $conn,
                "INSERT INTO $configTable (config_key, value, version, updated_by) VALUES (\$1, \$2::jsonb, 1, \$3)",
                [$key, $json, $userId]
            );
        }
        if (!$success) {
            error_log('[config_store] write failed (' . $key . '): ' . pg_last_error($conn));
            throw new RuntimeException('config_save: write failed');
        }

        $logOk = @pg_query_params(
            $conn,
            "INSERT INTO $configLogTable (config_key, old_value, new_value, changed_by)
             VALUES (\$1, \$2::jsonb, \$3::jsonb, \$4)",
            [$key, $oldJson, $json, $userId]
        );
        if (!$logOk) {
            error_log('[config_store] log insert failed (' . $key . '): ' . pg_last_error($conn));
            throw new RuntimeException('config_save: log failed');
        }
        if (!@pg_query($conn, 'COMMIT')) {
            error_log('[config_store] commit failed (' . $key . '): ' . pg_last_error($conn));
            throw new RuntimeException('config_save: commit failed');
        }
    } catch (ControlFlowException $signal) {
        throw $signal;
    } catch (Throwable $exception) {
        @pg_query($conn, 'ROLLBACK');
        error_log('[config_store] ' . $exception->getMessage());
        return ['status' => 'error', 'error' => 'Database error'];
    }

    config_cache($key, ['value' => $data, 'version' => $newVersion], true);
    return ['status' => 'ok', 'version' => $newVersion];
}

function config_delete(string $key, ?int $userId = null): bool
{
    if (!config_valid_key($key)) {
        return false;
    }
    $conn = config_store_conn();
    if ($conn === null) {
        return false;
    }
    $configTable = sys_table('config');
    $configLogTable    = sys_table('config_log');

    $result = @pg_query_params(
        $conn,
        "DELETE FROM $configTable WHERE config_key = \$1 RETURNING value",
        [$key]
    );
    if ($result === false) {
        return false;
    }
    $deleted = pg_fetch_assoc($result);
    pg_free_result($result);
    config_cache($key, null, true);
    if ($deleted === false || $deleted === null) {
        return false;
    }
    @pg_query_params(
        $conn,
        "INSERT INTO $configLogTable (config_key, old_value, new_value, changed_by)"
        . " VALUES (\$1, \$2::jsonb, NULL, \$3)",
        [$key, (string) $deleted['value'], $userId]
    );
    return true;
}
