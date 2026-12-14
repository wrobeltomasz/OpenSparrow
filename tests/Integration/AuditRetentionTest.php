<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Integration;

final class AuditRetentionTest extends DatabaseTestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/audit_retention.php';
    }

    protected function tearDown(): void
    {
        config_cache('settings', null, true);
        parent::tearDown();
    }

    private function insertLog(int $ageDays): int
    {
        $result = pg_query_params(
            $this->connection,
            'INSERT INTO ' . sys_table('users_log') . ' (user_id, action, created_at) '
            . "VALUES (1, 'AUDIT_RETENTION_TEST', NOW() - (\$1 || ' days')::interval) RETURNING id",
            [$ageDays]
        );
        return (int) pg_fetch_result($result, 0, 0);
    }

    private function insertSnapshot(int $logId, int $ageDays): int
    {
        $result = pg_query_params(
            $this->connection,
            'INSERT INTO ' . sys_table('record_snapshots') . ' (log_id, table_name, record_id, snapshot, created_at) '
            . "VALUES (\$1, 'contacts', 1, '{\"probe\":true}'::jsonb, NOW() - (\$2 || ' days')::interval) RETURNING id",
            [$logId, $ageDays]
        );
        return (int) pg_fetch_result($result, 0, 0);
    }

    private function setRetention(int $auditDays, int $snapshotDays): void
    {
        config_cache('settings', [
            'value' => [
                'audit_log_retention_days' => $auditDays,
                'record_snapshot_retention_days' => $snapshotDays,
            ],
            'version' => 1,
        ], true);
    }

    public function testExpiredAuditAndSnapshotRowsAreDeleted(): void
    {
        $logId = $this->insertLog(10);
        $this->insertSnapshot($logId, 10);
        $this->setRetention(5, 5);

        $this->assertGreaterThanOrEqual(1, record_snapshot_purge_expired($this->connection));
        $this->assertGreaterThanOrEqual(1, audit_log_purge_expired($this->connection));

        $result = pg_query_params(
            $this->connection,
            'SELECT COUNT(*) FROM ' . sys_table('users_log') . ' WHERE id = $1',
            [$logId]
        );
        $this->assertSame(0, (int) pg_fetch_result($result, 0, 0));
    }

    public function testAuditPurgeCascadesToSnapshots(): void
    {
        $logId = $this->insertLog(10);
        $snapshotId = $this->insertSnapshot($logId, 10);
        $this->setRetention(5, 0);

        $this->assertGreaterThanOrEqual(1, audit_log_purge_expired($this->connection));

        $result = pg_query_params(
            $this->connection,
            'SELECT COUNT(*) FROM ' . sys_table('record_snapshots') . ' WHERE id = $1',
            [$snapshotId]
        );
        $this->assertSame(0, (int) pg_fetch_result($result, 0, 0));
    }

    public function testForeverRetentionDoesNotDeleteAnything(): void
    {
        $logId = $this->insertLog(10);
        $this->insertSnapshot($logId, 10);
        $this->setRetention(0, 0);

        $this->assertNull(audit_log_purge_expired($this->connection));
        $this->assertNull(record_snapshot_purge_expired($this->connection));

        $result = pg_query_params(
            $this->connection,
            'SELECT COUNT(*) FROM ' . sys_table('users_log') . ' WHERE id = $1',
            [$logId]
        );
        $this->assertSame(1, (int) pg_fetch_result($result, 0, 0));
    }
}
