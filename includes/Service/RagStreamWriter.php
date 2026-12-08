<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace App\Service;

final class RagStreamWriter
{
    private \Closure $emit;

    public function __construct()
    {
        $this->emit = static function (array $event): void {
            echo json_encode($event, JSON_UNESCAPED_UNICODE) . "\n";
            flush();
        };
    }

    public function start(): void
    {
        while (ob_get_level() > 0) {
            ob_end_flush();
        }

        http_response_code(200);
        header('Content-Type: application/x-ndjson; charset=utf-8');
        header('Cache-Control: no-cache');
        header('X-Accel-Buffering: no');
    }

    public function emitMeta(array $files, bool $tagFallback): void
    {
        $sources   = [];
        $seenNames = [];
        foreach ($files as $file) {
            if (!isset($seenNames[$file['filename']])) {
                $seenNames[$file['filename']] = true;
                $sources[] = [
                    'filename' => $file['filename'],
                    'tags'     => pg_text_array_to_php($file['tags'] ?? '{}'),
                ];
            }
        }

        ($this->emit)(['t' => 'meta', 'sources' => $sources, 'tag_fallback' => $tagFallback]);
    }

    public function emitDelta(string $delta): void
    {
        ($this->emit)(['t' => 'delta', 'v' => $delta]);
    }

    public function emitError(string $message): void
    {
        ($this->emit)(['t' => 'error', 'message' => $message]);
    }

    public function emitDone(string $response): void
    {
        $parsed      = rag_extract_suggestions($response);
        $answer      = rag_strip_context_leaks($parsed['answer']);
        $suggestions = $parsed['suggestions'];

        ($this->emit)([
            't'           => 'done',
            'answer'      => $answer,
            'suggestions' => $suggestions,
            'no_answer'   => rag_is_no_answer($answer, $suggestions),
        ]);
    }
}
