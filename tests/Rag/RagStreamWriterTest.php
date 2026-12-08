<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Rag;

use App\Service\RagStreamWriter;
use PHPUnit\Framework\TestCase;

final class RagStreamWriterTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/rag_helpers.php';
    }

    public function testEmitMetaDeduplicatesFilesAndParsesTags(): void
    {
        $event = $this->capture(static function (RagStreamWriter $writer): void {
            $writer->emitMeta([
                ['filename' => 'a.txt', 'tags' => '{alpha,beta}'],
                ['filename' => 'a.txt', 'tags' => '{alpha,beta}'],
                ['filename' => 'b.txt', 'tags' => '{}'],
            ], true);
        });

        $this->assertSame('meta', $event['t']);
        $this->assertTrue($event['tag_fallback']);
        $this->assertSame([
            ['filename' => 'a.txt', 'tags' => ['alpha', 'beta']],
            ['filename' => 'b.txt', 'tags' => []],
        ], $event['sources']);
    }

    public function testEmitDeltaProducesRawTokenEvent(): void
    {
        $event = $this->capture(static function (RagStreamWriter $writer): void {
            $writer->emitDelta('Hello');
        });

        $this->assertSame(['t' => 'delta', 'v' => 'Hello'], $event);
    }

    public function testEmitErrorCarriesGenericMessage(): void
    {
        $event = $this->capture(static function (RagStreamWriter $writer): void {
            $writer->emitError('The assistant failed mid-answer. Please try again.');
        });

        $this->assertSame([
            't'       => 'error',
            'message' => 'The assistant failed mid-answer. Please try again.',
        ], $event);
    }

    public function testEmitDonePostProcessesAnswerAndSuggestions(): void
    {
        $event = $this->capture(static function (RagStreamWriter $writer): void {
            $writer->emitDone("Answer text.\nFOLLOW UP: [\"First\",\"Second\"]");
        });

        $this->assertSame('done', $event['t']);
        $this->assertSame('Answer text.', $event['answer']);
        $this->assertSame(['First', 'Second'], $event['suggestions']);
        $this->assertFalse($event['no_answer']);
    }

    private function capture(callable $action): array
    {
        $writer = new RagStreamWriter();

        ob_start();
        $action($writer);
        $output = (string) ob_get_clean();

        return json_decode(trim($output), true);
    }
}
