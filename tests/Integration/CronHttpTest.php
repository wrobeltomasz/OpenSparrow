<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

final class CronHttpTest extends TestCase
{
    private const CRON_SECRET = 'cron-secret-probe-64';

    private static ?int $port = null;

    private static $serverProcess = null;

    private static array $serverPipes = [];

    public static function setUpBeforeClass(): void
    {
        if (getenv('OS_TEST_DATABASE') !== '1' || !function_exists('curl_init')) {
            return;
        }
        self::$port = self::freePort();
        $environment = getenv();
        $environment['CRON_SECRET'] = self::CRON_SECRET;
        self::$serverProcess = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, '-t', 'public'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            self::$serverPipes,
            dirname(__DIR__, 2),
            $environment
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
            $handle = curl_init('http://127.0.0.1:' . self::$port . '/cron.php');
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 2,
            ]);
            if (@curl_exec($handle) !== false && curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 403) {
                curl_close($handle);
                return;
            }
            curl_close($handle);
            usleep(200000);
        }
    }

    private function request(string $path): array
    {
        $handle = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
        ]);
        $body = (string) curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        return ['status' => $status, 'body' => $body];
    }

    public function testMissingTokenIsForbidden(): void
    {
        $response = $this->request('/cron.php');

        $this->assertSame(403, $response['status']);
    }

    public function testWrongTokenIsForbidden(): void
    {
        $response = $this->request('/cron.php?token=wrong-token');

        $this->assertSame(403, $response['status']);
    }
}
