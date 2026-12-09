<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Security;

use PHPUnit\Framework\TestCase;

final class SqlEditorGuardTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../../includes/admin/context.php';
        require_once __DIR__ . '/../../includes/admin/sql_editor.php';
    }

    public function testValidateRejectsDdlAndUnknownVerbs(): void
    {
        $this->assertNotNull(sql_editor_validate('DROP TABLE contacts'));
        $this->assertNotNull(sql_editor_validate('CREATE TABLE contacts (id int)'));
        $this->assertNotNull(sql_editor_validate('ALTER TABLE contacts ADD COLUMN x int'));
        $this->assertNotNull(sql_editor_validate('TRUNCATE TABLE contacts'));
        $this->assertNotNull(sql_editor_validate(''));
    }

    public function testValidateRejectsSelectInto(): void
    {
        $this->assertSame(
            'SELECT INTO is not allowed (it creates a table).',
            sql_editor_validate('SELECT * INTO temp_contacts FROM contacts')
        );
    }

    public function testValidateRejectsWithSelectInto(): void
    {
        $this->assertSame(
            'SELECT INTO is not allowed (it creates a table).',
            sql_editor_validate('WITH source AS (SELECT 1 AS id) SELECT * INTO temp_t FROM source')
        );
    }

    public function testValidateRejectsExplainAnalyze(): void
    {
        $statements = [
            'EXPLAIN ANALYZE DELETE FROM contacts',
            'EXPLAIN VERBOSE ANALYZE DELETE FROM contacts',
            'EXPLAIN (ANALYZE) SELECT 1',
            'EXPLAIN (ANALYZE TRUE, COSTS OFF) SELECT 1',
            'EXPLAIN /* options */ (COSTS OFF, ANALYZE) SELECT 1',
        ];

        foreach ($statements as $statement) {
            $this->assertSame('EXPLAIN ANALYZE is not allowed.', sql_editor_validate($statement), $statement);
        }
    }

    public function testExplainAnalyzeDetectionIgnoresTheExplainedStatement(): void
    {
        $this->assertNull(sql_editor_validate("EXPLAIN SELECT 'ANALYZE'"));
        $this->assertNull(sql_editor_validate('EXPLAIN SELECT analyze FROM contacts'));
        $this->assertNull(sql_editor_validate('EXPLAIN SELECT 1 /* ANALYZE */'));
    }

    public function testValidateAllowsReadStatements(): void
    {
        $this->assertNull(sql_editor_validate('SELECT id, name FROM contacts'));
        $this->assertNull(sql_editor_validate('EXPLAIN SELECT id FROM contacts'));
        $this->assertNull(sql_editor_validate('TABLE contacts'));
        $this->assertNull(sql_editor_validate('VALUES (1, 2)'));
        $this->assertNull(sql_editor_validate('SHOW search_path'));
        $this->assertNull(sql_editor_validate('WITH cte AS (SELECT 1) SELECT * FROM cte'));
    }

    public function testValidateAllowsWriteVerbs(): void
    {
        $this->assertNull(sql_editor_validate('INSERT INTO contacts (id) VALUES (1)'));
        $this->assertNull(sql_editor_validate('UPDATE contacts SET name = $1'));
        $this->assertNull(sql_editor_validate('DELETE FROM contacts'));
        $this->assertNull(sql_editor_validate('MERGE INTO contacts USING source ON true WHEN MATCHED THEN DO NOTHING'));
    }

    public function testValidateIgnoresKeywordsInsideStringsCommentsAndDollarQuotes(): void
    {
        $this->assertNull(sql_editor_validate("SELECT 'ANALYZE INTO' AS x"));
        $this->assertNull(sql_editor_validate('SELECT 1 /* INTO */'));
        $this->assertNull(sql_editor_validate("SELECT 1 -- INTO ANALYZE\n"));
        $this->assertNull(sql_editor_validate('SELECT $$ INTO ANALYZE $$ AS x'));
    }

    public function testIsWriteClassification(): void
    {
        $this->assertTrue(sql_editor_is_write('INSERT INTO contacts (id) VALUES (1)'));
        $this->assertTrue(sql_editor_is_write('UPDATE contacts SET name = $1'));
        $this->assertTrue(sql_editor_is_write('DELETE FROM contacts'));
        $this->assertTrue(sql_editor_is_write('MERGE INTO contacts USING source ON true WHEN MATCHED THEN DO NOTHING'));
        $this->assertTrue(sql_editor_is_write('WITH d AS (DELETE FROM contacts RETURNING id) SELECT * FROM d'));

        $this->assertFalse(sql_editor_is_write('SELECT * FROM contacts'));
        $this->assertFalse(sql_editor_is_write('EXPLAIN SELECT * FROM contacts'));
        $this->assertFalse(sql_editor_is_write('TABLE contacts'));
        $this->assertFalse(sql_editor_is_write('VALUES (1)'));
        $this->assertFalse(sql_editor_is_write('SHOW search_path'));
    }

    public function testFirstKeywordSkipsLeadingComments(): void
    {
        $this->assertSame('SELECT', sql_editor_first_keyword("-- comment\nSELECT 1"));
        $this->assertSame('WITH', sql_editor_first_keyword('/* c */ WITH x AS (SELECT 1) SELECT * FROM x'));
    }
}
