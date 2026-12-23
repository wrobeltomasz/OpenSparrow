<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

require_once __DIR__ . '/rag_helpers.php';
require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/admin_api_errors.php';

function rag_provider(array $config): string
{
    $provider = (string) ($config['provider'] ?? 'ollama');
    if ($provider === 'lmstudio' || $provider === 'vllm') {
        return $provider;
    }

    return 'ollama';
}

function rag_generate(array $config, string $prompt): array
{
    $provider = rag_provider($config);
    if ($provider === 'lmstudio' || $provider === 'vllm') {
        return rag_call_openai_compatible(
            (string) ($config['ollama_url'] ?? ''),
            (string) ($config['ollama_model'] ?? ''),
            $prompt,
            (int) ($config['ollama_timeout'] ?? 120),
            (bool) ($config['ollama_ssl_verify'] ?? true),
            secret_decrypt((string) ($config['ollama_api_key_enc'] ?? ''))
        );
    }

    return rag_call_ollama(
        (string) ($config['ollama_url'] ?? ''),
        (string) ($config['ollama_model'] ?? ''),
        $prompt,
        (int) ($config['ollama_timeout'] ?? 120),
        (bool) ($config['ollama_ssl_verify'] ?? true),
        secret_decrypt((string) ($config['ollama_api_key_enc'] ?? ''))
    );
}

function rag_generate_stream(array $config, string $prompt, ?callable $onDelta = null): array
{
    $provider = rag_provider($config);
    if ($provider === 'lmstudio' || $provider === 'vllm') {
        return rag_call_openai_compatible_stream(
            (string) ($config['ollama_url'] ?? ''),
            (string) ($config['ollama_model'] ?? ''),
            $prompt,
            (int) ($config['ollama_timeout'] ?? 120),
            (bool) ($config['ollama_ssl_verify'] ?? true),
            secret_decrypt((string) ($config['ollama_api_key_enc'] ?? '')),
            $onDelta
        );
    }

    return rag_call_ollama_stream(
        (string) ($config['ollama_url'] ?? ''),
        (string) ($config['ollama_model'] ?? ''),
        $prompt,
        (int) ($config['ollama_timeout'] ?? 120),
        (bool) ($config['ollama_ssl_verify'] ?? true),
        secret_decrypt((string) ($config['ollama_api_key_enc'] ?? '')),
        $onDelta
    );
}

function rag_list_models(string $provider, string $baseUrl, bool $sslVerify, ?string $apiKey): array
{
    if (!function_exists('curl_init')) {
        throw new AdminApiMessage('cURL extension required.');
    }

    if ($provider === 'lmstudio' || $provider === 'vllm') {
        return rag_openai_compatible_list_models($baseUrl, $sslVerify, $apiKey);
    }

    return rag_ollama_list_models($baseUrl, $sslVerify, $apiKey);
}

