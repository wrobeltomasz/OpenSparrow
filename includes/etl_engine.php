<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

use App\Exception\ControlFlowException;

require_once __DIR__ . '/db.php';

function etl_source_drivers(): array
{
    return ['mysql' => 3306, 'mariadb' => 3306, 'pgsql' => 5432, 'sqlite' => 0, 'csv_ftp' => 21];
}

function etl_source_is_file_driver(string $driver): bool
{
    return $driver === 'sqlite';
}

function etl_source_is_remote_file_driver(string $driver): bool
{
    return $driver === 'csv_ftp';
}

function etl_ftp_connect(array $conn, string $logTag = 'etl'): ?\FTP\Connection
{
    if (!function_exists('ftp_connect')) {
        error_log('[' . $logTag . '][etl][csv_ftp] PHP ext-ftp is not available on this server.');
        return null;
    }
    $host     = trim((string)($conn['host'] ?? ''));
    $user     = trim((string)($conn['user'] ?? ''));
    if ($host === '' || $user === '') {
        return null;
    }
    $port     = (int)($conn['port'] ?? 0) ?: 21;
    $pass     = (string)($conn['password'] ?? '');
    $protocol = strtolower(trim((string)($conn['protocol'] ?? 'ftp')));
    $timeout  = 10;

    $ftpConnection = ($protocol === 'ftps' && function_exists('ftp_ssl_connect'))
        ? @ftp_ssl_connect($host, $port, $timeout)
        : @ftp_connect($host, $port, $timeout);
    if ($ftpConnection === false) {
        error_log('[' . $logTag . '][etl][csv_ftp] Could not connect to ' . $host . ':' . $port);
        return null;
    }
    if (!@ftp_login($ftpConnection, $user, $pass)) {
        error_log('[' . $logTag . '][etl][csv_ftp] Login failed for user ' . $user);
        @ftp_close($ftpConnection);
        return null;
    }
    @ftp_pasv($ftpConnection, ($conn['passive_mode'] ?? true) !== false);

    $remoteDirectory = trim((string)($conn['remote_dir'] ?? ''));
    if ($remoteDirectory !== '' && !@ftp_chdir($ftpConnection, $remoteDirectory)) {
        error_log('[' . $logTag . '][etl][csv_ftp] Could not change to directory ' . $remoteDirectory);
        @ftp_close($ftpConnection);
        return null;
    }
    return $ftpConnection;
}

