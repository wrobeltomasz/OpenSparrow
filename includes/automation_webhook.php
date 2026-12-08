<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

const AUTO_WEBHOOK_RESERVED_HEADERS = [
    'content-type',
    'content-length',
    'user-agent',
    'host',
    'x-sparrow-signature',
];

function auto_webhook_secret(array $action): string
{
    $encoding = (string) ($action['secret_enc'] ?? '');
    if ($encoding !== '') {
        require_once __DIR__ . '/crypto.php';
        return (string) (secret_decrypt($encoding) ?? '');
    }
    return (string) ($action['secret'] ?? '');
}

function auto_webhook_header_map(array $action): array
{
    require_once __DIR__ . '/crypto.php';
    $output = [];
    foreach ((array) ($action['headers_enc'] ?? []) as $name => $encoding) {
        $plain = secret_decrypt((string) $encoding);
        if ($plain !== null) {
            $output[(string) $name] = $plain;
        }
    }
    foreach ((array) ($action['headers'] ?? []) as $name => $headerValue) {
        if (!array_key_exists((string) $name, $output)) {
            $output[(string) $name] = (string) $headerValue;
        }
    }
    return $output;
}

function auto_webhook_headers(array $action, array $record, int $userId, ?array $oldRecord): array
{
    $output = [];
    foreach (auto_webhook_header_map($action) as $name => $template) {
        $name = trim((string) $name);

        if ($name === '' || preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/', $name) !== 1) {
            continue;
        }
        if (in_array(strtolower($name), AUTO_WEBHOOK_RESERVED_HEADERS, true)) {
            continue;
        }
        $headerValue = auto_resolve_template((string) $template, $record, $userId, $oldRecord);
        $headerValue = trim((string) preg_replace('/[\r\n]+/', ' ', $headerValue));
        if ($headerValue === '') {
            continue;
        }
        $output[] = $name . ': ' . $headerValue;
    }
    return $output;
}

function auto_webhook_is_transient(string $curlError, int $httpCode): bool
{
    return $curlError !== '' || $httpCode === 0 || $httpCode === 408 || $httpCode === 429 || $httpCode >= 500;
}
