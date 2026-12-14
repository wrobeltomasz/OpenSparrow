<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/v1/models') {
    if (empty($_SERVER['HTTP_AUTHORIZATION']) || $_SERVER['HTTP_AUTHORIZATION'] !== 'Bearer secret-key') {
        header('Content-Type: application/json');
        http_response_code(401);
        echo json_encode(['error' => ['message' => 'missing auth']]);
        exit;
    }
    header('Content-Type: application/json');
    echo json_encode(['object' => 'list', 'data' => [
        ['id' => 'lm-studio-model-a', 'object' => 'model', 'owned_by' => 'local'],
        ['id' => 'lm-studio-model-b', 'object' => 'model', 'owned_by' => 'local'],
    ]]);
    exit;
}

$body = json_decode((string) file_get_contents('php://input'), true);
$model = (string) ($body['model'] ?? 'ok');
$stream = !empty($body['stream']);

if ($model === 'error') {
    header('Content-Type: application/json');
    http_response_code(400);
    echo json_encode(['error' => ['message' => 'boom']]);
    exit;
}

if ($model === 'noresponse') {
    header('Content-Type: application/json');
    echo json_encode(['choices' => [['message' => ['role' => 'assistant']]]]);
    exit;
}

if ($model === 'auth') {
    if (empty($_SERVER['HTTP_AUTHORIZATION']) || $_SERVER['HTTP_AUTHORIZATION'] !== 'Bearer secret-key') {
        header('Content-Type: application/json');
        echo json_encode(['error' => ['message' => 'missing auth']]);
        exit;
    }
}

$chunks = [
    ['choices' => [['delta' => ['content' => 'Hello'], 'finish_reason' => null]], 'usage' => null],
    ['choices' => [['delta' => ['content' => ' world'], 'finish_reason' => null]], 'usage' => null],
    ['choices' => [['delta' => ['content' => '!'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 7, 'completion_tokens' => 3]],
];

if ($stream) {
    header('Content-Type: text/event-stream; charset=utf-8');
    foreach ($chunks as $chunk) {
        if (empty($body['stream_options']['include_usage'])) {
            $chunk['usage'] = null;
        }
        echo 'data: ' . json_encode($chunk) . "\n\n";
    }
    if ($model !== 'incomplete') {
        echo "data: [DONE]\n\n";
    }
    exit;
}

header('Content-Type: application/json');
echo json_encode([
    'choices' => [['message' => ['content' => 'Hello world!', 'role' => 'assistant'], 'finish_reason' => 'stop']],
    'usage' => ['prompt_tokens' => 7, 'completion_tokens' => 3],
]);
exit;
