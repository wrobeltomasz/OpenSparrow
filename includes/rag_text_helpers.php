<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

function pg_text_array_to_php(string $pgArray): array
{
    $pgArray = trim($pgArray);
    if ($pgArray === '' || $pgArray === '{}') {
        return [];
    }
    $inner = substr($pgArray, 1, -1);
    if ($inner === '') {
        return [];
    }

    return str_getcsv($inner, ',', '"', '\\');
}

function php_array_to_pg_text(array $items): string
{
    if (empty($items)) {
        return '{}';
    }
    $escaped = array_map(function (string $text): string {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $text) . '"';
    }, $items);
    return '{' . implode(',', $escaped) . '}';
}

function rag_chunk_text(string $text, int $chunkSize = 1000, int $overlap = 200): array
{
    $text = preg_replace('/\r\n|\r/', "\n", trim($text));
    if ($text === '') {
        return [];
    }

    $paragraphs = preg_split('/\n{2,}/', $text);
    $paragraphs = array_values(array_filter(array_map('trim', $paragraphs)));

    $chunks  = [];
    $current = '';

    foreach ($paragraphs as $paragraph) {
        if (mb_strlen($paragraph) > $chunkSize) {
            if ($current !== '') {
                $chunks[]  = $current;
                $tailStart = max(0, mb_strlen($current) - $overlap);
                $current   = mb_substr($current, $tailStart);
            }
            $sentences = preg_split('/(?<=[.!?…])\s+/', $paragraph, -1, PREG_SPLIT_NO_EMPTY);
            foreach ($sentences as $sentence) {
                $sentence = trim($sentence);
                if ($sentence === '') {
                    continue;
                }
                if ($current !== '' && mb_strlen($current) + 1 + mb_strlen($sentence) > $chunkSize) {
                    $chunks[]  = $current;
                    $tailStart = max(0, mb_strlen($current) - $overlap);
                    $current   = mb_substr($current, $tailStart) . ' ' . $sentence;
                } else {
                    $current .= ($current !== '' ? ' ' : '') . $sentence;
                }
            }
            continue;
        }

        $separator = $current !== '' ? "\n\n" : '';
        if ($current !== '' && mb_strlen($current) + mb_strlen($separator . $paragraph) > $chunkSize) {
            $chunks[]    = $current;
            $tailStart   = max(0, mb_strlen($current) - $overlap);
            $overlapText = mb_substr($current, $tailStart);
            $current     = $overlapText !== '' ? $overlapText . "\n\n" . $paragraph : $paragraph;
        } else {
            $current .= $separator . $paragraph;
        }
    }

    if ($current !== '') {
        $chunks[] = $current;
    }

    return array_values(array_filter(array_map('trim', $chunks)));
}

function rag_tsquery_expr(): string
{
    return "(SELECT COALESCE(string_agg(lexeme, ' | ')::tsquery, plainto_tsquery('english', \$1))"
        . " FROM unnest(to_tsvector('english', \$1)))";
}

function rag_parse_qualified_view(string $rawView): ?array
{
    $rawView = trim($rawView);
    $identPattern = '[a-zA-Z_][a-zA-Z0-9_]*';
    if (preg_match('/^(' . $identPattern . ')\.(' . $identPattern . ')$/', $rawView, $matches)) {
        return ['schema' => $matches[1], 'view' => $matches[2]];
    }
    return null;
}

function rag_decimal_scale(string $value): int
{
    $dotPosition = strrpos($value, '.');
    return $dotPosition === false ? 0 : min(6, strlen($value) - $dotPosition - 1);
}

function rag_is_no_answer(string $answer, array $suggestions): bool
{
    $normalized = mb_strtolower(trim($answer));
    if ($normalized === '') {
        return true;
    }
    if (str_contains($normalized, 'cannot find this information')) {
        return true;
    }
    return empty($suggestions) && mb_strlen($normalized) < 200;
}

function rag_strip_context_leaks(string $answer): string
{
    $internal = 'PAGE_DATA|AGGREGATES|ROLLUPS|HISTORY|CHATS|COMMENTS';
    $patterns = [

        '/\s*\[(?![Vv]iew:)[^\]]*(?:' . $internal . '|\w+=[^\]\s]+)[^\]]*\]/u',

        '/\s*\((?:[^)]*(?:' . $internal . ')[^)]*|[^)=\s]*\w+=[^)\s]+[^)]*)\)/u',

        '/^\s*(?:by \w+:|ALL ROWS:|<<<(?:' . $internal . ')|(?:' . $internal . ')>>>).*$/mu',

        '/^\s*==\s*[A-Z][A-Z &]*\s*==\s*$/mu',
    ];

    $cleaned = $answer;
    foreach ($patterns as $pattern) {
        $cleaned = preg_replace($pattern, '', $cleaned) ?? $cleaned;
    }

    $cleaned = preg_replace('/[ \t]{2,}/u', ' ', $cleaned) ?? $cleaned;
    $cleaned = preg_replace('/\s+([.,;:!?])/u', '$1', $cleaned) ?? $cleaned;
    $cleaned = preg_replace('/\n{3,}/u', "\n\n", $cleaned) ?? $cleaned;

    return trim($cleaned) === '' ? trim($answer) : trim($cleaned);
}

function rag_extract_suggestions(string $response): array
{
    $marker = '/\**FOLLOW[ _-]?UP\**\s*:/i';
    if (!preg_match($marker, $response)) {
        return ['answer' => trim($response), 'suggestions' => []];
    }

    [$answer, $block] = array_pad(preg_split($marker, $response, 2), 2, '');
    $answer = trim((string) $answer);
    $block  = trim((string) $block);

    $suggestions = [];

    if (preg_match('/\[.*\]/s', $block, $matches)) {
        $parsed = json_decode($matches[0], true);
        if (is_array($parsed)) {
            $suggestions = $parsed;
        } elseif (preg_match_all('/"([^"]*)"/', $matches[0], $quotedMatches)) {
            $suggestions = $quotedMatches[1];
        }
    } else {
        foreach (preg_split('/\r?\n/', $block) as $line) {
            $suggestions[] = preg_replace('/^(?:[-*]|\d+[.)])\s*/', '', trim((string) $line));
        }
    }

    $suggestions = array_slice(
        array_values(array_filter(
            array_map('trim', array_map('strval', $suggestions)),
            fn($suggestion) => $suggestion !== '' && preg_match('/\p{L}/u', $suggestion) === 1
        )),
        0,
        3
    );

    return ['answer' => $answer, 'suggestions' => $suggestions];
}
