<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Rag;

use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RagOllamaClientTest extends TestCase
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
        require_once __DIR__ . '/../../includes/rag_helpers.php';

        self::$port = self::freePort();
        self::$serverProcess = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/fixtures/ollama_stub.php'],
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

    public function testNonStreamCallReturnsParsedResponse(): void
    {
        $result = rag_call_ollama($this->baseUrl(), 'ok', 'prompt');

        $this->assertSame('Hello world!', $result['response']);
        $this->assertSame(7, $result['prompt_tokens']);
        $this->assertSame(3, $result['completion_tokens']);
        $this->assertSame(3, $result['total_ms']);
    }

    public function testStreamCallAssemblesDeltasAndReportsTokens(): void
    {
        $deltas = [];
        $result = rag_call_ollama_stream(
            $this->baseUrl(),
            'ok',
            'prompt',
            10,
            true,
            null,
            static function (string $delta) use (&$deltas): void {
                $deltas[] = $delta;
            }
        );

        $this->assertSame(['Hello', ' world', '!'], $deltas);
        $this->assertSame('Hello world!', $result['response']);
        $this->assertSame(7, $result['prompt_tokens']);
        $this->assertSame(3, $result['completion_tokens']);
        $this->assertSame(3, $result['total_ms']);
    }

    public function testErrorResponseThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Ollama error: boom');

        rag_call_ollama($this->baseUrl(), 'error', 'prompt');
    }

    public function testMissingResponseKeyThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unexpected Ollama response format.');

        rag_call_ollama($this->baseUrl(), 'noresponse', 'prompt');
    }

    public function testApiKeyIsSentAsBearerHeader(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Ollama error: missing auth');

        rag_call_ollama($this->baseUrl(), 'auth', 'prompt', 10, true, null);
    }

    public function testApiKeyAuthenticatesTheRequest(): void
    {
        $result = rag_call_ollama($this->baseUrl(), 'auth', 'prompt', 10, true, 'secret-key');

        $this->assertSame('Hello world!', $result['response']);
    }

    public function testUnreachableHostThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Ollama unreachable');

        rag_call_ollama('http://127.0.0.1:1', 'ok', 'prompt', 2, true, null);
    }
}
