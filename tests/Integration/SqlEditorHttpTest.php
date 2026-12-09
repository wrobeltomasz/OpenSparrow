<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

final class SqlEditorHttpTest extends TestCase
{
    private const USER_AGENT = 'SqlEditorHttpTest/1.0';

    private static ?int $port = null;

    private static $serverProcess = null;

    private static array $serverPipes = [];

    private static ?string $serverLog = null;

    private ?\PgSql\Connection $conn = null;

    private string $cookieJar = '';

    private string $table = '';

    public static function setUpBeforeClass(): void
    {
        if (getenv('OS_TEST_DATABASE') !== '1' || !function_exists('curl_init')) {
            return;
        }
        self::$port = self::freePort();
        self::$serverLog = tempnam(sys_get_temp_dir(), 'os_sql_editor_server_');
        self::$serverProcess = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, '-t', 'public'],
            [1 => ['file', self::$serverLog, 'w'], 2 => ['file', self::$serverLog, 'w']],
            self::$serverPipes,
            dirname(__DIR__, 2),
            array_merge(getenv(), ['SQL_EDITOR_ENABLED' => 'true'])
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
        if (self::$serverLog !== null && is_file(self::$serverLog)) {
            unlink(self::$serverLog);
        }
        self::$serverLog = null;
    }

    protected function setUp(): void
    {
        if (getenv('OS_TEST_DATABASE') !== '1' || !function_exists('curl_init')) {
            $this->markTestSkipped('OS_TEST_DATABASE is not enabled.');
        }
        require_once __DIR__ . '/../../includes/db.php';
        require_once __DIR__ . '/../../includes/api_helpers.php';

        $this->conn = db_connect();
        $this->table = 'sql_editor_http_' . bin2hex(random_bytes(6));
        pg_query($this->conn, 'CREATE TABLE ' . pg_ident($this->table) . ' (id int PRIMARY KEY)');
        $this->cookieJar = tempnam(sys_get_temp_dir(), 'os_sql_editor_');
    }

    protected function tearDown(): void
    {
        if ($this->conn !== null) {
            @pg_query($this->conn, 'DROP TABLE IF EXISTS ' . pg_ident($this->table) . ' CASCADE');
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

    private function request(string $method, string $path, array $headers = [], ?string $body = null): array
    {
        $handle = curl_init($this->baseUrl() . $path);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEJAR => $this->cookieJar,
            CURLOPT_COOKIEFILE => $this->cookieJar,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => array_merge(['User-Agent: ' . self::USER_AGENT], $headers),
            CURLOPT_TIMEOUT => 15,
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

        $loginResponse = $this->request(
            'POST',
            '/login.php',
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['csrf_token' => $match[1], 'username' => 'admin', 'password' => 'test'])
        );

        $admin = $this->request('GET', '/admin/index.php');
        preg_match('/name="csrf-token"\s+content="([a-f0-9]{64})"/', $admin['body'], $tokenMatch);
        $this->assertNotEmpty(
            $tokenMatch[1] ?? null,
            'Login: ' . $loginResponse['status'] . ' ' . $loginResponse['body']
            . ' Admin: ' . $admin['status'] . ' ' . $admin['body']
        );

        return $tokenMatch[1];
    }

    private function runSql(string $csrfToken, string $sql, mixed $confirmWrite = null): array
    {
        $body = ['sql' => $sql];
        if ($confirmWrite !== null) {
            $body['confirm_write'] = $confirmWrite;
        }

        return $this->request(
            'POST',
            '/admin/api.php?action=sql_run',
            ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrfToken],
            json_encode($body)
        );
    }

    private function countRows(): int
    {
        $result = pg_query($this->conn, 'SELECT COUNT(*) AS total FROM ' . pg_ident($this->table));
        return (int) pg_fetch_result($result, 0, 'total');
    }

    public function testWriteRequiresBooleanConfirmation(): void
    {
        pg_query($this->conn, 'INSERT INTO ' . pg_ident($this->table) . ' (id) VALUES (1)');
        $csrfToken = $this->loginAdmin();
        $sql = 'INSERT INTO ' . $this->table . ' (id) VALUES (2)';

        foreach ([null, false, 'true', 1] as $confirmation) {
            $response = $this->runSql($csrfToken, $sql, $confirmation);

            $this->assertSame(403, $response['status']);
            $this->assertStringContainsString('confirm_write', $response['body']);
            $this->assertSame(1, $this->countRows());
        }
    }

    public function testConfirmedWriteCommits(): void
    {
        $csrfToken = $this->loginAdmin();

        $response = $this->runSql($csrfToken, 'INSERT INTO ' . $this->table . ' (id) VALUES (1)', true);

        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('"status":"success"', $response['body']);
        $this->assertSame(1, $this->countRows());
    }

    public function testWithWriteRequiresConfirmation(): void
    {
        pg_query($this->conn, 'INSERT INTO ' . pg_ident($this->table) . ' (id) VALUES (1)');
        $csrfToken = $this->loginAdmin();
        $sql = 'WITH changed AS (DELETE FROM ' . $this->table
            . ' WHERE id = 1 RETURNING id) SELECT id FROM changed';

        $rejected = $this->runSql($csrfToken, $sql);
        $this->assertSame(403, $rejected['status']);
        $this->assertSame(1, $this->countRows());

        $confirmed = $this->runSql($csrfToken, $sql, true);
        $this->assertSame(200, $confirmed['status']);
        $this->assertSame(0, $this->countRows());
    }

    public function testParenthesizedExplainAnalyzeIsRejectedWithoutWriting(): void
    {
        pg_query($this->conn, 'INSERT INTO ' . pg_ident($this->table) . ' (id) VALUES (1)');
        $csrfToken = $this->loginAdmin();

        $response = $this->runSql(
            $csrfToken,
            'EXPLAIN (ANALYZE) DELETE FROM ' . $this->table . ' WHERE id = 1'
        );

        $this->assertStringContainsString('EXPLAIN ANALYZE is not allowed', $response['body']);
        $this->assertSame(1, $this->countRows());
    }

    public function testSelectNeedsNoConfirmation(): void
    {
        $csrfToken = $this->loginAdmin();

        $response = $this->runSql($csrfToken, 'SELECT 1 AS value');

        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('"status":"success"', $response['body']);
        $this->assertStringContainsString('"value":"1"', $response['body']);
    }
}
