<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Rag;

use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RagLmStudioClientTest extends TestCase
{
    private static ?int $port = null;

    private static $serverProcess = null;

    private static array $serverPipes = [];

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('curl_init')) {
            return;
        }
        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/rag_provider.php';

        self::$port = self::freePort();
        self::$serverProcess = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/fixtures/lmstudio_stub.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            self::$serverPipes,
            dirname(__DIR__, 2)
        );
        self::waitForServer();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$serverProcess !== null) {
            proc_terminate(self::$serverProcess);
            foreach (self::$serverPipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close(self::$serverProcess);
            self::$serverProcess = null;
        }
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        $name = stream_socket_get_name($socket, false);
        $port = (int) substr((string) strrchr((string) $name, ':'), 1);
        fclose($socket);
        return $port;
    }

    private static function waitForServer(): void
    {
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $handle = @fsockopen('127.0.0.1', self::$port, $errorCode, $errorMessage, 1);
            if ($handle !== false) {
                fclose($handle);
                return;
            }
            usleep(100000);
        }
    }

    private function baseUrl(): string
    {
        return 'http://127.0.0.1:' . self::$port;
    }

    private function config(string $model = 'ok'): array
    {
        return [
            'provider' => 'lmstudio',
            'ollama_url' => $this->baseUrl(),
            'ollama_model' => $model,
            'ollama_timeout' => 10,
            'ollama_ssl_verify' => true,
        ];
    }

    public function testProviderFallsBackToOllamaWhenAbsentOrUnknown(): void
    {
        $this->assertSame('ollama', rag_provider([]));
        $this->assertSame('ollama', rag_provider(['provider' => 'bogus']));
        $this->assertSame('lmstudio', rag_provider(['provider' => 'lmstudio']));
        $this->assertSame('vllm', rag_provider(['provider' => 'vllm']));
    }

    public function testNonStreamCallReturnsParsedResponse(): void
    {
        $result = rag_generate($this->config(), 'prompt');

        $this->assertSame('Hello world!', $result['response']);
        $this->assertSame(7, $result['prompt_tokens']);
        $this->assertSame(3, $result['completion_tokens']);
        $this->assertGreaterThanOrEqual(0, $result['total_ms']);
    }

    public function testStreamCallAssemblesDeltasAndReportsTokens(): void
    {
        $deltas = [];
        $result = rag_generate_stream(
            $this->config(),
            'prompt',
            static function (string $delta) use (&$deltas): void {
                $deltas[] = $delta;
            }
        );

        $this->assertSame(['Hello', ' world', '!'], $deltas);
        $this->assertSame('Hello world!', $result['response']);
        $this->assertSame(7, $result['prompt_tokens']);
        $this->assertSame(3, $result['completion_tokens']);
    }

    public function testErrorResponseThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Model error: boom');

        rag_call_lmstudio($this->baseUrl(), 'error', 'prompt');
    }

    public function testStreamErrorResponseThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Model error: boom');

        rag_generate_stream($this->config('error'), 'prompt');
    }

    public function testIncompleteStreamThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Model endpoint returned incomplete response.');

        rag_generate_stream($this->config('incomplete'), 'prompt');
    }

    public function testMissingContentThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unexpected model response format.');

        rag_call_lmstudio($this->baseUrl(), 'noresponse', 'prompt');
    }

    public function testApiKeyIsSentAsBearerHeader(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Model error: missing auth');

        rag_call_lmstudio($this->baseUrl(), 'auth', 'prompt', 10, true, null);
    }

    public function testApiKeyAuthenticatesTheRequest(): void
    {
        $result = rag_call_lmstudio($this->baseUrl(), 'auth', 'prompt', 10, true, 'secret-key');

        $this->assertSame('Hello world!', $result['response']);
    }

    public function testUnreachableHostThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Model endpoint unreachable');

        rag_call_lmstudio('http://127.0.0.1:1', 'ok', 'prompt', 2, true, null);
    }

    public function testListModelsReadsLmStudioEndpoint(): void
    {
        $result = rag_list_models('lmstudio', $this->baseUrl(), true, 'secret-key');

        $this->assertSame('lm-studio-model-a', $result['models'][0]['name']);
        $this->assertSame(0, $result['models'][0]['size']);
        $this->assertSame('', $result['version']);
    }
}
