<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace App\Controller\Api;

use App\Http\PhpRequest;
use App\Http\SessionInterface;
use App\Service\ApiRequest;
use App\Service\AppContext;
use PgSql\Connection;

final class ChatController
{
    private const BODY_MAX_LENGTH = 4000;

    private const USERS_LIMIT = 50;

    private const THREAD_MEMBERS_MAX = 50;

    private readonly Connection $conn;

    private readonly array $body;

    private readonly PhpRequest $request;

    private readonly SessionInterface $session;

    public function __construct(AppContext $context, private readonly ApiRequest $api)
    {
        $this->conn    = $context->connection();
        $this->body    = $api->bodyAll();
        $this->request = $context->request();
        $this->session = $context->session();
    }

    public function handle(): void
    {
        os_api_dispatch($this->api->action, [
            'list'          => fn() => $this->listConversations(),
            'thread'        => fn() => $this->threadMessages(),
            'send'          => fn() => $this->sendMessage(),
            'hide'          => fn() => $this->hideMessage(),
            'users'         => fn() => $this->searchUsers(),
            'user_info'     => fn() => $this->userInfo(),
            'create_thread' => fn() => $this->createThread(),
            'add_members'   => fn() => $this->addMembers(),
            'leave'         => fn() => $this->leaveThread(),
        ], 'api_chat');
    }

    private function listConversations(): void
    {
        requireLogin();
        $userId = $this->session->userId();

        $sql = "
        SELECT peer_id, peer_username, peer_avatar_id, body, created_at
        FROM (
            SELECT DISTINCT ON (peer_id) peer_id, peer_username, peer_avatar_id, body, created_at
            FROM (
                SELECT
                    CASE WHEN m.sender_id = \$1 THEN m.recipient_id ELSE m.sender_id END AS peer_id,
                    u.username AS peer_username,
                    u.avatar_id AS peer_avatar_id,
                    m.body,
                    m.created_at
                FROM " . sys_table('chat_messages') . " m
                JOIN " . sys_table('users') . " u
                  ON u.id = CASE WHEN m.sender_id = \$1 THEN m.recipient_id ELSE m.sender_id END
                WHERE m.is_visible AND (m.sender_id = \$1 OR m.recipient_id = \$1)
            ) t
            ORDER BY peer_id, created_at DESC
        ) ranked
        ORDER BY created_at DESC
    ";

        $result = pg_query_params($this->conn, $sql, [$userId]);
        if (!$result) {
            error_log('api_chat chat_action_list failed: ' . pg_last_error($this->conn));
            jsonError('Database error.', 500);
        }

        $conversations = [];
        while ($row = pg_fetch_assoc($result)) {
            $conversations[] = [
                'peer_id'        => (int)$row['peer_id'],
                'peer_username'  => $row['peer_username'],
                'peer_avatar_id' => $row['peer_avatar_id'] !== null ? (int)$row['peer_avatar_id'] : null,
                'body'           => $row['body'],
                'created_at'     => $row['created_at'],
            ];
        }

        jsonSuccess([
            'conversations' => $conversations,
            'threads'       => $this->listGroupThreads($userId),
        ]);
    }

    private function listGroupThreads(int $userId): array
    {
        $sql = "
        SELECT t.id, t.title, t.member_ids, t.created_at AS thread_created_at,
               m.body, m.created_at, m.sender_id, su.username AS sender_username
        FROM " . sys_table('chat_threads') . " t
        LEFT JOIN LATERAL (
            SELECT body, created_at, sender_id
            FROM " . sys_table('chat_messages') . "
            WHERE thread_id = t.id AND is_visible
            ORDER BY created_at DESC, id DESC
            LIMIT 1
        ) m ON true
        LEFT JOIN " . sys_table('users') . " su ON su.id = m.sender_id
        WHERE t.is_visible AND t.member_ids @> to_jsonb(\$1::int)
        ORDER BY COALESCE(m.created_at, t.created_at) DESC, t.id DESC
        ";

        $result = pg_query_params($this->conn, $sql, [$userId]);
        if (!$result) {
            error_log('api_chat chat_action_list_threads failed: ' . pg_last_error($this->conn));
            jsonError('Database error.', 500);
        }

        $threads = [];
        while ($row = pg_fetch_assoc($result)) {
            $threads[] = [
                'id'            => (int)$row['id'],
                'title'         => $row['title'],
                'member_ids'    => $this->decodeMemberIds((string)$row['member_ids']),
                'body'          => $row['body'],
                'created_at'    => $row['created_at'],
                'sender_id'     => $row['sender_id'] !== null ? (int)$row['sender_id'] : null,
                'sender_username' => $row['sender_username'],
            ];
        }

        return $threads;
    }

