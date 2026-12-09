<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

final class SqlEditorExecuteTest extends TestCase
{
    private ?\PgSql\Connection $conn = null;

    private string $table = '';

    protected function setUp(): void
    {
        if (getenv('OS_TEST_DATABASE') !== '1') {
            $this->markTestSkipped('OS_TEST_DATABASE is not enabled.');
        }
        require_once __DIR__ . '/../../includes/db.php';
        require_once __DIR__ . '/../../includes/admin_api_errors.php';
        require_once __DIR__ . '/../../includes/admin/helpers.php';
        require_once __DIR__ . '/../../includes/admin/context.php';
        require_once __DIR__ . '/../../includes/admin/sql_editor.php';

        $this->conn = db_connect();
        $this->table = 'sql_editor_probe_' . bin2hex(random_bytes(6));
        pg_query($this->conn, 'CREATE TABLE ' . pg_ident($this->table) . ' (id int PRIMARY KEY, name text)');
    }

    protected function tearDown(): void
    {
        if ($this->conn !== null) {
            @pg_query($this->conn, 'DROP TABLE IF EXISTS ' . pg_ident($this->table) . ' CASCADE');
            pg_close($this->conn);
            $this->conn = null;
        }
    }

    private function countRows(): int
    {
        $result = pg_query($this->conn, 'SELECT COUNT(*) AS total FROM ' . pg_ident($this->table));
        return (int) pg_fetch_result($result, 0, 'total');
    }

    public function testReadOnlyTransactionBlocksWrites(): void
    {
        pg_query_params(
            $this->conn,
            'INSERT INTO ' . pg_ident($this->table) . ' (id, name) VALUES ($1, $2)',
            [1, 'keep']
        );

        try {
            sql_editor_execute($this->conn, 'DELETE FROM ' . $this->table, false);
            $this->fail('Expected a write inside a read-only transaction to fail.');
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('Database operation failed', $exception->getMessage());
        }

        $this->assertSame(1, $this->countRows());
    }

    public function testWriteTransactionCommits(): void
    {
        pg_query_params(
            $this->conn,
            'INSERT INTO ' . pg_ident($this->table) . ' (id, name) VALUES ($1, $2)',
            [1, 'keep']
        );

        $result = sql_editor_execute($this->conn, 'DELETE FROM ' . $this->table, true);

        $this->assertSame(1, $result['affected']);
        $this->assertSame(0, $this->countRows());
    }

    public function testReadReturnsRows(): void
    {
        pg_query_params(
            $this->conn,
            'INSERT INTO ' . pg_ident($this->table) . ' (id, name) VALUES ($1, $2)',
            [1, 'alpha']
        );

        $result = sql_editor_execute(
            $this->conn,
            'SELECT id, name FROM ' . $this->table . ' ORDER BY id',
            false
        );

        $this->assertSame(['id', 'name'], $result['columns']);
        $this->assertCount(1, $result['rows']);
        $this->assertSame('alpha', $result['rows'][0]['name']);
    }

    public function testExistingTransactionIsNotUsedOrRolledBack(): void
    {
        pg_query($this->conn, 'BEGIN');

        try {
            sql_editor_execute($this->conn, 'SELECT 1', false);
            $this->fail('Expected an active transaction to be rejected.');
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('could not be started', $exception->getMessage());
        }

        $this->assertSame(PGSQL_TRANSACTION_INTRANS, pg_transaction_status($this->conn));
        pg_query($this->conn, 'ROLLBACK');
    }

    public function testFailedWriteRollsBack(): void
    {
        pg_query_params(
            $this->conn,
            'INSERT INTO ' . pg_ident($this->table) . ' (id, name) VALUES ($1, $2)',
            [1, 'keep']
        );

        try {
            sql_editor_execute($this->conn, 'INSERT INTO ' . $this->table . ' (id) VALUES (1)', true);
            $this->fail('Expected a duplicate primary key to fail.');
        } catch (\Throwable) {
        }

        $this->assertSame(1, $this->countRows());
    }
}
