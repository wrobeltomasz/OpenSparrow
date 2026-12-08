<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

final class EtlRunJobTest extends TestCase
{
    private ?\PgSql\Connection $conn = null;

    private array $sourceConfig = [];

    private string $sourceTable = '';

    private string $targetTable = '';

    protected function setUp(): void
    {
        if (getenv('OS_TEST_DATABASE') !== '1') {
            $this->markTestSkipped('OS_TEST_DATABASE is not enabled.');
        }
        require_once __DIR__ . '/../../includes/db.php';
        require_once __DIR__ . '/../../includes/api_helpers.php';
        require_once __DIR__ . '/../../includes/etl_engine.php';

        $this->conn = db_connect();
        $config = db_config();
        $this->sourceConfig = [
            'driver' => 'pgsql',
            'host' => (string) ($config['host'] ?? 'localhost'),
            'port' => (string) ($config['port'] ?? '5432'),
            'database' => (string) ($config['dbname'] ?? 'postgres'),
            'user' => (string) ($config['user'] ?? 'postgres'),
            'password' => (string) ($config['password'] ?? ''),
        ];

        $suffix = bin2hex(random_bytes(6));
        $this->sourceTable = 'etl_src_probe_' . $suffix;
        $this->targetTable = 'etl_dst_probe_' . $suffix;
    }

    protected function tearDown(): void
    {
        if ($this->conn !== null) {
            @pg_query($this->conn, 'DROP TABLE IF EXISTS ' . pg_ident($this->sourceTable) . ' CASCADE');
            @pg_query($this->conn, 'DROP TABLE IF EXISTS ' . pg_ident($this->targetTable) . ' CASCADE');
            pg_close($this->conn);
            $this->conn = null;
        }
    }

    private function createSource(array $rows, string $targetColumn = 'name', bool $withPrimaryKey = false): void
    {
        pg_query(
            $this->conn,
            'CREATE TABLE ' . pg_ident($this->sourceTable) . ' (id int, name text)'
        );
        foreach ($rows as $row) {
            pg_query_params(
                $this->conn,
                'INSERT INTO ' . pg_ident($this->sourceTable) . ' (id, name) VALUES ($1, $2)',
                [$row[0], $row[1]]
            );
        }
        $idColumn = $withPrimaryKey ? 'id int PRIMARY KEY' : 'id int';
        pg_query(
            $this->conn,
            'CREATE TABLE ' . pg_ident($this->targetTable)
            . ' (' . $idColumn . ', ' . ($targetColumn === 'name' ? 'name text' : 'title text') . ')'
        );
    }

    private function job(array $overrides = []): array
    {
        return array_merge([
            'id' => 'job_probe',
            'name' => 'job_probe',
            'source_query' => 'SELECT id, name FROM ' . $this->sourceTable,
            'target_table' => $this->targetTable,
            'target_schema' => 'public',
            'load_mode' => 'full_refresh',
            'batch_size' => 500,
        ], $overrides);
    }

    private function targetCount(): int
    {
        $result = pg_query($this->conn, 'SELECT COUNT(*) AS total FROM ' . pg_ident($this->targetTable));
        return (int) pg_fetch_result($result, 0, 'total');
    }

    public function testDryRunReadsButDoesNotWrite(): void
    {
        $this->createSource([[1, 'a'], [2, 'b'], [3, 'c']]);

        $output = etl_run_job($this->conn, $this->job(), $this->sourceConfig, true);

        $this->assertSame('success', $output['status']);
        $this->assertSame(3, $output['rows_read']);
        $this->assertSame(0, $output['rows_written']);
        $this->assertSame(0, $this->targetCount());
    }

    public function testFullRefreshLoadsAndThenTruncatesOnRepeat(): void
    {
        $this->createSource([[1, 'a'], [2, 'b'], [3, 'c']]);

        $first = etl_run_job($this->conn, $this->job(), $this->sourceConfig);
        $this->assertSame('success', $first['status']);
        $this->assertSame(3, $first['rows_written']);
        $this->assertSame(3, $this->targetCount());

        $second = etl_run_job($this->conn, $this->job(), $this->sourceConfig);
        $this->assertSame('success', $second['status']);
        $this->assertSame(3, $this->targetCount());
    }

    public function testAppendAccumulatesRows(): void
    {
        $this->createSource([[1, 'a'], [2, 'b']]);

        etl_run_job($this->conn, $this->job(['load_mode' => 'append']), $this->sourceConfig);
        etl_run_job($this->conn, $this->job(['load_mode' => 'append']), $this->sourceConfig);

        $this->assertSame(4, $this->targetCount());
    }

    public function testUpsertUpdatesOnConflict(): void
    {
        $this->createSource([[1, 'a'], [2, 'b']], 'name', true);

        etl_run_job($this->conn, $this->job(['load_mode' => 'upsert', 'upsert_key' => ['id']]), $this->sourceConfig);
        etl_run_job($this->conn, $this->job(['load_mode' => 'upsert', 'upsert_key' => ['id']]), $this->sourceConfig);

        $this->assertSame(2, $this->targetCount());
    }

    public function testEmptySourceSkipsTruncateOnFullRefresh(): void
    {
        $this->createSource([]);
        pg_query_params($this->conn, 'INSERT INTO ' . pg_ident($this->targetTable) . ' (id, name) VALUES ($1, $2)', [9, 'keep']);

        $output = etl_run_job($this->conn, $this->job(), $this->sourceConfig);

        $this->assertSame('success', $output['status']);
        $this->assertSame(1, $this->targetCount());
    }

    public function testColumnMapRedirectsSourceColumnToTargetColumn(): void
    {
        $this->createSource([[1, 'a'], [2, 'b']], 'title');

        $output = etl_run_job($this->conn, $this->job([
            'column_map' => [['source' => 'id', 'target' => 'id'], ['source' => 'name', 'target' => 'title']],
        ]), $this->sourceConfig);

        $this->assertSame('success', $output['status']);
        $this->assertSame(2, $output['rows_written']);
    }

    public function testMissingTargetTableReportsError(): void
    {
        $this->createSource([[1, 'a']]);

        $output = etl_run_job($this->conn, $this->job(['target_table' => '__missing__']), $this->sourceConfig);

        $this->assertSame('error', $output['status']);
        $this->assertStringContainsString('not found', (string) $output['error']);
    }
}