    private function threadMessages(): void
    {
        requireLogin();
        $userId = $this->session->userId();

        $threadId = (int)$this->request->query('thread_id', '0');
        if ($threadId > 0) {
            $this->groupThreadMessages($userId, $threadId);
            return;
        }

        $peerId = (int)$this->request->query('peer_id', '0');
        if ($peerId <= 0) {
            jsonError('peer_id must be a positive integer.', 400);
        }

        $sql = "
        SELECT m.id, m.sender_id, m.recipient_id, m.body, m.created_at,
               su.username AS sender_username, su.avatar_id AS sender_avatar_id
        FROM " . sys_table('chat_messages') . " m
        LEFT JOIN " . sys_table('users') . " su ON su.id = m.sender_id
        WHERE m.is_visible
          AND ((m.sender_id = \$1 AND m.recipient_id = \$2) OR (m.sender_id = \$2 AND m.recipient_id = \$1))
        ORDER BY m.created_at ASC, m.id ASC
    ";

        $result = pg_query_params($this->conn, $sql, [$userId, $peerId]);
        if (!$result) {
            error_log('api_chat chat_action_thread failed: ' . pg_last_error($this->conn));
            jsonError('Database error.', 500);
        }

        $messages = [];
        while ($row = pg_fetch_assoc($result)) {
            $messages[] = [
                'id'                => (int)$row['id'],
                'sender_id'         => (int)$row['sender_id'],
                'recipient_id'      => (int)$row['recipient_id'],
                'body'              => $row['body'],
                'created_at'        => $row['created_at'],
                'sender_username'   => $row['sender_username'],
                'sender_avatar_id'  => $row['sender_avatar_id'] !== null ? (int)$row['sender_avatar_id'] : null,
            ];
        }

        require_once __DIR__ . '/../../comment_links.php';
        require_once __DIR__ . '/../../file_links.php';
        $bodies = array_map(fn($message) => (string)($message['body'] ?? ''), $messages);
        $role   = $this->session->get('role', '');
        $links  = record_links_resolve($this->conn, $bodies, $userId, $role)
            + file_links_resolve($this->conn, $bodies, $userId, $role);

        jsonSuccess(['messages' => $messages, 'links' => $links]);
    }