function rag_ollama_list_models(string $baseUrl, bool $sslVerify, ?string $apiKey): array
{
    $headers = $apiKey !== null && $apiKey !== '' ? ['Authorization: Bearer ' . $apiKey] : [];
    $tagsUrl = rtrim($baseUrl, '/') . '/api/tags';

    $curlHandle = curl_init($tagsUrl);
    if ($curlHandle === false) {
        throw new AdminApiMessage('Failed to initialize cURL.');
    }
    curl_setopt_array($curlHandle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => HTTP_CLIENT_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => HTTP_CLIENT_CONNECT_TIMEOUT,
        CURLOPT_SSL_VERIFYPEER => $sslVerify,
        CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    $response = curl_exec($curlHandle);
    $httpCode = (int) curl_getinfo($curlHandle, CURLINFO_HTTP_CODE);
    $curlError = curl_error($curlHandle);

    if ($response === false || $response === '') {
        throw new AdminApiMessage('Cannot reach Ollama: ' . ($curlError ?: 'no response'));
    }
    if ($httpCode !== 200) {
        throw new AdminApiMessage('Ollama returned HTTP ' . $httpCode . '.');
    }

    $data = json_decode($response, true);
    if (!is_array($data)) {
        throw new AdminApiMessage('Unexpected response from Ollama.');
    }

    $models = [];
    foreach ($data['models'] ?? [] as $model) {
        $models[] = [
            'name' => (string) ($model['name'] ?? ''),
            'size' => (int) ($model['size'] ?? 0),
            'modified' => (string) ($model['modified_at'] ?? $model['modified'] ?? ''),
        ];
    }

    $version = '';
    $versionCurlHandle = curl_init(rtrim($baseUrl, '/') . '/api/version');
    if ($versionCurlHandle !== false) {
        curl_setopt_array($versionCurlHandle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => HTTP_CLIENT_TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => HTTP_CLIENT_CONNECT_TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => $sslVerify,
            CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $versionResponse = curl_exec($versionCurlHandle);
        if ($versionResponse !== false) {
            $versionData = json_decode($versionResponse, true);
            $version = (string) ($versionData['version'] ?? '');
        }
    }

    return ['models' => $models, 'version' => $version];
}

function rag_openai_compatible_list_models(string $baseUrl, bool $sslVerify, ?string $apiKey): array
{
    $headers = $apiKey !== null && $apiKey !== '' ? ['Authorization: Bearer ' . $apiKey] : [];
    $modelsUrl = rtrim($baseUrl, '/') . '/v1/models';

    $curlHandle = curl_init($modelsUrl);
    if ($curlHandle === false) {
        throw new AdminApiMessage('Failed to initialize cURL.');
    }
    curl_setopt_array($curlHandle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => HTTP_CLIENT_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => HTTP_CLIENT_CONNECT_TIMEOUT,
        CURLOPT_SSL_VERIFYPEER => $sslVerify,
        CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    $response = curl_exec($curlHandle);
    $httpCode = (int) curl_getinfo($curlHandle, CURLINFO_HTTP_CODE);
    $curlError = curl_error($curlHandle);

    if ($response === false || $response === '') {
        throw new AdminApiMessage('Cannot reach the model server: ' . ($curlError ?: 'no response'));
    }
    if ($httpCode !== 200) {
        throw new AdminApiMessage('Model server returned HTTP ' . $httpCode . '.');
    }

    $data = json_decode($response, true);
    if (!is_array($data) || !is_array($data['data'] ?? null)) {
        throw new AdminApiMessage('Unexpected response from the model server.');
    }

    $models = [];
    foreach ($data['data'] as $model) {
        $models[] = [
            'name' => (string) ($model['id'] ?? ''),
            'size' => 0,
            'modified' => '',
        ];
    }

    return ['models' => $models, 'version' => ''];
}

function rag_lmstudio_list_models(string $baseUrl, bool $sslVerify, ?string $apiKey): array
{
    return rag_openai_compatible_list_models($baseUrl, $sslVerify, $apiKey);
}

function rag_call_openai_compatible(
    string $baseUrl,
    string $model,
    string $prompt,
    int $timeout = 120,
    bool $sslVerify = true,
    ?string $apiKey = null
): array {
    if (!function_exists('curl_init')) {
        throw new RuntimeException('cURL extension is required for the model integration.');
    }

    $started = hrtime(true);
    $url = rtrim($baseUrl, '/') . '/v1/chat/completions';
    $payload = json_encode([
        'model' => $model,
        'messages' => [['role' => 'user', 'content' => $prompt]],
        'stream' => false,
    ]);

    $headers = ['Content-Type: application/json'];
    if ($apiKey !== null && $apiKey !== '') {
        $headers[] = 'Authorization: Bearer ' . $apiKey;
    }

    $curlHandle = curl_init($url);
    if ($curlHandle === false) {
        throw new RuntimeException('Failed to initialize cURL.');
    }
    curl_setopt_array($curlHandle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => HTTP_CLIENT_CONNECT_TIMEOUT,
        CURLOPT_SSL_VERIFYPEER => $sslVerify,
        CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
    ]);

    $response = curl_exec($curlHandle);
    $curlError = curl_error($curlHandle);

    if ($response === false) {
        throw new RuntimeException('Model endpoint unreachable: ' . $curlError);
    }

    $data = json_decode($response, true);
    if (!is_array($data)) {
        throw new RuntimeException('Model endpoint returned invalid response.');
    }

    $message = $data['choices'][0]['message']['content'] ?? null;
    if ($message === null) {
        if (isset($data['error'])) {
            $error = is_array($data['error'])
                ? (string) ($data['error']['message'] ?? 'unknown')
                : (string) $data['error'];
            throw new RuntimeException('Model error: ' . $error);
        }
        throw new RuntimeException('Unexpected model response format.');
    }

    $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];

    return [
        'response' => (string) $message,
        'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
        'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
        'total_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
    ];
}

function rag_call_lmstudio(
    string $baseUrl,
    string $model,
    string $prompt,
    int $timeout = 120,
    bool $sslVerify = true,
    ?string $apiKey = null
): array {
    return rag_call_openai_compatible($baseUrl, $model, $prompt, $timeout, $sslVerify, $apiKey);
}

function rag_call_openai_compatible_stream(
    string $baseUrl,
    string $model,
    string $prompt,
    int $timeout = 120,
    bool $sslVerify = true,
    ?string $apiKey = null,
    ?callable $onDelta = null
): array {
    if (!function_exists('curl_init')) {
        throw new RuntimeException('cURL extension is required for the model integration.');
    }

    $started = hrtime(true);
    $url = rtrim($baseUrl, '/') . '/v1/chat/completions';
    $payload = json_encode([
        'model' => $model,
        'messages' => [['role' => 'user', 'content' => $prompt]],
        'stream' => true,
        'stream_options' => ['include_usage' => true],
    ]);

    $headers = ['Content-Type: application/json'];
    if ($apiKey !== null && $apiKey !== '') {
        $headers[] = 'Authorization: Bearer ' . $apiKey;
    }

    $assembledAnswer = '';
    $promptTokens = 0;
    $completionTokens = 0;
    $streamError = null;
    $streamDone = false;
    $lineBuffer = '';
    $dataBuffer = '';
    $plainResponse = '';

    $processData = function (string $data) use (
        $onDelta,
        &$assembledAnswer,
        &$promptTokens,
        &$completionTokens,
        &$streamError,
        &$streamDone
    ): void {
        if ($data === '[DONE]') {
            $streamDone = true;
            return;
        }
        $token = json_decode($data, true);
        if (!is_array($token)) {
            return;
        }
        if (isset($token['error'])) {
            $error = is_array($token['error'])
                ? (string) ($token['error']['message'] ?? 'unknown')
                : (string) $token['error'];
            $streamError = 'Model error: ' . $error;
            return;
        }
        $delta = $token['choices'][0]['delta']['content'] ?? '';
        if (is_string($delta) && $delta !== '') {
            $assembledAnswer .= $delta;
            if ($onDelta !== null) {
                ($onDelta)($delta);
            }
        }
        if (is_array($token['usage'] ?? null)) {
            $promptTokens = (int) ($token['usage']['prompt_tokens'] ?? 0);
            $completionTokens = (int) ($token['usage']['completion_tokens'] ?? 0);
        }
    };

    $writeCallback = function (
        $curlHandle,
        string $chunk
    ) use (
        $processData,
        &$lineBuffer,
        &$dataBuffer,
        &$plainResponse
    ): int {
        $lineBuffer .= $chunk;
        while (($newline = strpos($lineBuffer, "\n")) !== false) {
            $line = substr($lineBuffer, 0, $newline);
            $lineBuffer = substr($lineBuffer, $newline + 1);
            $trimmed = trim($line);
            if ($trimmed === '') {
                if ($dataBuffer !== '') {
                    $processData($dataBuffer);
                    $dataBuffer = '';
                }
            } elseif (str_starts_with($trimmed, 'data:')) {
                $payload = trim(substr($trimmed, 5));
                $dataBuffer = $dataBuffer === '' ? $payload : $dataBuffer . "\n" . $payload;
            } else {
                $plainResponse .= $line . "\n";
            }
        }
        return strlen($chunk);
    };

    $curlHandle = curl_init($url);
    if ($curlHandle === false) {
        throw new RuntimeException('Failed to initialize cURL.');
    }
    curl_setopt_array($curlHandle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => HTTP_CLIENT_CONNECT_TIMEOUT,
        CURLOPT_SSL_VERIFYPEER => $sslVerify,
        CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
        CURLOPT_WRITEFUNCTION => $writeCallback,
    ]);

    $response = curl_exec($curlHandle);
    $httpCode = (int) curl_getinfo($curlHandle, CURLINFO_HTTP_CODE);
    $curlError = curl_error($curlHandle);

    if ($response === false) {
        throw new RuntimeException('Model endpoint unreachable: ' . $curlError);
    }

    $remainingLine = trim($lineBuffer);
    if ($remainingLine !== '') {
        if (str_starts_with($remainingLine, 'data:')) {
            $payload = trim(substr($remainingLine, 5));
            $dataBuffer = $dataBuffer === '' ? $payload : $dataBuffer . "\n" . $payload;
        } else {
            $plainResponse .= $remainingLine;
        }
    }
    if ($dataBuffer !== '') {
        $processData($dataBuffer);
    }
    if ($streamError !== null) {
        throw new RuntimeException($streamError);
    }

    $plainError = null;
    $plainData = json_decode(trim($plainResponse), true);
    if (is_array($plainData) && isset($plainData['error'])) {
        $plainError = is_array($plainData['error'])
            ? (string) ($plainData['error']['message'] ?? 'unknown')
            : (string) $plainData['error'];
    }
    if ($httpCode < 200 || $httpCode >= 300) {
        if ($plainError !== null) {
            throw new RuntimeException('Model error: ' . $plainError);
        }
        throw new RuntimeException('Model endpoint returned HTTP ' . $httpCode . '.');
    }
    if (!$streamDone) {
        if ($plainError !== null) {
            throw new RuntimeException('Model error: ' . $plainError);
        }
        throw new RuntimeException('Model endpoint returned incomplete response.');
    }

    return [
        'response' => $assembledAnswer,
        'prompt_tokens' => $promptTokens,
        'completion_tokens' => $completionTokens,
        'total_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
    ];
}

function rag_call_lmstudio_stream(
    string $baseUrl,
    string $model,
    string $prompt,
    int $timeout = 120,
    bool $sslVerify = true,
    ?string $apiKey = null,
    ?callable $onDelta = null
): array {
    return rag_call_openai_compatible_stream($baseUrl, $model, $prompt, $timeout, $sslVerify, $apiKey, $onDelta);
}