function etl_parse_csv_stream($handle, string $delimiter = ',', bool $hasHeader = true, ?int $limit = null): array
{
    $rows   = [];
    $header = null;
    while (($data = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
        if ($header === null) {
            if ($hasHeader) {
                $header = array_map(static fn($headerCell) => trim((string)$headerCell), $data);
                continue;
            }
            $header = array_map('strval', array_keys($data));
        }
        $row = [];
        foreach ($header as $columnIndex => $columnName) {
            $row[$columnName] = $data[$columnIndex] ?? null;
        }
        $rows[] = $row;
        if ($limit !== null && count($rows) >= $limit) {
            break;
        }
    }
    return $rows;
}

function etl_fetch_csv_rows(array $conn, string $logTag = 'etl', ?int $limit = null): ?array
{
    $fileName = trim((string)($conn['file_name'] ?? ''));
    if ($fileName === '') {
        error_log('[' . $logTag . '][etl][csv_ftp] No file name configured.');
        return null;
    }
    $ftpConnection = etl_ftp_connect($conn, $logTag);
    if ($ftpConnection === null) {
        return null;
    }
    $temporaryFile = tempnam(sys_get_temp_dir(), 'etl_csv_');
    if ($temporaryFile === false || !@ftp_get($ftpConnection, $temporaryFile, $fileName, FTP_BINARY)) {
        error_log('[' . $logTag . '][etl][csv_ftp] Could not download file ' . $fileName);
        @ftp_close($ftpConnection);
        if ($temporaryFile !== false) {
            @unlink($temporaryFile);
        }
        return null;
    }
    @ftp_close($ftpConnection);

    $delimiter = (string)($conn['csv_delimiter'] ?? ',');
    $delimiter = ($delimiter !== '') ? $delimiter[0] : ',';
    $hasHeader = ($conn['csv_has_header'] ?? true) !== false;

    $handle = @fopen($temporaryFile, 'r');
    if ($handle === false) {
        @unlink($temporaryFile);
        return null;
    }
    $rows = etl_parse_csv_stream($handle, $delimiter, $hasHeader, $limit);
    fclose($handle);
    @unlink($temporaryFile);
    return $rows;
}

const ETL_RETRY_DELAYS = [1, 5];

function etl_is_transient_pdo_error(\PDOException $exception): bool
{
    $sqlstate = (string)($exception->errorInfo[0] ?? substr((string)$exception->getCode(), 0, 2));
    if (str_starts_with($sqlstate, '08')) {
        return true;
    }
    $driverCode = (int)($exception->errorInfo[1] ?? 0);

    return in_array($driverCode, [2002, 2003, 2006, 2013, 1205, 1213], true)
        || in_array($sqlstate, ['57P03', '53300', '40001'], true);
}

function etl_with_retry(callable $callback, string $logTag): mixed
{
    $attempts = count(ETL_RETRY_DELAYS) + 1;
    for ($attempt = 0; $attempt < $attempts; $attempt++) {
        try {
            return $callback();
        } catch (\PDOException $exception) {
            $isLast = ($attempt === $attempts - 1);
            if ($isLast || !etl_is_transient_pdo_error($exception)) {
                throw $exception;
            }
            $delay = ETL_RETRY_DELAYS[$attempt];
            error_log('[' . $logTag . '][etl] transient error (attempt ' . ($attempt + 1) . '/' . $attempts . '): '
                . $exception->getMessage() . ' — retrying in ' . $delay . 's');
            sleep($delay);
        }
    }

    throw new \RuntimeException('etl_with_retry: exhausted attempts without result.');
}

function etl_source_pdo(array $conn, string $logTag = 'etl'): ?\PDO
{
    $driver = strtolower(trim((string)($conn['driver'] ?? 'mysql')));
    $databaseName     = trim((string)($conn['database'] ?? ''));
    if (!isset(etl_source_drivers()[$driver])) {
        error_log('[' . $logTag . '][etl] Unsupported source driver: ' . $driver);
        return null;
    }

    if (etl_source_is_file_driver($driver)) {
        if ($databaseName === '' || !is_readable($databaseName)) {
            return null;
        }
        try {
            return new \PDO('sqlite:' . $databaseName, null, null, [
                \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ]);
        } catch (\PDOException $exception) {
            error_log('[' . $logTag . '][etl][sqlite] ' . $exception->getMessage());
            return null;
        }
    }

    $host = trim((string)($conn['host'] ?? ''));
    $user = trim((string)($conn['user'] ?? ''));
    if ($host === '' || $databaseName === '' || $user === '') {
        return null;
    }
    $port    = (int)($conn['port'] ?? 0) ?: etl_source_drivers()[$driver];
    $pass    = (string)($conn['password'] ?? '');
    $timeout = 5;
    try {
        return etl_with_retry(static function () use ($driver, $host, $port, $databaseName, $user, $pass, $timeout) {
            $dsn = match ($driver) {
                'mysql', 'mariadb' => sprintf(
                    'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4;connect_timeout=%d',
                    $host,
                    $port,
                    $databaseName,
                    $timeout
                ),
                'pgsql' => sprintf(
                    'pgsql:host=%s;port=%d;dbname=%s;connect_timeout=%d',
                    $host,
                    $port,
                    $databaseName,
                    $timeout
                ),
            };
            return new \PDO($dsn, $user, $pass, [
                \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_TIMEOUT            => $timeout,
            ]);
        }, $logTag . ':' . $driver);
    } catch (\PDOException $exception) {
        error_log('[' . $logTag . '][etl][' . $driver . '] ' . $exception->getMessage()
            . ' | ' . $exception->getTraceAsString());
        return null;
    }
}

function etl_reload_config_row(): ?array
{
    $conn = config_store_conn();
    if ($conn === null) {
        return null;
    }
    $configTable = sys_table('config');
    $result     = @pg_query_params($conn, "SELECT value, version FROM {$configTable} WHERE config_key = \$1", ['etl']);
    if ($result === false) {
        return null;
    }
    $row = pg_fetch_assoc($result);
    pg_free_result($result);
    if (!$row) {
        return null;
    }
    $decoded = json_decode((string)$row['value'], true);
    return is_array($decoded) ? ['value' => $decoded, 'version' => (int)$row['version']] : null;
}

function etl_config_optimistic_update(
    string $key,
    callable $mutator,
    string $logTag,
    ?callable $reader = null
): void {
    $reader ??= static fn(): ?array => config_get_row($key);
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $row = $reader();
        if (!is_array($row)) {
            return;
        }
        $config = $row['value'];
        if ($mutator($config) === false) {
            return;
        }
        $save = config_save($key, $config, $row['version'], null);
        if ($save['status'] === 'ok') {
            return;
        }
        if ($save['status'] !== 'conflict') {
            error_log('[' . $logTag . '] could not persist config: ' . ($save['error'] ?? 'unknown'));
            return;
        }
        usleep(random_int(100000, 400000));
    }
    error_log('[' . $logTag . '] could not persist config after retries (lock conflict).');
}