    private function groupThreadMessages(int $userId, int $threadId): void
    {
        $thread = $this->fetchThread($threadId);
        $memberIds = $this->decodeMemberIds((string)($thread['member_ids'] ?? '[]'));
        if (!in_array($userId, $memberIds, true)) {
            jsonError('Thread not found.', 404);
        }

        $sql = "
        SELECT m.id, m.sender_id, m.thread_id, m.body, m.created_at,
               su.username AS sender_username, su.avatar_id AS sender_avatar_id
        FROM " . sys_table('chat_messages') . " m
        LEFT JOIN " . sys_table('users') . " su ON su.id = m.sender_id
        WHERE m.is_visible AND m.thread_id = \$1
        ORDER BY m.created_at ASC, m.id ASC
        ";

        $result = pg_query_params($this->conn, $sql, [$threadId]);
        if (!$result) {
            error_log('api_chat chat_action_thread_group failed: ' . pg_last_error($this->conn));
            jsonError('Database error.', 500);
        }

        $messages = [];
        while ($row = pg_fetch_assoc($result)) {
            $messages[] = [
                'id'               => (int)$row['id'],
                'sender_id'        => (int)$row['sender_id'],
                'thread_id'        => (int)$row['thread_id'],
                'body'             => $row['body'],
                'created_at'       => $row['created_at'],
                'sender_username'  => $row['sender_username'],
                'sender_avatar_id' => $row['sender_avatar_id'] !== null ? (int)$row['sender_avatar_id'] : null,
            ];
        }

        $members = $this->loadThreadMembers($memberIds);

        require_once __DIR__ . '/../../comment_links.php';
        require_once __DIR__ . '/../../file_links.php';
        $bodies = array_map(fn($message) => (string)($message['body'] ?? ''), $messages);
        $role   = $this->session->get('role', '');
        $links  = record_links_resolve($this->conn, $bodies, $userId, $role)
            + file_links_resolve($this->conn, $bodies, $userId, $role);

        jsonSuccess([
            'messages' => $messages,
            'links'    => $links,
            'title'    => $thread['title'],
            'members'  => $members,
        ]);
    }

    private function sendMessage(): void
    {
        $body = $this->body;

        requireWrite();
        $userId      = $this->session->userId();
        $recipientId = (int)($body['recipient_id'] ?? 0);
        $threadId    = (int)($body['thread_id'] ?? 0);
        $rawBody     = trim($body['body'] ?? '');

        if ($rawBody === '') {
            jsonError('Message body cannot be empty.', 400);
        }
        if (mb_strlen($rawBody) > self::BODY_MAX_LENGTH) {
            jsonError('Message exceeds maximum length of ' . self::BODY_MAX_LENGTH . ' characters.', 400);
        }

        if ($threadId > 0) {
            $this->sendGroupMessage($userId, $threadId, $rawBody);
            return;
        }

        if ($recipientId <= 0) {
            jsonError('recipient_id must be a positive integer.', 400);
        }
        if ($recipientId === $userId) {
            jsonError('You cannot send a message to yourself.', 400);
        }

        $recipientResult = pg_query_params(
            $this->conn,
            'SELECT id, username FROM ' . sys_table('users')
            . ' WHERE id = $1 AND is_active = TRUE',
            [$recipientId]
        );
        if (!$recipientResult || pg_num_rows($recipientResult) === 0) {
            jsonError('Recipient not found.', 400);
        }
        $recipient = pg_fetch_assoc($recipientResult);

        $sender = $this->senderProfile($userId);

        $sql = "
        INSERT INTO " . sys_table('chat_messages') . "
            (sender_id, recipient_id, body)
        VALUES (\$1, \$2, \$3)
        RETURNING id, created_at
    ";
        $result = pg_query_params($this->conn, $sql, [$userId, $recipientId, $rawBody]);
        if (!$result) {
            error_log('api_chat chat_action_send failed: ' . pg_last_error($this->conn));
            jsonError('Database error.', 500);
        }

        $inserted  = pg_fetch_assoc($result);
        $messageId = (int)$inserted['id'];

        log_user_action($this->conn, $userId, 'CHAT_SEND', 'chat_messages', $messageId);

        $this->notifyRecipient((int)$recipient['id'], $messageId, $sender['username']);

        require_once __DIR__ . '/../../comment_links.php';
        require_once __DIR__ . '/../../file_links.php';
        $role  = $this->session->get('role', '');
        $links = record_links_resolve($this->conn, [$rawBody], $userId, $role)
            + file_links_resolve($this->conn, [$rawBody], $userId, $role);

        jsonSuccess(['message' => [
            'id'               => $messageId,
            'sender_id'        => $userId,
            'recipient_id'     => $recipientId,
            'body'             => $rawBody,
            'created_at'       => $inserted['created_at'],
            'sender_username'  => $sender['username'],
            'sender_avatar_id' => $sender['avatar_id'],
        ], 'links' => $links], 201);
    }

