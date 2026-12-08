<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

final class OwnersHttpTest extends TestCase
{
    private const USER_AGENT = 'OwnersHttpTest/1.0';

    private static ?int $port = null;

    private static $serverProcess = null;

    private static array $serverPipes = [];

    private string $cookieJar = '';

    private ?\PgSql\Connection $conn = null;

    private int $temporaryContactId = 0;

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
        require_once __DIR__ . '/../../includes/db.php';
        $this->conn = db_connect();
        $this->cookieJar = tempnam(sys_get_temp_dir(), 'os_owners_');
    }

    protected function tearDown(): void
    {
        if ($this->conn !== null) {
            if ($this->temporaryContactId > 0) {
                pg_query_params(
                    $this->conn,
                    'DELETE FROM ' . sys_table('record_owners') . ' WHERE table_name = $1 AND record_id = $2',
                    ['contacts', $this->temporaryContactId]
                );
                pg_query_params($this->conn, 'DELETE FROM spw_crm.contacts WHERE id = $1', [$this->temporaryContactId]);
            }
            pg_close($this->conn);
            $this->conn = null;
        }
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

    private function login(): string
    {
        $page = $this->request('GET', '/login.php');
        preg_match('/name="csrf_token"\s+value="([^"]+)"/', $page['body'], $match);
        $this->assertNotEmpty($match[1] ?? null);

        $this->request(
            'POST',
            '/login.php',
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['csrf_token' => $match[1], 'username' => 'demo.anna', 'password' => 'test'])
        );

        $dashboard = $this->request('GET', '/dashboard.php');
        preg_match('/name="csrf-token"\s+content="([a-f0-9]{64})"/', $dashboard['body'], $tokenMatch);
        $this->assertNotEmpty($tokenMatch[1] ?? null);

        return $tokenMatch[1];
    }

    private function userId(string $username): int
    {
        $result = pg_query_params(
            $this->conn,
            'SELECT id FROM ' . sys_table('users') . ' WHERE username = $1',
            [$username]
        );
        return (int) pg_fetch_result($result, 0, 'id');
    }

    private function ownerId(string $table, int $recordId): ?int
    {
        $result = pg_query_params(
            $this->conn,
            'SELECT owner_id FROM ' . sys_table('record_owners')
            . ' WHERE table_name = $1 AND record_id = $2 AND is_current = true',
            [$table, $recordId]
        );
        if (!$result || pg_num_rows($result) === 0) {
            return null;
        }
        $ownerId = pg_fetch_result($result, 0, 'owner_id');
        return $ownerId !== null && $ownerId !== false ? (int) $ownerId : null;
    }

    private function postAction(string $csrfToken, array $payload): array
    {
        return $this->request(
            'POST',
            '/api/owners.php',
            ['Content-Type: application/json'],
            json_encode(array_merge(['csrf_token' => $csrfToken], $payload))
        );
    }

    public function testSetAndMassSetOwnerRoundTrip(): void
    {
        $csrfToken = $this->login();
        $marekId = $this->userId('demo.marek');
        $annaId = $this->userId('demo.anna');

        $insertResult = pg_query_params(
            $this->conn,
            'INSERT INTO spw_crm.contacts (first_name, last_name, email) VALUES ($1, $2, $3) RETURNING id',
            ['OwnersProbe', 'Test', 'owners-probe@example.com']
        );
        $this->temporaryContactId = (int) pg_fetch_result($insertResult, 0, 'id');

        $set = $this->postAction($csrfToken, [
            'action' => 'set',
            'table' => 'contacts',
            'record_id' => $this->temporaryContactId,
            'owner_id' => $marekId,
        ]);
        $this->assertSame(200, $set['status']);
        $this->assertStringContainsString('"changed":true', $set['body']);
        $this->assertSame($marekId, $this->ownerId('contacts', $this->temporaryContactId));

        $mass = $this->postAction($csrfToken, [
            'action' => 'mass_set',
            'table' => 'contacts',
            'owner_id' => $annaId,
            'row_ids' => [$this->temporaryContactId],
        ]);
        $this->assertSame(200, $mass['status']);
        $this->assertStringContainsString('"updated":1', $mass['body']);
        $this->assertSame($annaId, $this->ownerId('contacts', $this->temporaryContactId));
    }

    public function testSetOwnerRejectsInvalidOwner(): void
    {
        $csrfToken = $this->login();

        $response = $this->postAction($csrfToken, [
            'action' => 'set',
            'table' => 'contacts',
            'record_id' => 1,
            'owner_id' => 999999,
        ]);

        $this->assertSame(400, $response['status']);
        $this->assertStringContainsString('Invalid owner', $response['body']);
    }
}
