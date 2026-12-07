<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

abstract class DatabaseTestCase extends TestCase
{
    protected ?\PgSql\Connection $connection = null;

    protected function setUp(): void
    {
        $this->connection = $this->openConnection();
        if ($this->connection === null) {
            $this->markTestSkipped('OS_TEST_DATABASE is not enabled, or no database connection could be opened.');
        }
        pg_query($this->connection, 'BEGIN');
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            @pg_query($this->connection, 'ROLLBACK');
            $this->connection = null;
        }
    }

    private function openConnection(): ?\PgSql\Connection
    {
        if (getenv('OS_TEST_DATABASE') !== '1') {
            return null;
        }
        require_once __DIR__ . '/../../includes/db.php';
        try {
            return db_connect();
        } catch (\Throwable) {
            return null;
        }
    }
}