function etl_persist_watermark(string $jobId, string $newWatermark, string $logTag): void
{
    etl_config_optimistic_update('etl', static function (array &$config) use ($jobId, $newWatermark) {
        foreach ($config['jobs'] ?? [] as $jobIndex => $candidateJob) {
            if ((string)($candidateJob['id'] ?? '') === $jobId) {
                if ((string)($candidateJob['last_watermark'] ?? '') === $newWatermark) {
                    return false;
                }
                $config['jobs'][$jobIndex]['last_watermark'] = $newWatermark;
                return true;
            }
        }
        return false;
    }, $logTag . '[etl]', 'etl_reload_config_row');
}

function etl_resolve_source(array $sources, string $sourceId): ?array
{
    if ($sourceId === '') {
        return null;
    }
    foreach ($sources as $source) {
        if (is_array($source) && (string)($source['id'] ?? '') === $sourceId) {
            return $source;
        }
    }
    return null;
}

function etl_validate_source_query(string $sql): ?string
{
    $trimmed = trim($sql);
    if ($trimmed === '') {
        return 'Source query is empty.';
    }

    if (str_contains(rtrim($trimmed, "; \t\n\r"), ';')) {
        return 'Source query must be a single statement (no ";").';
    }
    if (!preg_match('/^\s*(SELECT|WITH)\b/i', $trimmed)) {
        return 'Source query must start with SELECT (or WITH).';
    }

    if (preg_match('/(?:^|\(|;)\s*(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|CREATE|GRANT|CALL|MERGE)\b/i', $trimmed)) {
        return 'Source query must be read-only (no INSERT/UPDATE/DELETE/DDL).';
    }
    if (preg_match('/\b(REPLACE\s+INTO|INTO\s+OUTFILE|INTO\s+DUMPFILE)\b/i', $trimmed)) {
        return 'Source query must be read-only (no writes to disk/table).';
    }
    return null;
}

function etl_watermark_gt(mixed $first, mixed $second): bool
{
    if (is_numeric($first) && is_numeric($second)) {
        return (float)$first > (float)$second;
    }
    return (string)$first > (string)$second;
}

function etl_pg_text_columns(\PgSql\Connection $conn, string $schema, string $table): array
{
    $result = @pg_query_params(
        $conn,
        "SELECT column_name FROM information_schema.columns "
        . "WHERE table_schema = \$1 AND table_name = \$2 "
        . "AND data_type IN ('character varying', 'varchar', 'character', 'char', 'text', 'name', 'citext')",
        [$schema, $table]
    );
    if (!$result) {
        return [];
    }
    $columns = [];
    while ($row = pg_fetch_assoc($result)) {
        $columns[] = $row['column_name'];
    }
    pg_free_result($result);
    return $columns;
}

function etl_pg_columns(\PgSql\Connection $conn, string $schema, string $table): array
{
    $result = @pg_query_params(
        $conn,
        'SELECT column_name FROM information_schema.columns '
        . 'WHERE table_schema = $1 AND table_name = $2 ORDER BY ordinal_position',
        [$schema, $table]
    );
    if (!$result) {
        return [];
    }
    $columns = [];
    while ($row = pg_fetch_assoc($result)) {
        $columns[] = $row['column_name'];
    }
    pg_free_result($result);
    return $columns;
}

function etl_parse_job(array $job): array
{
    $upsertKey = array_values(array_filter(array_map(
        static fn($upsertColumn) => trim((string)$upsertColumn),
        (array)($job['upsert_key'] ?? [])
    ), static fn($upsertColumn) => $upsertColumn !== ''));

    $columnMap = [];
    foreach ((array)($job['column_map'] ?? []) as $mapping) {
        if (!is_array($mapping)) {
            continue;
        }
        $source = trim((string)($mapping['source'] ?? ''));
        $targetColumn = trim((string)($mapping['target'] ?? ''));
        if ($source !== '' && $targetColumn !== '') {
            $columnMap[$source] = $targetColumn;
        }
    }

    return [
        'name'               => (string)($job['name'] ?? ($job['id'] ?? 'job')),
        'source_sql'         => (string)($job['source_query'] ?? ''),
        'target'             => trim((string)($job['target_table'] ?? '')),
        'schema'             => trim((string)($job['target_schema'] ?? '')) ?: sys_schema(),
        'load_mode'          => (string)($job['load_mode'] ?? 'full_refresh'),
        'upsert_key'         => $upsertKey,
        'incremental_column' => trim((string)($job['incremental_column'] ?? '')),
        'batch_size'         => max(50, min(5000, (int)($job['batch_size'] ?? 500) ?: 500)),
        'column_map'         => $columnMap,
    ];
}

