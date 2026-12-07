<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Rag;

use PHPUnit\Framework\TestCase;

final class RagTextHelpersTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/rag_text_helpers.php';
    }

    public function testTextArrayRoundTrip(): void
    {
        $this->assertSame([], pg_text_array_to_php('{}'));
        $this->assertSame(['alpha', 'beta'], pg_text_array_to_php('{"alpha","beta"}'));
        $this->assertSame('{"alpha","beta"}', php_array_to_pg_text(['alpha', 'beta']));
        $this->assertSame('{}', php_array_to_pg_text([]));
    }

    public function testChunkingSplitsLongTextAtSentenceBoundaries(): void
    {
        $sentences = [];
        foreach (range(1, 10) as $number) {
            $sentences[] = 'Sentence number ' . $number . ' with some padding words.';
        }
        $chunks = rag_chunk_text(implode(' ', $sentences), 120, 20);

        $this->assertGreaterThan(1, count($chunks));
        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(120, mb_strlen($chunk));
        }
    }

    public function testChunkingReturnsNothingForEmptyText(): void
    {
        $this->assertSame([], rag_chunk_text('   '));
    }

    public function testQualifiedViewParserSplitsSchemaAndName(): void
    {
        $this->assertSame(['schema' => 'app', 'view' => 'my_view'], rag_parse_qualified_view('app.my_view'));
        $this->assertNull(rag_parse_qualified_view('my_view'));
        $this->assertNull(rag_parse_qualified_view('bad-name.view'));
    }

    public function testDecimalScaleCapsAtSixDigits(): void
    {
        $this->assertSame(2, rag_decimal_scale('12.34'));
        $this->assertSame(0, rag_decimal_scale('12'));
        $this->assertSame(6, rag_decimal_scale('0.12345678'));
    }
}