    private function sendGroupMessage(int $userId, int $threadId, string $rawBody): void
    {
        $thread    = $this->fetchThread($threadId);
        $memberIds = $this->decodeMemberIds((string)($thread['member_ids'] ?? '[]'));
        if (!in_array($userId, $memberIds, true)) {
            jsonError('Thread not found.', 404);
        }

        $sender = $this->senderProfile($userId);

        $sql = "
        INSERT INTO " . sys_table('chat_messages') . "
            (sender_id, thread_id, body)
        VALUES (\$1, \$2, \$3)
        RETURNING id, created_at
    ";
        $result = pg_query_params($this->conn, $sql, [$userId, $threadId, $rawBody]);
        if (!$result) {
            error_log('api_chat chat_action_send_group failed: ' . pg_last_error($this->conn));
            jsonError('Database error.', 500);
        }

        $inserted  = pg_fetch_assoc($result);
        $messageId = (int)$inserted['id'];

        log_user_action($this->conn, $userId, 'CHAT_SEND', 'chat_messages', $messageId);

        $recipients = array_values(array_filter($memberIds, static fn(int $id): bool => $id !== $userId));
        $this->notifyMembers(
            $recipients,
            'chat',
            $messageId,
            t('chat.new_message', ['user' => $sender['username']]),
            '?chat=thread:' . $threadId
        );

        require_once __DIR__ . '/../../comment_links.php';
        require_once __DIR__ . '/../../file_links.php';
        $role  = $this->session->get('role', '');
        $links = record_links_resolve($this->conn, [$rawBody], $userId, $role)
            + file_links_resolve($this->conn, [$rawBody], $userId, $role);

        jsonSuccess(['message' => [
            'id'               => $messageId,
            'sender_id'        => $userId,
            'thread_id'        => $threadId,
            'body'             => $rawBody,
            'created_at'       => $inserted['created_at'],
            'sender_username'  => $sender['username'],
            'sender_avatar_id' => $sender['avatar_id'],
        ], 'links' => $links], 201);
    }

    private function senderProfile(int $userId): array
    {
        $result = pg_query_params(
            $this->conn,
            'SELECT username, avatar_id FROM ' . sys_table('users') . ' WHERE id = $1',
            [$userId]
        );
        $row = $result ? pg_fetch_assoc($result) : false;

        return [
            'username'  => (string)($row['username'] ?? ''),
            'avatar_id' => isset($row['avatar_id']) && $row['avatar_id'] !== null
                ? (int)$row['avatar_id']
                : null,
        ];
    }

    private function hideMessage(): void
    {
        $body = $this->body;

        requireWrite();
        $userId = $this->session->userId();
        $id     = (int)($body['id'] ?? 0);
        if ($id <= 0) {
            jsonError('id is required.', 400);
        }

        $fetchSql = 'SELECT sender_id, recipient_id, thread_id FROM ' . sys_table('chat_messages')
            . ' WHERE id = $1 AND is_visible = TRUE';
        $fetchResult = pg_query_params($this->conn, $fetchSql, [$id]);
        if (!$fetchResult || pg_num_rows($fetchResult) === 0) {
            jsonError('Message not found.', 404);
        }

        $row = pg_fetch_assoc($fetchResult);
        if ($row['thread_id'] !== null) {
            $thread    = $this->fetchThread((int)$row['thread_id']);
            $memberIds = $this->decodeMemberIds((string)($thread['member_ids'] ?? '[]'));
            if (!in_array($userId, $memberIds, true)) {
                jsonError('Forbidden: you can only hide messages in your own conversations.', 403);
            }
        } elseif ((int)$row['sender_id'] !== $userId && (int)$row['recipient_id'] !== $userId) {
            jsonError('Forbidden: you can only hide messages in your own conversations.', 403);
        }

        $sql = 'UPDATE ' . sys_table('chat_messages') . ' SET is_visible = FALSE WHERE id = $1 AND is_visible = TRUE';
        $result = pg_query_params($this->conn, $sql, [$id]);
        if (!$result) {
            error_log('api_chat chat_action_hide failed: ' . pg_last_error($this->conn));
            jsonError('Database error.', 500);
        }

        log_user_action($this->conn, $userId, 'CHAT_HIDE', 'chat_messages', $id);
        jsonSuccess(['hidden' => true]);
    }