function etl_validate_target(string $target, string $schema, string $loadMode): ?string
{
    if ($target === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $target)) {
        return 'Invalid or missing target table.';
    }
    if ($schema === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schema)) {
        return 'Invalid or missing target schema.';
    }
    if (!in_array($loadMode, ['full_refresh', 'append', 'upsert'], true)) {
        return 'Invalid load mode.';
    }
    return null;
}

function etl_compute_new_watermark(array $rows, string $incrementalColumn): ?string
{
    if ($incrementalColumn === '' || empty($rows)) {
        return null;
    }
    $max = null;
    foreach ($rows as $row) {
        $incrementalValue = $row[$incrementalColumn] ?? null;
        if ($incrementalValue !== null && ($max === null || etl_watermark_gt($incrementalValue, $max))) {
            $max = $incrementalValue;
        }
    }
    return $max === null ? null : (string)$max;
}

function etl_resolve_column_pairs(array $rows, array $columnMap, array $targetColumns): array
{
    $sourceColumns = empty($rows) ? [] : array_keys($rows[0]);
    if (!empty($columnMap)) {
        $pairs = [];
        foreach ($columnMap as $source => $targetColumn) {
            if (in_array($source, $sourceColumns, true) && in_array($targetColumn, $targetColumns, true)) {
                $pairs[$source] = $targetColumn;
            }
        }
    } else {
        $matched = array_values(array_intersect($sourceColumns, $targetColumns));
        $pairs   = array_combine($matched, $matched) ?: [];
    }
    return $pairs;
}

