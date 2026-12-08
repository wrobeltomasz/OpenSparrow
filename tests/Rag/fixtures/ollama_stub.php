<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

$body = json_decode((string) file_get_contents('php://input'), true);
$model = (string) ($body['model'] ?? 'ok');
$stream = !empty($body['stream']);

if ($model === 'error') {
    header('Content-Type: application/json');
    echo json_encode(['error' => 'boom']);
    exit;
}

if ($model === 'noresponse') {
    header('Content-Type: application/json');
    echo json_encode([]);
    exit;
}

if ($model === 'auth') {
    if (empty($_SERVER['HTTP_AUTHORIZATION']) || $_SERVER['HTTP_AUTHORIZATION'] !== 'Bearer secret-key') {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'missing auth']);
        exit;
    }
}

$deltas = [
    ['response' => 'Hello', 'done' => false],
    ['response' => ' world', 'done' => false],
    ['response' => '!', 'done' => true, 'prompt_eval_count' => 7, 'eval_count' => 3, 'total_duration' => 2500000],
];

if ($stream) {
    header('Content-Type: application/x-ndjson; charset=utf-8');
    foreach ($deltas as $line) {
        echo json_encode($line) . "\n";
    }
    exit;
}

header('Content-Type: application/json');
echo json_encode([
    'response'          => 'Hello world!',
    'prompt_eval_count' => 7,
    'eval_count'        => 3,
    'total_duration'    => 2500000,
]);
