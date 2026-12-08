<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

final class FilesHttpTest extends TestCase
{
    private const USER_AGENT = 'FilesHttpTest/1.0';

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
        $this->cookieJar = tempnam(sys_get_temp_dir(), 'os_files_');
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
     * @return array{status: int, body: string, headers: string}
     */
    private function request(string $method, string $path, array $headers = [], array|string|null $body = null): array
    {
        $handle = curl_init($this->baseUrl() . $path);
        $curlHeaders = array_merge(['User-Agent: ' . self::USER_AGENT], $headers);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEJAR      => $this->cookieJar,
            CURLOPT_COOKIEFILE     => $this->cookieJar,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $curlHeaders,
            CURLOPT_TIMEOUT        => 15,
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }
        $response = (string) curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $headerSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
        curl_close($handle);

        return [
            'status'  => $status,
            'body'    => substr($response, $headerSize),
            'headers' => substr($response, 0, $headerSize),
        ];
    }

    private function login(): string
    {
        $page = $this->request('GET', '/login.php');
        preg_match('/name="csrf_token"\s+value="([^"]+)"/', $page['body'], $match);
        $this->assertNotEmpty($match[1] ?? null, 'No login CSRF token found.');

        $this->request(
            'POST',
            '/login.php',
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['csrf_token' => $match[1], 'username' => 'demo.anna', 'password' => 'test'])
        );

        $dashboard = $this->request('GET', '/dashboard.php');
        preg_match('/name="csrf-token"\s+content="([a-f0-9]{64})"/', $dashboard['body'], $tokenMatch);
        $this->assertNotEmpty($tokenMatch[1] ?? null, 'No API CSRF token found.');

        return $tokenMatch[1];
    }

    private function uploadMultipart(string $csrfToken, string $fileName, string $tmpPath, string $mime): array
    {
        $file = new \CURLFile($tmpPath, $mime, $fileName);

        return $this->request('POST', '/api/files.php', [], [
            'action'     => 'upload',
            'csrf_token' => $csrfToken,
            'file'       => $file,
        ]);
    }

    private function deleteFile(string $csrfToken, string $uuid): array
    {
        return $this->request(
            'POST',
            '/api/files.php',
            ['Content-Type: application/json'],
            json_encode(['action' => 'delete', 'csrf_token' => $csrfToken, 'uuid' => $uuid])
        );
    }

    private function listFiles(): array
    {
        return $this->request('GET', '/api/files.php?action=list');
    }

    public function testUploadValidationRejectsMissingAndDisallowedFiles(): void
    {
        $csrfToken = $this->login();

        $noFile = $this->request('POST', '/api/files.php', [], ['action' => 'upload', 'csrf_token' => $csrfToken]);
        $this->assertSame(400, $noFile['status']);

        $disallowedPath = tempnam(sys_get_temp_dir(), 'os_exe_');
        $disallowed = $this->uploadMultipart($csrfToken, 'probe.exe', $disallowedPath, 'application/octet-stream');
        unlink($disallowedPath);
        $this->assertSame(415, $disallowed['status']);
        $this->assertStringContainsString('not allowed', $disallowed['body']);
    }

    public function testUploadListAndDeleteRoundTrip(): void
    {
        $csrfToken = $this->login();

        $pngPath = tempnam(sys_get_temp_dir(), 'os_png_');
        file_put_contents($pngPath, $this->onePixelPng());

        $upload = $this->uploadMultipart($csrfToken, 'os_probe.png', $pngPath, 'image/png');
        unlink($pngPath);

        $this->assertSame(201, $upload['status']);
        $decoded = json_decode($upload['body'], true);
        $this->assertIsArray($decoded);
        $uuid = (string) ($decoded['file']['uuid'] ?? '');
        $this->assertNotEmpty($uuid);

        $list = $this->listFiles();
        $this->assertSame(200, $list['status']);
        $this->assertStringContainsString($uuid, $list['body']);

        $delete = $this->deleteFile($csrfToken, $uuid);
        $this->assertSame(200, $delete['status']);
        $this->assertStringContainsString('"deleted":true', $delete['body']);

        $this->cleanupFile($uuid);
    }

    private function onePixelPng(): string
    {
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true
        );
        return $png !== false ? $png : '';
    }

    private function cleanupFile(string $uuid): void
    {
        require_once __DIR__ . '/../../includes/db.php';
        $conn = db_connect();
        $result = pg_query_params(
            $conn,
            'SELECT storage_path FROM ' . sys_table('files') . ' WHERE uuid = $1',
            [$uuid]
        );
        $storagePath = $result ? (string) pg_fetch_result($result, 0, 'storage_path') : '';

        pg_query_params($conn, 'DELETE FROM ' . sys_table('files') . ' WHERE uuid = $1', [$uuid]);

        if ($storagePath !== '') {
            $physical = dirname(__DIR__, 2) . '/' . trim($storagePath, '/');
            if (is_file($physical)) {
                unlink($physical);
            }
        }
    }
}
