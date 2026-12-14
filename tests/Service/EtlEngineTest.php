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

    public function testParseJobNormalizesOptionsAndBuildsColumnMap(): void
    {
        $parsed = etl_parse_job([
            'id'                 => 'job_1',
            'name'               => 'My Job',
            'source_query'       => 'SELECT * FROM source',
            'target_table'       => '  target  ',
            'target_schema'      => '  app  ',
            'load_mode'          => 'upsert',
            'upsert_key'         => ['  id  ', '', '  '],
            'incremental_column' => 'updated_at',
            'batch_size'         => '120',
            'column_map'         => [
                ['source' => 'a', 'target' => 'col_a'],
                ['source' => ' ', 'target' => 'col_b'],
                'not-an-array',
            ],
        ]);

        $this->assertSame('My Job', $parsed['name']);
        $this->assertSame('target', $parsed['target']);
        $this->assertSame('app', $parsed['schema']);
        $this->assertSame('upsert', $parsed['load_mode']);
        $this->assertSame(['id'], $parsed['upsert_key']);
        $this->assertSame('updated_at', $parsed['incremental_column']);
        $this->assertSame(120, $parsed['batch_size']);
        $this->assertSame(['a' => 'col_a'], $parsed['column_map']);
    }

    public function testParseJobFallsBackToDefaults(): void
    {
        $parsed = etl_parse_job(['id' => 'job_2', 'target_schema' => 'public']);

        $this->assertSame('job_2', $parsed['name']);
        $this->assertSame('', $parsed['source_sql']);
        $this->assertSame('full_refresh', $parsed['load_mode']);
        $this->assertSame(500, $parsed['batch_size']);
        $this->assertSame([], $parsed['upsert_key']);
    }

    public function testValidateTargetRejectsBadIdentifiersAndMode(): void
    {
        $this->assertSame('Invalid or missing target table.', etl_validate_target('', 'public', 'append'));
        $this->assertSame('Invalid or missing target table.', etl_validate_target('1bad', 'public', 'append'));
        $this->assertSame('Invalid or missing target schema.', etl_validate_target('target', '', 'append'));
        $this->assertSame('Invalid load mode.', etl_validate_target('target', 'public', 'merge'));
        $this->assertNull(etl_validate_target('target', 'public', 'full_refresh'));
    }

    public function testComputeNewWatermarkPicksTheGreatestValue(): void
    {
        $rows = [
            ['updated_at' => '10'],
            ['updated_at' => '2'],
            ['updated_at' => null],
        ];

        $this->assertSame('10', etl_compute_new_watermark($rows, 'updated_at'));
        $this->assertNull(etl_compute_new_watermark([], 'updated_at'));
        $this->assertNull(etl_compute_new_watermark($rows, ''));
    }

    public function testResolveColumnPairsHonoursMapThenFallsBackToIntersection(): void
    {
        $rows = [['a' => 1, 'b' => 2, 'c' => 3]];

        $this->assertSame(
            ['a' => 'col_a', 'c' => 'col_c'],
            etl_resolve_column_pairs($rows, ['a' => 'col_a', 'x' => 'col_x', 'c' => 'col_c'], ['col_a', 'col_c'])
        );

        $this->assertSame(
            ['a' => 'a', 'c' => 'c'],
            etl_resolve_column_pairs($rows, [], ['a', 'c'])
        );
    }

    public function testParseCsvStreamReadsHeaderAndQuotedRows(): void
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, "name,note\nAlice,\"hello, world\"\nBob,\"line\nbreak\"\n");
        rewind($stream);

        $rows = etl_parse_csv_stream($stream);

        $this->assertSame([
            ['name' => 'Alice', 'note' => 'hello, world'],
            ['name' => 'Bob', 'note' => "line\nbreak"],
        ], $rows);
        fclose($stream);
    }

    public function testParseCsvStreamPreservesBackslashesInsideQuotedFields(): void
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, "name,note\nAlice,\"escaped \\\"quote\\\"\"\n");
        rewind($stream);

        $rows = etl_parse_csv_stream($stream);

        $this->assertSame([
            ['name' => 'Alice', 'note' => 'escaped \"quote\"'],
        ], $rows);
        fclose($stream);
    }

    public function testParseCsvStreamHonoursLimit(): void
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, "a,b\n1,2\n3,4\n5,6\n");
        rewind($stream);

        $rows = etl_parse_csv_stream($stream, ',', true, 2);

        $this->assertSame([
            ['a' => '1', 'b' => '2'],
            ['a' => '3', 'b' => '4'],
        ], $rows);
        fclose($stream);
    }

    public function testParseCsvStreamWithoutHeaderIndexesColumnsNumerically(): void
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, "Alice,one\nBob,two\n");
        rewind($stream);

        $rows = etl_parse_csv_stream($stream, ',', false);

        $this->assertSame([
            [0 => 'Alice', 1 => 'one'],
            [0 => 'Bob', 1 => 'two'],
        ], $rows);
        fclose($stream);
    }
}
