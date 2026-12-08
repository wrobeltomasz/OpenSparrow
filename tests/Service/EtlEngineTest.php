<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Service;

use PHPUnit\Framework\TestCase;

final class EtlEngineTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/etl_engine.php';
    }

    public function testSourceDriverClassification(): void
    {
        $this->assertSame(0, etl_source_drivers()['sqlite']);
        $this->assertSame(3306, etl_source_drivers()['mysql']);
        $this->assertTrue(etl_source_is_file_driver('sqlite'));
        $this->assertFalse(etl_source_is_file_driver('mysql'));
        $this->assertTrue(etl_source_is_remote_file_driver('csv_ftp'));
        $this->assertFalse(etl_source_is_remote_file_driver('sqlite'));
    }

    public function testValidateSourceQueryRejectsEmptyAndMultiStatement(): void
    {
        $this->assertSame('Source query is empty.', etl_validate_source_query('   '));
        $this->assertSame(
            'Source query must be a single statement (no ";").',
            etl_validate_source_query('SELECT 1; SELECT 2;')
        );
    }

    public function testValidateSourceQueryRejectsNonSelect(): void
    {
        $this->assertSame(
            'Source query must start with SELECT (or WITH).',
            etl_validate_source_query('DELETE FROM contacts')
        );
    }

    public function testValidateSourceQueryRejectsWrites(): void
    {
        $this->assertSame(
            'Source query must be a single statement (no ";").',
            etl_validate_source_query('SELECT * FROM x; DROP TABLE x')
        );
        $this->assertSame(
            'Source query must be read-only (no INSERT/UPDATE/DELETE/DDL).',
            etl_validate_source_query('SELECT * FROM (UPDATE x SET y = 1)')
        );
        $this->assertSame(
            'Source query must be read-only (no writes to disk/table).',
            etl_validate_source_query('SELECT * FROM x INTO OUTFILE \'/tmp/x\'')
        );
    }

    public function testValidateSourceQueryAcceptsSelectAndWith(): void
    {
        $this->assertNull(etl_validate_source_query('SELECT id, name FROM contacts'));
        $this->assertNull(etl_validate_source_query('WITH cte AS (SELECT 1) SELECT * FROM cte'));
        $this->assertNull(etl_validate_source_query('SELECT * FROM contacts;'));
    }

    public function testWatermarkComparisonUsesNumericOrderingWhenBothNumeric(): void
    {
        $this->assertTrue(etl_watermark_gt('10', '2'));
        $this->assertFalse(etl_watermark_gt('2', '10'));
        $this->assertTrue(etl_watermark_gt(10, 2));
    }

    public function testWatermarkComparisonFallsBackToLexicalOrdering(): void
    {
        $this->assertTrue(etl_watermark_gt('2026-02-01', '2026-01-01'));
        $this->assertFalse(etl_watermark_gt('apple', 'banana'));
    }

    public function testResolveSourceMatchesByIdOrReturnsNull(): void
    {
        $sources = [
            ['id' => 'src_1', 'driver' => 'sqlite'],
            ['id' => 'src_2', 'driver' => 'mysql'],
        ];

        $this->assertSame(['id' => 'src_1', 'driver' => 'sqlite'], etl_resolve_source($sources, 'src_1'));
        $this->assertNull(etl_resolve_source($sources, 'missing'));
        $this->assertNull(etl_resolve_source($sources, ''));
    }

    public function testTransientPdoErrorClassifiesSqlstate08AsTransient(): void
    {
        $exception = new \PDOException('connection lost');
        $exception->errorInfo = ['08006', 2002];

        $this->assertTrue(etl_is_transient_pdo_error($exception));
    }

    public function testTransientPdoErrorClassifiesDriverCodes(): void
    {
        $exception = new \PDOException('deadlock');
        $exception->errorInfo = ['40001', 1213];

        $this->assertTrue(etl_is_transient_pdo_error($exception));

        $permanent = new \PDOException('syntax');
        $permanent->errorInfo = ['42601', 0];
        $this->assertFalse(etl_is_transient_pdo_error($permanent));
    }

    public function testRetryReturnsImmediatelyOnSuccess(): void
    {
        $calls = 0;
        $result = etl_with_retry(static function () use (&$calls): string {
            $calls++;
            return 'done';
        }, 'etl');

        $this->assertSame('done', $result);
        $this->assertSame(1, $calls);
    }

    public function testRetryDoesNotRetryNonTransientErrors(): void
    {
        $calls = 0;
        try {
            etl_with_retry(static function () use (&$calls): string {
                $calls++;
                $exception = new \PDOException('syntax');
                $exception->errorInfo = ['42601', 0];
                throw $exception;
            }, 'etl');
            $this->fail('Expected PDOException to be rethrown.');
        } catch (\PDOException $exception) {
            $this->assertSame('syntax', $exception->getMessage());
        }
        $this->assertSame(1, $calls);
    }
}
