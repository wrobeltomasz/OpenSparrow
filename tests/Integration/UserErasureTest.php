<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

final class UserErasureTest extends TestCase
{
    private ?\PgSql\Connection $connection = null;

    private array $fixtureIds = [];

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/admin/helpers.php';
        require_once __DIR__ . '/../../includes/admin/users.php';
    }

    protected function setUp(): void
    {
        if (getenv('OS_TEST_DATABASE') !== '1') {
            $this->markTestSkipped('OS_TEST_DATABASE is not enabled.');
        }
        require_once __DIR__ . '/../../includes/db.php';
        try {
            $this->connection = db_connect();
        } catch (\Throwable) {
            $this->markTestSkipped('No database connection could be opened.');
        }
    }

    protected function tearDown(): void
    {
        if ($this->connection === null) {
            return;
        }
        config_cache('schema', null, true);
        config_cache('user_table_access', null, true);
        @pg_query($this->connection, 'ROLLBACK');
        foreach ([
            'record_snapshots',
            'users_log',
            'record_owners',
            'comments',
            'rag_files',
            'rag_queries',
            'automation_emails',
            'release_migrations',
            'config_log',
            'notes',
            'chat_messages',
            'chat_threads',
            'users_notifications',
            'users',
        ] as $table) {
            if (!isset($this->fixtureIds[$table])) {
                continue;
            }
            @pg_query_params(
                $this->connection,
                'DELETE FROM ' . sys_table($table) . ' WHERE id = $1',
                [$this->fixtureIds[$table]]
            );
        }
        if (isset($this->fixtureIds['users'])) {
            @pg_query_params(
                $this->connection,
                'DELETE FROM ' . sys_table('users_log')
                . " WHERE action = 'USER_ERASED' AND target_table = 'users' AND record_id = $1",
                [$this->fixtureIds['users']]
            );
        }
        $this->connection = null;
    }

    private function insert(string $table, string $columns, string $values, array $parameters): int
    {
        $result = pg_query_params(
            $this->connection,
            'INSERT INTO ' . sys_table($table) . " ({$columns}) VALUES ({$values}) RETURNING id",
            $parameters
        );
        $this->assertNotFalse($result, 'Fixture insert failed: ' . $table);
        $id = (int) pg_fetch_result($result, 0, 0);
        $this->fixtureIds[$table] = $id;
        return $id;
    }

    private function scalar(string $sql, array $parameters): mixed
    {
        $result = pg_query_params($this->connection, $sql, $parameters);
        $this->assertNotFalse($result);
        return pg_fetch_result($result, 0, 0);
    }

    public function testExportAnonymizeAndEraseCoverRelatedPersonalData(): void
    {
        $suffix = bin2hex(random_bytes(6));
        $username = 'dsar_test_' . $suffix;
        $userId = $this->insert(
            'users',
            'username, password_hash, salt, password_algo, password_params, is_active, role, '
            . 'first_name, last_name, email, phone, custom_fields',
            "\$1, \$2, \$3, 'argon2id', '{}'::jsonb, true, 'viewer', 'Test', 'Dsar', \$4, '123456', \$5::jsonb",
            [
                $username,
                password_hash('dsar-test-password', PASSWORD_ARGON2ID),
                bin2hex(random_bytes(16)),
                'dsar-' . $suffix . '@example.invalid',
                '{"department":"QA"}',
            ]
        );
        $this->insert('notes', 'user_id, body', '$1, $2', [$userId, 'private-' . $suffix]);
        $this->insert(
            'chat_messages',
            'sender_id, recipient_id, body',
            '$1, 1, $2',
            [$userId, 'chat-' . $suffix]
        );
        $this->insert(
            'chat_threads',
            'title, member_ids, created_by',
            '$1, $2::jsonb, $3',
            ['group-' . $suffix, json_encode([$userId, 1]), $userId]
        );
        $this->insert(
            'users_notifications',
            'user_id, title, source_table, source_id, notify_date',
            "\$1, \$2, 'dsar_test', \$1, CURRENT_DATE",
            [$userId, 'notification-' . $suffix]
        );
        $this->insert(
            'comments',
            'related_table, related_id, user_id, body',
            "'contacts', 1, \$1, \$2",
            [$userId, 'comment-' . $suffix]
        );
        $this->insert(
            'rag_files',
            'filename, content, file_size, uploaded_by',
            '$1, $2, 9, $3',
            ['dsar-' . $suffix . '.txt', 'content-' . $suffix, $userId]
        );
        $this->insert(
            'rag_queries',
            'query, user_id',
            '$1, $2',
            ['query-' . $suffix, $userId]
        );
        $this->insert(
            'automation_emails',
            'recipient, subject, body, created_by',
            "'dsar@example.invalid', \$1, \$2, \$3",
            ['subject-' . $suffix, 'body-' . $suffix, $userId]
        );
        $this->insert(
            'release_migrations',
            'version, applied_by, actions',
            '$1, $2, \'[]\'::jsonb',
            ['dsar-' . $suffix, $userId]
        );
        $this->insert(
            'config_log',
            'config_key, old_value, new_value, changed_by',
            "'dsar_test', '{}'::jsonb, '{}'::jsonb, \$1",
            [$userId]
        );
        $logId = $this->insert(
            'users_log',
            'user_id, action, target_table, record_id',
            "\$1, 'DSAR_TEST', 'contacts', 1",
            [$userId]
        );
        $this->insert(
            'record_snapshots',
            'log_id, table_name, record_id, snapshot',
            "\$1, 'contacts', 1, '{\"probe\":true}'::jsonb",
            [$logId]
        );
        $this->insert(
            'record_owners',
            'table_name, record_id, owner_id, changed_by, is_current',
            "'contacts', 1, \$1, 1, true",
            [$userId]
        );

        $schemaRow = pg_fetch_assoc(pg_query_params(
            $this->connection,
            'SELECT value FROM ' . sys_table('config') . ' WHERE config_key = $1',
            ['schema']
        ));
        config_cache('schema', [
            'value'   => $schemaRow === false ? ['tables' => []] : (json_decode((string) $schemaRow['value'], true) ?? ['tables' => []]),
            'version' => 1,
        ], true);
        config_cache('user_table_access', ['value' => ['users' => []], 'version' => 1], true);

        $payload = user_export_payload($this->connection, $userId);
        $sections = $payload['sections'];
        $this->assertSame([], $payload['unavailable']);
        $this->assertSame($username, $sections['account']['username']);
        $this->assertCount(1, $sections['notes']);
        $this->assertCount(1, $sections['chat_messages']);
        $this->assertCount(1, $sections['notifications']);
        $this->assertCount(1, $sections['rag_files']);
        $this->assertCount(1, $sections['rag_queries']);
        $this->assertCount(1, $sections['automation_emails']);
        $this->assertCount(1, $sections['release_migrations']);
        $this->assertCount(1, $sections['configuration_history']);
        $this->assertCount(1, $sections['record_snapshots']);
        $this->assertSame(1, $sections['owned_records'][0]['record']['id']);

        user_anonymize_account($this->connection, $userId);
        $anonymized = user_export_account($this->connection, $userId);
        $this->assertSame('deleted_' . $userId, $anonymized['username']);
        $this->assertNull($anonymized['email']);
        $this->assertSame([], $anonymized['custom_fields']);
        $this->assertSame('f', $anonymized['is_active']);

        user_erase_account($this->connection, 1, $userId);

        $this->assertSame(
            0,
            (int) $this->scalar('SELECT COUNT(*) FROM ' . sys_table('users') . ' WHERE id = $1', [$userId])
        );
        foreach (['notes', 'chat_messages', 'users_notifications'] as $table) {
            $column = $table === 'chat_messages' ? 'sender_id' : 'user_id';
            $this->assertSame(
                0,
                (int) $this->scalar(
                    'SELECT COUNT(*) FROM ' . sys_table($table) . ' WHERE ' . pg_ident($column) . ' = $1',
                    [$userId]
                )
            );
        }
        $threadMembers = $this->scalar(
            'SELECT member_ids FROM ' . sys_table('chat_threads') . ' WHERE id = $1',
            [$this->fixtureIds['chat_threads']]
        );
        $decodedMembers = json_decode((string) $threadMembers, true);
        $this->assertIsArray($decodedMembers);
        $this->assertNotContains($userId, array_map('intval', $decodedMembers));
        $this->assertNull($this->scalar(
            'SELECT created_by FROM ' . sys_table('chat_threads') . ' WHERE id = $1',
            [$this->fixtureIds['chat_threads']]
        ));
        $this->assertSame(
            0,
            (int) $this->scalar(
                'SELECT COUNT(*) FROM ' . sys_table('comments') . ' WHERE id = $1',
                [$this->fixtureIds['comments']]
            )
        );
        $this->assertNull($this->scalar(
            'SELECT uploaded_by FROM ' . sys_table('rag_files') . ' WHERE id = $1',
            [$this->fixtureIds['rag_files']]
        ));
        $this->assertSame(
            0,
            (int) $this->scalar(
                'SELECT created_by FROM ' . sys_table('automation_emails') . ' WHERE id = $1',
                [$this->fixtureIds['automation_emails']]
            )
        );
        $this->assertSame(
            1,
            (int) $this->scalar(
                'SELECT COUNT(*) FROM ' . sys_table('users_log')
                . " WHERE action = 'USER_ERASED' AND target_table = 'users' AND record_id = $1",
                [$userId]
            )
        );
    }
}