    private function searchUsers(): void
    {
        requireLogin();

        $query  = trim($this->request->query('q', ''));
        $length = mb_strlen($query);
        if ($length < 1 || $length > 50) {
            jsonSuccess(['users' => []]);
        }

        $escaped  = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query);
        $contains = '%' . $escaped . '%';
        $prefix   = $escaped . '%';
        $userId   = $this->session->userId();

        $sql = 'SELECT id, username, avatar_id, role FROM ' . sys_table('users')
            . ' WHERE is_active = TRUE AND id <> $1 AND role IN (\'editor\', \'viewer\') AND username ILIKE $2'
            . ' ORDER BY (username ILIKE $3) DESC, username ASC'
            . ' LIMIT ' . self::USERS_LIMIT;

        $result = pg_query_params($this->conn, $sql, [$userId, $contains, $prefix]);
        if (!$result) {
            error_log('api_chat chat_action_users failed: ' . pg_last_error($this->conn));
            jsonError('Database error.', 500);
        }

        $users = [];
        while ($row = pg_fetch_assoc($result)) {
            $users[] = [
                'id'        => (int)$row['id'],
                'username'  => $row['username'],
                'avatar_id' => $row['avatar_id'] !== null ? (int)$row['avatar_id'] : null,
                'role'      => $row['role'],
            ];
        }