function etl_run_job(
    \PgSql\Connection $pgConn,
    array $job,
    array $connConfig,
    bool $dryRun = false,
    ?string $watermark = null
): array {
    $options = etl_parse_job($job);
    $name = $options['name'];
    $sourceSql = $options['source_sql'];
    $target = $options['target'];
    $schema = $options['schema'];
    $loadMode = $options['load_mode'];
    $upsertKey = $options['upsert_key'];
    $incrementalColumn = $options['incremental_column'];
    $batchSize = $options['batch_size'];
    $columnMap = $options['column_map'];

    $output = ['status' => 'error', 'rows_read' => 0, 'rows_written' => 0, 'error' => null, 'new_watermark' => null];

    $driver       = strtolower(trim((string)($connConfig['driver'] ?? 'mysql')));
    $isRemoteFile = etl_source_is_remote_file_driver($driver);

    if (!$isRemoteFile && ($error = etl_validate_source_query($sourceSql)) !== null) {
        $output['error'] = $error;
        return $output;
    }
    if (($error = etl_validate_target($target, $schema, $loadMode)) !== null) {
        $output['error'] = $error;
        return $output;
    }

    if ($isRemoteFile) {
        $rows = etl_fetch_csv_rows($connConfig, 'etl:' . $name);
        if ($rows === null) {
            $output['error'] = 'Could not fetch/parse the source CSV file — check connection, path and file name.';
            return $output;
        }
    } else {
        $pdo = etl_source_pdo($connConfig, 'etl:' . $name);
        if ($pdo === null) {
            $output['error'] = 'Source connection is not configured or unavailable.';
            return $output;
        }

        if ($incrementalColumn !== '' && str_contains($sourceSql, '{{watermark}}')) {
            $watermarkValue = $watermark ?? (string)($job['incremental_initial_value'] ?? '0');
            $sourceSql = str_replace('{{watermark}}', $pdo->quote($watermarkValue), $sourceSql);
        }

        try {
            $rows = etl_with_retry(static function () use (&$pdo, $connConfig, $name, $sourceSql) {
                if ($pdo === null) {
                    $pdo = etl_source_pdo($connConfig, 'etl:' . $name);
                }
                if ($pdo === null) {
                    throw new \RuntimeException('Source connection is not configured or unavailable.');
                }
                try {
                    return $pdo->query($sourceSql)->fetchAll();
                } catch (\PDOException $exception) {
                    $pdo = null;
                    throw $exception;
                }
            }, 'etl:' . $name);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (\Throwable $exception) {
            error_log('[etl][' . $name . '] extract failed: ' . $exception->getMessage());
            $output['error'] = 'Source query failed.';
            return $output;
        }
    }
    $output['rows_read'] = count($rows);

    $newWatermark = etl_compute_new_watermark($rows, $incrementalColumn);
    if ($newWatermark !== null) {
        $output['new_watermark'] = $newWatermark;
    }

    $targetColumns = etl_pg_columns($pgConn, $schema, $target);
    if (empty($targetColumns)) {
        $output['error'] = "Target table '{$schema}.{$target}' not found or has no columns.";
        return $output;
    }

    $pairs   = etl_resolve_column_pairs($rows, $columnMap, $targetColumns);
    $columns = array_keys($pairs);
    if (empty($columns) && !empty($rows)) {
        $output['error'] = 'No source columns map to the target table columns.';
        return $output;
    }

    $targetNames = array_values($pairs);
    if ($loadMode === 'upsert') {
        foreach ($upsertKey as $upsertColumn) {
            if (!in_array($upsertColumn, $targetNames, true)) {
                $output['error'] = "Upsert key column '{$upsertColumn}' is not among the loaded columns.";
                return $output;
            }
        }
        if (empty($upsertKey)) {
            $output['error'] = 'Upsert mode requires at least one key column.';
            return $output;
        }
    }

    if ($dryRun) {
        $output['status'] = 'success';
        return $output;
    }

    $schemaIdentifier = pg_ident($schema);
    $tableIdentifier  = pg_ident($target);
    $columnIdentifiers   = array_map('pg_ident', $targetNames);
    $textColumns    = etl_pg_text_columns($pgConn, $schema, $target);
    $written     = 0;

    if ($loadMode === 'full_refresh' && empty($rows)) {
        error_log('[etl][' . $name . '] full_refresh skipped TRUNCATE: source returned 0 rows.');
        $output['status'] = 'success';
        return $output;
    }

    if (!@pg_query($pgConn, 'BEGIN')) {
        $output['error'] = 'Could not start transaction.';
        return $output;
    }
    try {
        if ($loadMode === 'full_refresh') {
            if (!@pg_query($pgConn, "TRUNCATE {$schemaIdentifier}.{$tableIdentifier}")) {
                error_log('[etl][' . $name . '] TRUNCATE failed: ' . pg_last_error($pgConn));
                throw new \RuntimeException('TRUNCATE failed');
            }
        }

        $chunkSize = $batchSize;
        $onConflict = '';
        if ($loadMode === 'upsert') {
            $keyIdents = implode(', ', array_map('pg_ident', $upsertKey));
            $updateColumns = array_values(array_diff($targetNames, $upsertKey));
            $setColumns = empty($updateColumns) ? $targetNames : $updateColumns;
            $setSql  = implode(
                ', ',
                array_map(fn($column) => pg_ident($column) . ' = EXCLUDED.' . pg_ident($column), $setColumns)
            );
            $onConflict = " ON CONFLICT ({$keyIdents}) DO UPDATE SET {$setSql}";
        }

        foreach (array_chunk($rows, $chunkSize) as $chunk) {
            $parameters    = [];
            $valueSql  = [];
            $placeholderIndex        = 1;
            foreach ($chunk as $row) {
                $slots = [];
                foreach ($columns as $column) {
                    $value = $row[$column] ?? null;

                    if ($value === '' && !in_array($pairs[$column], $textColumns, true)) {
                        $value = null;
                    }
                    $parameters[] = $value;
                    $slots[]  = '$' . $placeholderIndex++;
                }
                $valueSql[] = '(' . implode(', ', $slots) . ')';
            }
            $sql = 'INSERT INTO ' . $schemaIdentifier . '.' . $tableIdentifier
                . ' (' . implode(', ', $columnIdentifiers) . ') VALUES '
                . implode(', ', $valueSql) . $onConflict;
            $result = @pg_query_params($pgConn, $sql, $parameters);
            if (!$result) {
                error_log('[etl][' . $name . '] INSERT failed: ' . pg_last_error($pgConn));
                throw new \RuntimeException('INSERT failed');
            }
            $written += count($chunk);
        }

        if (!@pg_query($pgConn, 'COMMIT')) {
            error_log('[etl][' . $name . '] COMMIT failed: ' . pg_last_error($pgConn));
            throw new \RuntimeException('COMMIT failed');
        }
    } catch (ControlFlowException $signal) {
        throw $signal;
    } catch (\Throwable $exception) {
        @pg_query($pgConn, 'ROLLBACK');
        error_log('[etl][' . $name . '] load failed: ' . $exception->getMessage());
        $output['error'] = 'Load failed — no partial data was written.';
        return $output;
    }

    $output['status']       = 'success';
    $output['rows_written'] = $written;
    return $output;
}
