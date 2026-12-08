<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

final class DemoHttpTest extends TestCase
{
    private const USER_AGENT = 'DemoHttpTest/1.0';

    private static ?int $port = null;

    private static $serverProcess = null;

    private static array $serverPipes = [];

    private string $cookieJar = '';

    public static function setUpBeforeClass(): void
    {
        if (getenv('OS_TEST_DATABASE') !== '1' || !function_exists('curl_init')) {
            return;
        }
        self::$port = self::freePort();
        self::$serverProcess = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, '-t', 'public'],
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

    protected function setUp(): void
    {
        if (getenv('OS_TEST_DATABASE') !== '1') {
            $this->markTestSkipped('OS_TEST_DATABASE is not enabled.');
        }
        $this->cookieJar = tempnam(sys_get_temp_dir(), 'os_demo_');
    }

    protected function tearDown(): void
    {
        if ($this->cookieJar !== '' && is_file($this->cookieJar)) {
            unlink($this->cookieJar);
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
            $handle = curl_init('http://127.0.0.1:' . self::$port . '/login.php');
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 2,
                CURLOPT_HTTPHEADER => ['User-Agent: ' . self::USER_AGENT],
            ]);
            if (@curl_exec($handle) !== false && curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200) {
                curl_close($handle);
                return;
            }
            curl_close($handle);
            usleep(200000);
        }
    }

    private function baseUrl(): string
    {
        return 'http://127.0.0.1:' . self::$port;
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    private function request(string $method, string $path, array $headers = [], ?string $body = null): array
    {
        $handle = curl_init($this->baseUrl() . $path);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEJAR      => $this->cookieJar,
            CURLOPT_COOKIEFILE     => $this->cookieJar,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => array_merge(['User-Agent: ' . self::USER_AGENT], $headers),
            CURLOPT_TIMEOUT        => 15,
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }
        $response = (string) curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        return ['status' => $status, 'body' => $response];
    }

    private function loginAdmin(): string
    {
        $page = $this->request('GET', '/login.php');
        preg_match('/name="csrf_token"\s+value="([^"]+)"/', $page['body'], $match);
        $this->assertNotEmpty($match[1] ?? null);

        $this->request(
            'POST',
            '/login.php',
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['csrf_token' => $match[1], 'username' => 'admin', 'password' => 'test'])
        );

        $admin = $this->request('GET', '/admin/index.php');
        preg_match('/name="csrf-token"\s+content="([a-f0-9]{64})"/', $admin['body'], $tokenMatch);
        $this->assertNotEmpty($tokenMatch[1] ?? null);

        return $tokenMatch[1];
    }

    private function adminPost(string $csrfToken, string $action, array $body, bool $withCsrf = true): array
    {
        $headers = ['Content-Type: application/json'];
        if ($withCsrf) {
            $headers[] = 'X-CSRF-Token: ' . $csrfToken;
        }

        return $this->request(
            'POST',
            '/admin/api.php?action=' . $action,
            $headers,
            json_encode($body)
        );
    }

    public function testDemoStatusIsReadable(): void
    {
        $this->loginAdmin();

        $response = $this->request('GET', '/admin/api.php?action=demo_status');

        $this->assertSame(200, $response['status']);
        $decoded = json_decode($response['body'], true);
        $this->assertArrayHasKey('installed', $decoded);
    }

    public function testDemoInstallRequiresPostMethod(): void
    {
        $this->loginAdmin();

        $response = $this->request('GET', '/admin/api.php?action=demo_install');

        $this->assertSame(405, $response['status']);
    }

    public function testDemoInstallRejectsMissingCsrf(): void
    {
        $csrfToken = $this->loginAdmin();

        $response = $this->adminPost($csrfToken, 'demo_install', ['type' => 'crm', 'confirm' => 'CONFIRM'], false);

        $this->assertSame(403, $response['status']);
    }

    public function testDemoInstallValidatesType(): void
    {
        $csrfToken = $this->loginAdmin();

        $response = $this->adminPost($csrfToken, 'demo_install', ['type' => 'wrong', 'confirm' => 'CONFIRM']);

        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('Invalid demo type', $response['body']);
    }

    public function testDemoInstallRequiresConfirmation(): void
    {
        $csrfToken = $this->loginAdmin();

        $response = $this->adminPost($csrfToken, 'demo_install', ['type' => 'crm', 'confirm' => '']);

        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('Confirmation required', $response['body']);
    }
}