        jsonSuccess(['users' => $users]);
    }

    private function userInfo(): void
    {
        require_once __DIR__ . '/../../user_info.php';

        user_info_respond($this->conn, $this->request);
    }

    private function createThread(): void
    {
        $body = $this->body;

        requireWrite();
        $userId = $this->session->userId();

        $title     = trim((string)($body['title'] ?? ''));
        $memberIds = $this->normalizeMemberIds($body['member_ids'] ?? []);

        if (mb_strlen($title) > 255) {
            jsonError('Thread title exceeds maximum length of 255 characters.', 400);
        }
        if ($memberIds === []) {
            jsonError('Select at least one member.', 400);
        }
        if (in_array($userId, $memberIds, true)) {
            jsonError('You are already the creator of this thread.', 400);
        }

        $this->assertActiveUsers($memberIds);

        $allMembers = array_merge([$userId], $memberIds);
        if (count($allMembers) > self::THREAD_MEMBERS_MAX) {
            jsonError('A thread can have at most ' . self::THREAD_MEMBERS_MAX . ' members.', 400);
        }

        $sql = "
        INSERT INTO " . sys_table('chat_threads') . "
            (title, member_ids, created_by)
        VALUES (\$1, \$2, \$3)
        RETURNING id, created_at
    ";
        $result = pg_query_params($this->conn, $sql, [
            $title,
            json_encode($allMembers, JSON_THROW_ON_ERROR),
            $userId,
        ]);
        if (!$result) {
            error_log('api_chat chat_action_create_thread failed: ' . pg_last_error($this->conn));
            jsonError('Database error.', 500);
        }

        $inserted = pg_fetch_assoc($result);
        $threadId = (int)$inserted['id'];

        log_user_action($this->conn, $userId, 'CHAT_THREAD_CREATE', 'chat_threads', $threadId);

        jsonSuccess(['thread' => [
            'id'         => $threadId,
            'title'      => $title,
            'member_ids' => $allMembers,
            'created_at' => $inserted['created_at'],
        ]], 201);
    }

    private function addMembers(): void
    {
        $body = $this->body;

        requireWrite();
        $userId = $this->session->userId();

        $threadId = (int)($body['thread_id'] ?? 0);
        if ($threadId <= 0) {
            jsonError('thread_id must be a positive integer.', 400);
        }
        $newIds = $this->normalizeMemberIds($body['member_ids'] ?? []);
        if ($newIds === []) {
            jsonError('Select at least one member.', 400);
        }

        $this->assertActiveUsers($newIds);

        @pg_query($this->conn, 'BEGIN');

        $memberIds = $this->lockThreadMembers($threadId);
        if ($memberIds === null || !in_array($userId, $memberIds, true)) {
            @pg_query($this->conn, 'ROLLBACK');
            jsonError('Thread not found.', 404);
        }

        $added  = array_values(array_diff($newIds, $memberIds));
        $merged = array_merge($memberIds, $added);
        if (count($merged) > self::THREAD_MEMBERS_MAX) {
            @pg_query($this->conn, 'ROLLBACK');
            jsonError('A thread can have at most ' . self::THREAD_MEMBERS_MAX . ' members.', 400);
        }

        $result = @pg_query_params(
            $this->conn,
            'UPDATE ' . sys_table('chat_threads') . ' SET member_ids = $1 WHERE id = $2',
            [json_encode($merged, JSON_THROW_ON_ERROR), $threadId]
        );
        if (!$result) {
            error_log('api_chat chat_action_add_members failed: ' . pg_last_error($this->conn));
            @pg_query($this->conn, 'ROLLBACK');
            jsonError('Database error.', 500);
        }

        @pg_query($this->conn, 'COMMIT');

        log_user_action($this->conn, $userId, 'CHAT_THREAD_ADD_MEMBERS', 'chat_threads', $threadId);

        $this->notifyMembers($added, 'chat_thread', $threadId, t('chat.added_to_group'), '?chat=thread:' . $threadId);

        jsonSuccess(['member_ids' => $merged]);
    }

    private function leaveThread(): void
    {
        $body = $this->body;

        requireWrite();
        $userId = $this->session->userId();

        $threadId = (int)($body['thread_id'] ?? 0);
        if ($threadId <= 0) {
            jsonError('thread_id must be a positive integer.', 400);
        }

        @pg_query($this->conn, 'BEGIN');

        $memberIds = $this->lockThreadMembers($threadId);
        if ($memberIds === null || !in_array($userId, $memberIds, true)) {
            @pg_query($this->conn, 'ROLLBACK');
            jsonError('Thread not found.', 404);
        }

        $remaining = array_values(array_filter($memberIds, static fn(int $id): bool => $id !== $userId));

        if ($remaining === []) {
            $result = @pg_query_params(
                $this->conn,
                'UPDATE ' . sys_table('chat_threads') . ' SET member_ids = $1, is_visible = FALSE WHERE id = $2',
                [json_encode($remaining, JSON_THROW_ON_ERROR), $threadId]
            );
        } else {
            $result = @pg_query_params(
                $this->conn,
                'UPDATE ' . sys_table('chat_threads') . ' SET member_ids = $1 WHERE id = $2',
                [json_encode($remaining, JSON_THROW_ON_ERROR), $threadId]
            );
        }
        if (!$result) {
            error_log('api_chat chat_action_leave failed: ' . pg_last_error($this->conn));
            @pg_query($this->conn, 'ROLLBACK');
            jsonError('Database error.', 500);
        }

        @pg_query($this->conn, 'COMMIT');

        log_user_action($this->conn, $userId, 'CHAT_THREAD_LEAVE', 'chat_threads', $threadId);

        jsonSuccess(['left' => true]);
    }

    private function fetchThread(int $threadId): array
    {
        $result = pg_query_params(
            $this->conn,
            'SELECT id, title, member_ids, is_visible FROM ' . sys_table('chat_threads') . ' WHERE id = $1',
            [$threadId]
        );
        if (!$result || pg_num_rows($result) === 0) {
            jsonError('Thread not found.', 404);
        }
        $row = pg_fetch_assoc($result);
        if (($row['is_visible'] ?? 't') !== 't') {
            jsonError('Thread not found.', 404);
        }

        return $row;
    }

    private function lockThreadMembers(int $threadId): ?array
    {
        $result = @pg_query_params(
            $this->conn,
            'SELECT member_ids FROM ' . sys_table('chat_threads')
            . ' WHERE id = $1 AND is_visible = TRUE FOR UPDATE',
            [$threadId]
        );
        if (!$result || pg_num_rows($result) === 0) {
            return null;
        }
        $row = pg_fetch_assoc($result);

        return $this->decodeMemberIds((string)($row['member_ids'] ?? '[]'));
    }

    private function loadThreadMembers(array $memberIds): array
    {
        if ($memberIds === []) {
            return [];
        }

        $result = pg_query_params(
            $this->conn,
            'SELECT id, username, avatar_id FROM ' . sys_table('users')
            . ' WHERE id = ANY($1::int[]) ORDER BY username ASC',
            ['{' . implode(',', $memberIds) . '}']
        );
        if (!$result) {
            error_log('api_chat loadThreadMembers failed: ' . pg_last_error($this->conn));
            jsonError('Database error.', 500);
        }

        $members = [];
        while ($row = pg_fetch_assoc($result)) {
            $members[] = [
                'id'        => (int)$row['id'],
                'username'  => $row['username'],
                'avatar_id' => $row['avatar_id'] !== null ? (int)$row['avatar_id'] : null,
            ];
        }

        return $members;
    }

    private function decodeMemberIds(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }

        $ids = [];
        foreach ($decoded as $value) {
            $id = (int)$value;
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private function normalizeMemberIds(mixed $input): array
    {
        if (!is_array($input)) {
            jsonError('member_ids must be an array of user ids.', 400);
        }

        $ids = [];
        foreach ($input as $value) {
            if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
                jsonError('member_ids must be an array of user ids.', 400);
            }
            $id = (int)$value;
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private function assertActiveUsers(array $memberIds): void
    {
        if ($memberIds === []) {
            return;
        }

        $placeholders = implode(',', array_map(
            static fn(int $index): string => '$' . ($index + 1),
            array_keys($memberIds)
        ));
        $result = pg_query_params(
            $this->conn,
            'SELECT id FROM ' . sys_table('users') . ' WHERE is_active = TRUE AND id IN (' . $placeholders . ')',
            $memberIds
        );
        if (!$result) {
            error_log('api_chat assertActiveUsers failed: ' . pg_last_error($this->conn));
            jsonError('Database error.', 500);
        }

        $found = [];
        while ($row = pg_fetch_assoc($result)) {
            $found[] = (int)$row['id'];
        }
        if (count($found) !== count($memberIds)) {
            jsonError('One or more members were not found.', 400);
        }
    }

    private function notifyRecipient(int $recipientId, int $messageId, string $senderUsername): void
    {
        $this->notifyMembers(
            [$recipientId],
            'chat',
            $messageId,
            t('chat.new_message', ['user' => $senderUsername]),
            '?chat=1'
        );
    }

    private function notifyMembers(
        array $memberIds,
        string $sourceTable,
        int $sourceId,
        string $title,
        string $link
    ): void {
        if ($memberIds === []) {
            return;
        }

        $sql = 'INSERT INTO ' . sys_table('users_notifications')
            . ' (user_id, title, link, source_table, source_id, notify_date)'
            . ' VALUES ($1, $2, $3, $4, $5, CURRENT_DATE)'
            . ' ON CONFLICT (user_id, source_table, source_id, notify_date) DO NOTHING';

        foreach ($memberIds as $memberId) {
            $result = pg_query_params($this->conn, $sql, [
                $memberId,
                $title,
                $link,
                $sourceTable,
                $sourceId,
            ]);
            if (!$result) {
                error_log('[api_chat][notify] failed: ' . pg_last_error($this->conn));
            }
        }
    }
}
