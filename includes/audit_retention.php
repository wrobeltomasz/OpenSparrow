<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

require_once __DIR__ . '/config_store.php';
require_once __DIR__ . '/db.php';

const AUDIT_RETENTION_FOREVER = 0;

const AUDIT_RETENTION_MAX_DAYS = 3650;

function audit_retention_days(mixed $rawDays): int
{
    if (!is_int($rawDays) && !is_string($rawDays)) {
        return AUDIT_RETENTION_FOREVER;
    }
    $days = filter_var(
        $rawDays,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 0, 'max_range' => AUDIT_RETENTION_MAX_DAYS]]
    );
    return $days === false ? AUDIT_RETENTION_FOREVER : $days;
}

function audit_retention_settings(int $absentTtl = 0): array
{
    $config = config_get('settings', $absentTtl) ?? [];
    return [
        'audit_log_retention_days' => audit_retention_days($config['audit_log_retention_days'] ?? null),
        'record_snapshot_retention_days' => audit_retention_days($config['record_snapshot_retention_days'] ?? null),
    ];
}

function audit_log_purge_expired(\PgSql\Connection $conn): ?int
{
    $days = audit_retention_settings()['audit_log_retention_days'];
    if ($days === AUDIT_RETENTION_FOREVER) {
        return null;
    }

    $table = sys_table('users_log');
    if (!@pg_query($conn, "SELECT 1 FROM {$table} LIMIT 0")) {
        return null;
    }

    $result = @pg_query_params(
        $conn,
        "DELETE FROM {$table} WHERE created_at < NOW() - (\$1 || ' days')::interval",
        [$days]
    );
    return $result ? pg_affected_rows($result) : null;
}

function record_snapshot_purge_expired(\PgSql\Connection $conn): ?int
{
    $days = audit_retention_settings()['record_snapshot_retention_days'];
    if ($days === AUDIT_RETENTION_FOREVER) {
        return null;
    }

    $table = sys_table('record_snapshots');
    if (!@pg_query($conn, "SELECT 1 FROM {$table} LIMIT 0")) {
        return null;
    }

    $result = @pg_query_params(
        $conn,
        "DELETE FROM {$table} WHERE created_at < NOW() - (\$1 || ' days')::interval",
        [$days]
    );
    return $result ? pg_affected_rows($result) : null;
}
