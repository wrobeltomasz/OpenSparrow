<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

use App\Exception\ControlFlowException;
use App\Exception\ResponseException;

require_once __DIR__ . '/../user_custom_fields.php';
require_once __DIR__ . '/user_validation.php';
require_once __DIR__ . '/../api_helpers.php';

const USER_ROLES = ['admin', 'editor', 'viewer'];

$adminActorId = admin_user_id() ?? 0;

function admin_user_policy(): array
{
    $policy = config_get('user_policy') ?? [];
    return [
        'min_password_length' => max(
            PASSWORD_MIN_LENGTH,
            (int) ($policy['min_password_length'] ?? PASSWORD_MIN_LENGTH)
        ),
        'default_role' => in_array($policy['default_role'] ?? '', USER_ROLES, true)
            ? $policy['default_role']
            : 'editor',
    ];
}

function admin_user_schema_guard(string $error): void
{
    if (str_contains($error, 'is_active') || str_contains($error, 'does not exist')) {
        error_log('[admin_api][users:schema_guard] ' . $error);
        throw new AdminApiMessage(
            'Database schema is outdated or missing. Please initialize tables '
            . '(Migrations → Initialize System Tables).'
        );
    }
}

function admin_user_contact_columns(\PgSql\Connection $conn): bool
{
    static $present = null;
    if ($present === null) {
        $present = (bool) @pg_query(
            $conn,
            'SELECT first_name, last_name, email, phone FROM ' . sys_table('users') . ' LIMIT 0'
        );
    }
    return $present;
}

function admin_user_table_access(): array
{
    $config = config_get('user_table_access') ?? [];
    return is_array($config['users'] ?? null) ? $config['users'] : [];
}

function admin_user_access_entry(int $userId): array
{
    $entry = admin_user_table_access()[(string) $userId] ?? null;
    if (is_array($entry) && array_is_list($entry)) {
        $entry = ['tables' => $entry];
    }
    $output = [];
    foreach (array_keys(USER_ACCESS_SCOPES) as $scope) {
        $list        = is_array($entry[$scope] ?? null) ? $entry[$scope] : [];
        $output[$scope] = array_values(array_filter($list, 'is_string'));
    }
    $output['perms'] = is_array($entry['perms'] ?? null) ? $entry['perms'] : [];
    return $output;
}

function admin_assignable_items(): array
{
    $output = [];
    foreach (array_keys(USER_ACCESS_SCOPES) as $scope) {
        $output[$scope] = access_scope_items($scope);
    }
    return $output;
}

function admin_hidden_children_map(array $tables): array
{
    require_once __DIR__ . '/../api_helpers.php';

    $map = [];
    foreach ($tables as $table) {
        $extra = array_values(array_diff(with_hidden_subtables([$table]), [$table]));
        if ($extra !== []) {
            $map[$table] = $extra;
        }
    }
    return $map;
}

function admin_clean_permissions(mixed $submitted, array $assignableTables, array $stored): array
{
    if (!is_array($submitted)) {
        return $stored;
    }

    $output = [];
    foreach ($submitted as $table => $operations) {
        if (!is_string($table) || !isset($assignableTables[$table]) || !is_array($operations)) {
            continue;
        }

        $seen = [];
        foreach ($operations as $operation) {
            if (is_string($operation) && in_array($operation, USER_ACCESS_OPERATIONS, true)) {
                $seen[$operation] = true;
            }
        }

        $clean = array_values(array_keys($seen));
        if ($clean !== USER_ACCESS_OPERATIONS) {
            $output[$table] = $clean;
        }
    }

    return $output;
}

function user_system_table_exists(\PgSql\Connection $conn, string $systemTable): bool
{
    $result = @pg_query_params($conn, 'SELECT to_regclass($1)', [sys_table($systemTable)]);
    return $result !== false && pg_fetch_result($result, 0, 0) !== null;
}

function user_export_account(\PgSql\Connection $conn, int $userId): ?array
{
    $hasContact = admin_user_contact_columns($conn);
    $hasCustom = user_custom_column_present($conn);
    $columns = 'id, username, role, is_active, avatar_id';
    if ($hasContact) {
        $columns .= ', first_name, last_name, email, phone';
    }
    if ($hasCustom) {
        $columns .= ', custom_fields';
    }
    $result = @pg_query_params(
        $conn,
        'SELECT ' . $columns . ' FROM ' . sys_table('users') . ' WHERE id = $1',
        [$userId]
    );
    if (!$result) {
        return null;
    }
    $row = pg_fetch_assoc($result);
    if ($row === false) {
        return null;
    }
    if ($hasCustom) {
        $row['custom_fields'] = user_custom_fields_decode($row['custom_fields'] ?? null);
    }
    return $row;
}

function user_export_query_rows(
    \PgSql\Connection $conn,
    string $systemTable,
    string $sql,
    array $parameters
): ?array {
    if (!user_system_table_exists($conn, $systemTable)) {
        return null;
    }
    $result = @pg_query_params($conn, $sql, $parameters);
    if (!$result) {
        return null;
    }
    $rows = [];
    while ($row = pg_fetch_assoc($result)) {
        $rows[] = $row;
    }
    return $rows;
}

function user_export_table_rows(
    \PgSql\Connection $conn,
    string $systemTable,
    string $whereColumn,
    int $userId
): ?array {
    $table = sys_table($systemTable);
    return user_export_query_rows(
        $conn,
        $systemTable,
        "SELECT * FROM {$table} WHERE " . pg_ident($whereColumn) . ' = $1 ORDER BY id DESC',
        [$userId]
    );
}

function user_export_chat_rows(\PgSql\Connection $conn, int $userId): ?array
{
    $table = sys_table('chat_messages');
    if (user_system_table_exists($conn, 'chat_threads')) {
        $threadsTable = sys_table('chat_threads');
        $sql = "SELECT * FROM {$table} m WHERE m.sender_id = \$1 OR m.recipient_id = \$1"
            . " OR (m.thread_id IS NOT NULL AND EXISTS (SELECT 1 FROM {$threadsTable} t"
            . " WHERE t.id = m.thread_id AND t.member_ids @> to_jsonb(\$1::int)))"
            . " ORDER BY m.id DESC";
    } else {
        $sql = "SELECT * FROM {$table} WHERE sender_id = \$1 OR recipient_id = \$1 ORDER BY id DESC";
    }

    return user_export_query_rows($conn, 'chat_messages', $sql, [$userId]);
}

function user_export_owned_records(\PgSql\Connection $conn, int $userId): ?array
{
    $table = sys_table('record_owners');
    $rows = user_export_query_rows(
        $conn,
        'record_owners',
        "SELECT table_name, record_id, changed_at FROM {$table} "
        . "WHERE owner_id = \$1 AND is_current = true ORDER BY changed_at DESC",
        [$userId]
    );
    if ($rows === null) {
        return null;
    }
    $schema = config_get('schema') ?? [];
    $schemaTables = is_array($schema['tables'] ?? null) ? $schema['tables'] : [];
    $records = [];
    foreach ($rows as $row) {
        $tableName = (string) $row['table_name'];
        $recordId = (int) $row['record_id'];
        $record = null;
        if (isset($schemaTables[$tableName]) && is_array($schemaTables[$tableName])) {
            $schemaName = (string) ($schemaTables[$tableName]['schema'] ?? 'public');
            $recordJson = fetch_record_json($conn, $schemaName, $tableName, $recordId);
            $decoded = $recordJson === null ? null : json_decode($recordJson, true);
            $record = is_array($decoded) ? $decoded : null;
        }
        $records[] = [
            'table_name' => $tableName,
            'record_id' => $recordId,
            'changed_at' => $row['changed_at'],
            'record' => $record,
        ];
    }
    return $records;
}

function user_export_record_snapshots(\PgSql\Connection $conn, int $userId): ?array
{
    $snapshots = sys_table('record_snapshots');
    $usersLog = sys_table('users_log');
    return user_export_query_rows(
        $conn,
        'record_snapshots',
        "SELECT s.* FROM {$snapshots} s JOIN {$usersLog} l ON l.id = s.log_id "
        . 'WHERE l.user_id = $1 ORDER BY s.id DESC',
        [$userId]
    );
}

function user_export_payload(\PgSql\Connection $conn, int $userId): array
{
    $account = user_export_account($conn, $userId);
    if ($account === null) {
        throw new AdminApiMessage('User not found.');
    }
    $recordOwners = sys_table('record_owners');
    $config = sys_table('config');
    $configLog = sys_table('config_log');
    $payload = [
        'generated_at' => gmdate('c'),
        'user_id' => $userId,
        'unavailable' => [],
        'sections' => [
            'account' => $account,
            'access_grants' => admin_user_access_entry($userId),
            'owned_records' => user_export_owned_records($conn, $userId),
            'ownership_history' => user_export_query_rows(
                $conn,
                'record_owners',
                "SELECT * FROM {$recordOwners} WHERE owner_id = \$1 OR changed_by = \$1 ORDER BY id DESC",
                [$userId]
            ),
            'authored_comments' => user_export_table_rows($conn, 'comments', 'user_id', $userId),
            'notes' => user_export_table_rows($conn, 'notes', 'user_id', $userId),
            'chat_messages' => user_export_chat_rows($conn, $userId),
            'uploaded_files' => user_export_table_rows($conn, 'files', 'uploaded_by', $userId),
            'rag_files' => user_export_table_rows($conn, 'rag_files', 'uploaded_by', $userId),
            'rag_queries' => user_export_table_rows($conn, 'rag_queries', 'user_id', $userId),
            'notifications' => user_export_table_rows($conn, 'users_notifications', 'user_id', $userId),
            'imports' => user_export_table_rows($conn, 'imports', 'user_id', $userId),
            'automation_emails' => user_export_table_rows($conn, 'automation_emails', 'created_by', $userId),
            'release_migrations' => user_export_table_rows($conn, 'release_migrations', 'applied_by', $userId),
            'configuration_updates' => user_export_query_rows(
                $conn,
                'config',
                "SELECT * FROM {$config} WHERE updated_by = \$1",
                [$userId]
            ),
            'configuration_history' => user_export_query_rows(
                $conn,
                'config_log',
                "SELECT * FROM {$configLog} WHERE changed_by = \$1 ORDER BY id DESC",
                [$userId]
            ),
            'activity' => user_export_table_rows($conn, 'users_log', 'user_id', $userId),
            'record_snapshots' => user_export_record_snapshots($conn, $userId),
            'clickstats' => user_export_table_rows($conn, 'clickstats', 'user_id', $userId),
        ],
    ];
    foreach ($payload['sections'] as $name => $rows) {
        if ($rows === null && $name !== 'account' && $name !== 'access_grants') {
            $payload['unavailable'][] = $name;
        }
    }
    return $payload;
}

function user_erase_guards(\PgSql\Connection $conn, int $userId, string $role): void
{
    $actorId = admin_user_id() ?? 0;
    if ($userId === $actorId) {
        throw new AdminApiMessage('You cannot erase your own account.');
    }
    if ($role === 'admin') {
        $result = @pg_query(
            $conn,
            "SELECT COUNT(*) FROM " . sys_table('users') . " WHERE role = 'admin' AND is_active = true"
        );
        $activeAdmins = $result ? (int) pg_fetch_result($result, 0, 0) : 0;
        if ($activeAdmins <= 1) {
            throw new AdminApiMessage('You cannot erase the last active admin account.');
        }
    }
}

function user_erase_personal_data(\PgSql\Connection $conn, int $userId): void
{
    if (user_system_table_exists($conn, 'comments')) {
        $result = @pg_query_params($conn, 'DELETE FROM ' . sys_table('comments') . ' WHERE user_id = $1', [$userId]);
        if (!$result) {
            admin_db_fail($conn, 'users_erase:comments');
        }
    }
    $chatTable = sys_table('chat_messages');
    if (user_system_table_exists($conn, 'chat_messages')) {
        $result = @pg_query_params(
            $conn,
            "DELETE FROM {$chatTable} WHERE sender_id = \$1 OR recipient_id = \$1",
            [$userId]
        );
        if (!$result) {
            admin_db_fail($conn, 'users_erase:chat');
        }
    }
    $threadsTable = sys_table('chat_threads');
    if (user_system_table_exists($conn, 'chat_threads')) {
        $threadsResult = @pg_query_params(
            $conn,
            "SELECT id, member_ids FROM {$threadsTable} WHERE member_ids @> to_jsonb(\$1::int)",
            [$userId]
        );
        if ($threadsResult) {
            while ($threadRow = pg_fetch_assoc($threadsResult)) {
                $decoded = json_decode((string)$threadRow['member_ids'], true);
                if (!is_array($decoded)) {
                    continue;
                }
                $remaining = array_values(array_filter(
                    array_map('intval', $decoded),
                    static fn(int $id): bool => $id !== $userId
                ));
                if ($remaining === []) {
                    $updateResult = @pg_query_params(
                        $conn,
                        "UPDATE {$threadsTable} SET member_ids = \$1, is_visible = FALSE WHERE id = \$2",
                        ['[]', $threadRow['id']]
                    );
                } else {
                    $updateResult = @pg_query_params(
                        $conn,
                        "UPDATE {$threadsTable} SET member_ids = \$1 WHERE id = \$2",
                        [json_encode($remaining), $threadRow['id']]
                    );
                }
                if (!$updateResult) {
                    admin_db_fail($conn, 'users_erase:chat_threads');
                }
            }
        }
    }
    $notificationsTable = sys_table('users_notifications');
    if (user_system_table_exists($conn, 'users_notifications')) {
        $result = @pg_query_params($conn, "DELETE FROM {$notificationsTable} WHERE user_id = \$1", [$userId]);
        if (!$result) {
            admin_db_fail($conn, 'users_erase:notifications');
        }
    }
    if (user_system_table_exists($conn, 'automation_emails')) {
        $result = @pg_query_params(
            $conn,
            'UPDATE ' . sys_table('automation_emails') . ' SET created_by = 0 WHERE created_by = $1',
            [$userId]
        );
        if (!$result) {
            admin_db_fail($conn, 'users_erase:automation_emails');
        }
    }
}

function user_erase_account(\PgSql\Connection $conn, int $actorId, int $userId): void
{
    if (!pg_query($conn, 'BEGIN')) {
        admin_db_fail($conn, 'users_erase:begin');
    }
    try {
        user_erase_personal_data($conn, $userId);
        if (log_user_action($conn, $actorId, 'USER_ERASED', 'users', $userId) === null) {
            throw new AdminApiMessage('Could not record the erasure in the audit log.');
        }
        $result = @pg_query_params($conn, 'DELETE FROM ' . sys_table('users') . ' WHERE id = $1', [$userId]);
        if (!$result) {
            admin_db_fail($conn, 'users_erase');
        }
        if (pg_affected_rows($result) !== 1) {
            throw new AdminApiMessage('User not found or already erased.');
        }
        if (!pg_query($conn, 'COMMIT')) {
            admin_db_fail($conn, 'users_erase:commit');
        }
    } catch (ControlFlowException $signal) {
        pg_query($conn, 'ROLLBACK');
        throw $signal;
    } catch (Throwable $exception) {
        pg_query($conn, 'ROLLBACK');
        throw $exception;
    }
}

function user_anonymize_account(\PgSql\Connection $conn, int $userId): void
{
    $assignments = ['username = $1', 'is_active = false'];
    if (admin_user_contact_columns($conn)) {
        $assignments[] = 'first_name = NULL';
        $assignments[] = 'last_name = NULL';
        $assignments[] = 'email = NULL';
        $assignments[] = 'phone = NULL';
    }
    if (user_custom_column_present($conn)) {
        $assignments[] = "custom_fields = '{}'::jsonb";
    }
    $result = @pg_query_params(
        $conn,
        'UPDATE ' . sys_table('users') . ' SET ' . implode(', ', $assignments) . ' WHERE id = $2',
        ['deleted_' . $userId, $userId]
    );
    if (!$result) {
        admin_db_fail($conn, 'users_anonymize_deactivate');
    }
    if (pg_affected_rows($result) !== 1) {
        throw new AdminApiMessage('User not found.');
    }
}

function admin_users(AdminApiContext $context): void
{
    $action = $context->action;
    $adminActorId = admin_user_id() ?? 0;

    if ($action === 'users_list') {
        try {
            require_once __DIR__ . '/../../includes/db.php';
            $conn = db_connect();
            $hasContact = admin_user_contact_columns($conn);
            $hasCustom = user_custom_column_present($conn);
            $columns = 'id, username, is_active, role'
            . ($hasContact ? ', first_name, last_name, email, phone' : '')
            . ($hasCustom ? ', custom_fields' : '');
            $queryResult = @pg_query($conn, "SELECT {$columns} FROM " . sys_table('users') . ' ORDER BY id ASC');
            if (!$queryResult) {
                admin_user_schema_guard(pg_last_error($conn));
                admin_db_fail($conn, 'users_list');
            }

            $users = [];
            while ($row = pg_fetch_assoc($queryResult)) {
                $row['is_active'] = ($row['is_active'] === 't' || $row['is_active'] === true);
                if ($hasCustom) {
                    $row['custom_fields'] = user_custom_fields_decode($row['custom_fields'] ?? null);
                }
                $users[] = $row;
            }

            echo json_encode([
            'status'             => 'success',
            'users'              => $users,
            'contact_columns'    => $hasContact,
            'custom_columns'     => $hasCustom,
            'custom_fields_defs' => $hasCustom ? user_custom_field_definitions() : [],
            ]);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'users_add') {
        require_not_demo();

        $policy = admin_user_policy();
        $data = admin_input();
        [$username, $usernameError] = user_username_input($data['username'] ?? null);
        $password = $data['password'] ?? '';
        $role = in_array($data['role'] ?? '', USER_ROLES, true) ? $data['role'] : $policy['default_role'];

        if ($usernameError !== null) {
            admin_err($usernameError);
        }
        if ($password === '') {
            admin_err('Password is required.');
        }
        if (strlen($password) < $policy['min_password_length']) {
            echo json_encode([
            'status' => 'error',
            'error' => "Password must be at least {$policy['min_password_length']} characters.",
            ]);
            throw ResponseException::sent();
        }
        [$contact, $contactError] = admin_user_contact_input(is_array($data) ? $data : []);
        if ($contactError !== null) {
            admin_err($contactError);
        }
        [$customValues, $customError] = admin_user_custom_values_input(
            is_array($data) ? $data : [],
            user_custom_field_definitions()
        );
        if ($customError !== null) {
            admin_err($customError);
        }

        try {
            require_once __DIR__ . '/../../includes/db.php';
            require_once __DIR__ . '/../../includes/api_helpers.php';
            $conn = db_connect();

            $hasContact = admin_user_contact_columns($conn);
            if (!$hasContact && array_filter($contact, static fn($value) => $value !== null) !== []) {
                throw new AdminApiMessage(
                    'Contact details need the 3.3_user_contact migration '
                    . '(Migrations → Initialize System Tables). Leave them empty to create '
                    . 'the user without them.'
                );
            }
            $hasCustom = user_custom_column_present($conn);
            if (!$hasCustom && $customValues !== []) {
                throw new AdminApiMessage(
                    'Custom fields need the 4.8_user_custom_fields migration '
                    . '(Migrations → Initialize System Tables). Leave them empty to create '
                    . 'the user without them.'
                );
            }

            $newSalt = bin2hex(random_bytes(32));
            $hash    = password_hash($newSalt . $password, PASSWORD_ARGON2ID, ARGON2_OPTIONS);
            $columns    = 'username, password_hash, salt, password_algo, password_params, is_active, role';
            $values    = '$1, $2, $3, $4, $5, true, $6';
            $parameters  = [$username, $hash, $newSalt, 'argon2id', json_encode(ARGON2_OPTIONS), $role];
            if ($hasContact) {
                $columns  .= ', first_name, last_name, email, phone';
                $values  .= ', $7, $8, $9, $10';
                $parameters = array_merge($parameters, $contact);
            }
            if ($hasCustom) {
                $columns  .= ', custom_fields';
                $values  .= ', $' . (count($parameters) + 1);
                $parameters[] = json_encode((object) $customValues);
            }
            $sql = 'INSERT INTO ' . sys_table('users') . " ({$columns}) VALUES ({$values}) RETURNING id";
            $queryResult = @pg_query_params($conn, $sql, $parameters);
            if (!$queryResult) {
                admin_user_schema_guard(pg_last_error($conn));
                admin_db_fail($conn, 'users_add');
            }
            $newRow = pg_fetch_assoc($queryResult);
            $newUserId = (int)($newRow['id'] ?? 0);
            log_user_action($conn, $adminActorId, 'ADD_USER', 'users', $newUserId);
            echo json_encode(['status' => 'success']);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'users_update_username') {
        require_not_demo();

        $data = admin_input();
        $userId = (int)($data['id'] ?? 0);
        [$username, $usernameError] = user_username_input($data['username'] ?? null);
        if ($userId <= 0) {
            admin_err('Invalid user ID.');
        }
        if ($usernameError !== null) {
            admin_err($usernameError);
        }

        try {
            $conn = admin_conn();
            $sql = 'UPDATE ' . sys_table('users')
                . ' SET username = $1 WHERE id = $2 RETURNING id, username';
            if (!@pg_send_query_params($conn, $sql, [$username, $userId])) {
                admin_db_fail($conn, 'users_update_username:send');
            }
            $queryResult = pg_get_result($conn);
            if ($queryResult === false) {
                admin_db_fail($conn, 'users_update_username:result');
            }
            if (pg_result_status($queryResult) !== PGSQL_TUPLES_OK) {
                if (pg_result_error_field($queryResult, PGSQL_DIAG_SQLSTATE) === '23505') {
                    throw new AdminApiMessage('Username already exists.');
                }
                error_log('[admin_api][users_update_username] ' . pg_result_error($queryResult));
                throw new AdminApiMessage('Database operation failed. Check server logs for details.');
            }
            if (pg_affected_rows($queryResult) !== 1) {
                throw new AdminApiMessage('User not found.');
            }

            $updatedUser = pg_fetch_assoc($queryResult);
            log_user_action($conn, $adminActorId, 'UPDATE_USERNAME', 'users', $userId);
            if ($userId === $adminActorId) {
                $_SESSION['username'] = $username;
            }
            echo json_encode([
                'status' => 'success',
                'user' => [
                    'id' => (int)$updatedUser['id'],
                    'username' => $updatedUser['username'],
                ],
            ]);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'users_toggle') {
        require_not_demo();

        $data = json_decode(file_get_contents('php://input'), true);
        $userId = (int)($data['id'] ?? 0);
        $isActive = (bool)($data['is_active'] ?? false);
        if ($userId <= 0) {
            admin_err('Invalid user ID.');
        }

        try {
            require_once __DIR__ . '/../../includes/db.php';
            require_once __DIR__ . '/../../includes/api_helpers.php';
            $conn = db_connect();
            $sql = "UPDATE " . sys_table('users') . " SET is_active = $1 WHERE id = $2";
            $queryResult = @pg_query_params($conn, $sql, [$isActive ? 'true' : 'false', $userId]);
            if (!$queryResult) {
                admin_db_fail($conn, 'users_toggle');
            }
            log_user_action($conn, $adminActorId, 'TOGGLE_USER', 'users', $userId);
            echo json_encode(['status' => 'success']);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'users_update_role') {
        require_not_demo();

        $data = json_decode(file_get_contents('php://input'), true);
        $userId = (int)($data['id'] ?? 0);
        $role = in_array($data['role'] ?? '', USER_ROLES, true) ? $data['role'] : admin_user_policy()['default_role'];

        if ($userId <= 0) {
            admin_err('Invalid user ID.');
        }

        try {
            require_once __DIR__ . '/../../includes/db.php';
            require_once __DIR__ . '/../../includes/api_helpers.php';
            $conn = db_connect();
            $sql = "UPDATE " . sys_table('users') . " SET role = $1 WHERE id = $2";
            $queryResult = @pg_query_params($conn, $sql, [$role, $userId]);
            if (!$queryResult) {
                admin_db_fail($conn, 'users_update_role');
            }
            log_user_action($conn, $adminActorId, 'UPDATE_ROLE', 'users', $userId);
            echo json_encode(['status' => 'success']);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'users_update_contact') {
        require_not_demo();

        $data = json_decode(file_get_contents('php://input'), true);
        $userId = (int)($data['id'] ?? 0);

        if ($userId <= 0) {
            admin_err('Invalid user ID.');
        }
        $hasCustomInput = is_array($data) && array_key_exists('custom_fields', $data);
        [$contact, $contactError] = admin_user_contact_input(is_array($data) ? $data : []);
        if ($contactError !== null) {
            admin_err($contactError);
        }
        [$customValues, $customError] = admin_user_custom_values_input(
            is_array($data) ? $data : [],
            user_custom_field_definitions()
        );
        if ($customError !== null) {
            admin_err($customError);
        }

        try {
            require_once __DIR__ . '/../../includes/db.php';
            require_once __DIR__ . '/../../includes/api_helpers.php';
            $conn = db_connect();

            if (!admin_user_contact_columns($conn)) {
                throw new AdminApiMessage(
                    'Contact details need the 3.3_user_contact migration '
                    . '(Migrations → Initialize System Tables).'
                );
            }
            $hasCustom = user_custom_column_present($conn);
            if (!$hasCustom && $customValues !== []) {
                throw new AdminApiMessage(
                    'Custom fields need the 4.8_user_custom_fields migration '
                    . '(Migrations → Initialize System Tables).'
                );
            }
            if ($hasCustom && $hasCustomInput) {
                $sql = 'UPDATE ' . sys_table('users')
                . ' SET first_name = $1, last_name = $2, email = $3, phone = $4, custom_fields = $6::jsonb'
                . ' WHERE id = $5';
                $parameters = array_merge($contact, [$userId, json_encode((object) $customValues)]);
            } else {
                $sql = 'UPDATE ' . sys_table('users')
                . ' SET first_name = $1, last_name = $2, email = $3, phone = $4 WHERE id = $5';
                $parameters = array_merge($contact, [$userId]);
            }
            $queryResult = @pg_query_params($conn, $sql, $parameters);
            if (!$queryResult) {
                admin_user_schema_guard(pg_last_error($conn));
                admin_db_fail($conn, 'users_update_contact');
            }

            if (pg_affected_rows($queryResult) === 0) {
                admin_err('User not found.');
            }
            log_user_action($conn, $adminActorId, 'UPDATE_USER_CONTACT', 'users', $userId);
            $responseUser = [
            'id' => $userId,
            'first_name' => $contact[0],
            'last_name' => $contact[1],
            'email' => $contact[2],
            'phone' => $contact[3],
            ];
            if ($hasCustom && $hasCustomInput) {
                $responseUser['custom_fields'] = (object) $customValues;
            }
            echo json_encode([
            'status' => 'success',
            'user' => $responseUser,
            ]);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'users_change_password') {
        require_not_demo();

        $data     = json_decode(file_get_contents('php://input'), true);
        $userId   = (int)($data['id'] ?? 0);
        $password = $data['password'] ?? '';

        if ($userId <= 0 || $password === '') {
            admin_err('User ID and password are required.');
        }
        $minimumLength = admin_user_policy()['min_password_length'];
        if (strlen($password) < $minimumLength) {
            admin_err("Password must be at least {$minimumLength} characters.");
        }

        try {
            require_once __DIR__ . '/../../includes/db.php';
            require_once __DIR__ . '/../../includes/api_helpers.php';
            $conn    = db_connect();
            $newSalt = bin2hex(random_bytes(32));
            $hash    = password_hash($newSalt . $password, PASSWORD_ARGON2ID, ARGON2_OPTIONS);
            $sql     = 'UPDATE ' . sys_table('users')
            . ' SET password_hash = $1, salt = $2, password_algo = $3, password_params = $4 WHERE id = $5';
            $queryResult = @pg_query_params($conn, $sql, [
            $hash, $newSalt, 'argon2id',
            json_encode(ARGON2_OPTIONS),
            $userId,
            ]);
            if (!$queryResult) {
                admin_db_fail($conn, 'users_change_password');
            }
            log_user_action($conn, $adminActorId, 'CHANGE_PASSWORD', 'users', $userId);
            echo json_encode(['status' => 'success']);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'users_stats') {
        try {
            require_once __DIR__ . '/../../includes/db.php';
            $conn    = db_connect();
            $usersTable  = sys_table('users');
            $usersLogTable    = sys_table('users_log');

            $countResult = @pg_query(
                $conn,
                "SELECT role, is_active, COUNT(*) AS c FROM {$usersTable} GROUP BY role, is_active"
            );
            if (!$countResult) {
                admin_db_fail($conn, 'users_stats');
            }

            $total = 0;
            $active = 0;
            $byRole = ['admin' => 0, 'editor' => 0, 'viewer' => 0];
            while ($row = pg_fetch_assoc($countResult)) {
                $count = (int) $row['c'];
                $total += $count;
                if ($row['is_active'] === 't' || $row['is_active'] === true) {
                    $active += $count;
                }
                $role = in_array($row['role'] ?? '', USER_ROLES, true) ? $row['role'] : 'editor';
                $byRole[$role] += $count;
            }

            $ragCountResult = @pg_query($conn, "
            SELECT ul.action, ul.target_table,
                   TO_CHAR(ul.created_at, 'YYYY-MM-DD HH24:MI') AS created_at,
                   u.username
            FROM {$usersLogTable} ul
            LEFT JOIN {$usersTable} u ON u.id = ul.user_id
            WHERE ul.target_table = 'users'
            ORDER BY ul.created_at DESC
            LIMIT 10
        ");
            $recent = [];
            if ($ragCountResult) {
                while ($row = pg_fetch_assoc($ragCountResult)) {
                    $recent[] = $row;
                }
            }

            echo json_encode([
            'status' => 'success',
            'total' => $total,
            'active' => $active,
            'inactive' => $total - $active,
            'by_role' => $byRole,
            'recent' => $recent,
            ]);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'user_policy_get') {
        throw ResponseException::encoded(
            ['status' => 'success', 'password_min_length' => PASSWORD_MIN_LENGTH] + admin_user_policy()
        );
    }

    if ($action === 'user_policy_save') {
        require_not_demo();

        $data = json_decode(file_get_contents('php://input'), true);
        $minimumLength = (int) ($data['min_password_length'] ?? 0);
        $defaultRole = $data['default_role'] ?? '';

        if ($minimumLength < PASSWORD_MIN_LENGTH) {
            admin_err('Minimum password length must be at least ' . PASSWORD_MIN_LENGTH . '.');
        }
        if (!in_array($defaultRole, USER_ROLES, true)) {
            admin_err('Invalid default role.');
        }

        $result = config_save('user_policy', [
        'min_password_length' => $minimumLength,
        'default_role' => $defaultRole,
        ], null, $adminActorId ?: null);
        if ($result['status'] !== 'ok') {
            admin_err($result['error'] ?? 'Save failed.');
        }

        require_once __DIR__ . '/../../includes/db.php';
        require_once __DIR__ . '/../../includes/api_helpers.php';
        log_user_action(db_connect(), $adminActorId, 'UPDATE_USER_POLICY', 'users', 0);
        admin_ok();
    }

    if ($action === 'user_tables_get') {
        $userId = (int) (os_request()->queryAll()['user_id'] ?? 0);
        if ($userId <= 0) {
            admin_err('Invalid user ID.');
        }

        $entry      = admin_user_access_entry($userId);
        $assignable = admin_assignable_items();

        $scopes = [];
        $items  = [];
        foreach (USER_ACCESS_SCOPES as $scope => $definition) {
            $scopes[] = [
            'key'   => $scope,
            'title' => $definition['title'],

            'noun'  => $definition['plural'],
            'empty' => $definition['empty'],
            ];

            $items[$scope] = (object) $assignable[$scope];
        }

        echo json_encode([
        'status'   => 'success',
        'user_id'  => $userId,
        'scopes'   => $scopes,
        'selected' => (object) $entry,
        'items'    => (object) $items,

        'hidden_children' => (object) admin_hidden_children_map(array_keys($assignable['tables'])),
        ]);
        throw ResponseException::sent();
    }

    if ($action === 'user_tables_save') {
        require_not_demo();

        $data   = json_decode(file_get_contents('php://input'), true);
        $userId = (int) ($data['user_id'] ?? 0);

        if ($userId <= 0) {
            admin_err('Invalid user ID.');
        }

        $assignable = admin_assignable_items();
        $clean      = [];
        foreach (USER_ACCESS_SCOPES as $scope => $definition) {
            if (!is_array($data[$scope] ?? null)) {
                continue;
            }
            $seen = [];
            foreach ($data[$scope] as $name) {
                if (!is_string($name) || !isset($assignable[$scope][$name])) {
                    echo json_encode([
                    'status' => 'error',
                    'error'  => 'Unknown ' . $definition['noun'] . ' in selection.',
                    ]);
                    throw ResponseException::sent();
                }
                $seen[$name] = true;
            }

            $clean[$scope] = array_map('strval', array_keys($seen));
        }
        $stored = admin_user_access_entry($userId);
        $clean  = merge_user_access_selection($clean, $stored);
        $clean['perms'] = admin_clean_permissions(
            $data['perms'] ?? null,
            $assignable['tables'],
            $stored['perms'] ?? []
        );

        try {
            require_once __DIR__ . '/../../includes/db.php';
            require_once __DIR__ . '/../../includes/api_helpers.php';
            $conn = db_connect();

            $usersResult = @pg_query_params(
                $conn,
                'SELECT id, role FROM ' . sys_table('users') . ' WHERE id = $1',
                [$userId]
            );
            if (!$usersResult) {
                    admin_db_fail($conn, 'user_tables_save');
            }
            $target = pg_fetch_assoc($usersResult);
            if (!$target) {
                admin_err('User not found.');
            }

            if (($target['role'] ?? '') === 'admin') {
                echo json_encode([
                'status' => 'error',
                'error'  => 'Table access does not apply to admin accounts.',
                ]);
                throw ResponseException::sent();
            }

            $row   = config_get_row('user_table_access');
            $users = is_array($row['value']['users'] ?? null) ? $row['value']['users'] : [];

            $entry = array_filter($clean, static fn(array $list): bool => $list !== []);
            if ($entry === []) {
                unset($users[(string) $userId]);
            } else {
                $users[(string) $userId] = $entry;
            }

            $idsResult = @pg_query($conn, 'SELECT id FROM ' . sys_table('users'));
            if ($idsResult) {
                $live = [];
                while ($row = pg_fetch_assoc($idsResult)) {
                    $live[(string) (int) $row['id']] = true;
                }
                $users = array_intersect_key($users, $live);
            }

            $result = config_save(
                'user_table_access',
                ['users' => (object) $users],
                $row['version'] ?? null,
                $adminActorId ?: null
            );
            if ($result['status'] === 'conflict') {
                    echo json_encode([
                        'status' => 'error',
                        'error'  => 'Someone else changed table access meanwhile. Reload and try again.',
                    ]);
                    throw ResponseException::sent();
            }
            if ($result['status'] !== 'ok') {
                admin_err($result['error'] ?? 'Save failed.');
            }

            log_user_action($conn, $adminActorId, 'UPDATE_USER_TABLES', 'users', $userId);
            echo json_encode(['status' => 'success'] + $clean);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'user_fields_get') {
        throw ResponseException::encoded([
        'status' => 'success',
        'fields' => user_custom_field_definitions(),
        ]);
    }

    if ($action === 'user_fields_save') {
        require_not_demo();

        $data = json_decode(file_get_contents('php://input'), true);
        if (!is_array($data)) {
            admin_err('Invalid JSON body.');
        }
        $submitted = $data['fields'] ?? null;
        if ($submitted === null) {
            admin_err('Fields are required.');
        }
        if (!is_array($submitted)) {
            admin_err('Fields must be an array.');
        }
        if (count($submitted) > 30) {
            admin_err('At most 30 custom fields are allowed.');
        }

        $definitions = [];
        foreach ($submitted as $field) {
            if (!is_array($field)) {
                admin_err('Each field must be an object.');
            }
            $keyValue = $field['key'] ?? '';
            $labelValue = $field['label'] ?? '';
            $typeValue = $field['type'] ?? 'text';
            if (!is_string($keyValue) || !is_string($labelValue) || !is_string($typeValue)) {
                admin_err('Field key, label and type must be text values.');
            }
            $key = trim($keyValue);
            $label = trim($labelValue);
            $type = $typeValue;

            if ($key === '' || preg_match('/^[a-z][a-z0-9_]{0,49}$/', $key) !== 1) {
                admin_err(
                    'Field keys must start with a lowercase letter and contain only lowercase '
                    . 'letters, digits and underscores (max 50 characters).'
                );
            }
            if ($label === '' || mb_strlen($label) > 100) {
                admin_err('Field labels are required and must be at most 100 characters.');
            }
            if (!in_array($type, USER_CUSTOM_FIELD_TYPES, true)) {
                admin_err('Unknown field type: ' . $type);
            }
            if (isset($definitions[$key])) {
                admin_err('Duplicate field key: ' . $key);
            }
            $definitions[$key] = ['key' => $key, 'label' => $label, 'type' => $type];
        }
        $fields = array_values($definitions);

        $row = config_get_row('user_custom_fields');
        $result = config_save(
            'user_custom_fields',
            ['fields' => $fields],
            $row['version'] ?? null,
            $adminActorId ?: null
        );
        if ($result['status'] === 'conflict') {
            admin_err('Config was modified by someone else — reload and retry.');
        }
        if ($result['status'] !== 'ok') {
            admin_err($result['error'] ?? 'Failed to save custom fields.');
        }

        require_once __DIR__ . '/../../includes/db.php';
        require_once __DIR__ . '/../../includes/api_helpers.php';
        log_user_action(db_connect(), $adminActorId, 'UPDATE_USER_FIELDS', 'users', 0);
        echo json_encode(['status' => 'success', 'fields' => $fields]);
        throw ResponseException::sent();
    }

    if ($action === 'users_export') {
        $userId = (int) (os_request()->queryAll()['user_id'] ?? 0);
        if ($userId <= 0) {
            admin_err('Invalid user ID.');
        }
        try {
            require_once __DIR__ . '/../../includes/db.php';
            $conn = db_connect();
            echo json_encode(['status' => 'success', 'export' => user_export_payload($conn, $userId)]);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'users_erase') {
        require_not_demo();
        $data = json_decode(file_get_contents('php://input'), true);
        $userId = (int)($data['id'] ?? 0);
        if ($userId <= 0) {
            admin_err('Invalid user ID.');
        }
        try {
            require_once __DIR__ . '/../../includes/db.php';
            require_once __DIR__ . '/../../includes/api_helpers.php';
            $conn = db_connect();
            $target = user_export_account($conn, $userId);
            if ($target === null) {
                admin_err('User not found.');
            }
            user_erase_guards($conn, $userId, (string)($target['role'] ?? ''));
            user_erase_account($conn, $adminActorId, $userId);
            echo json_encode(['status' => 'success']);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'users_anonymize_deactivate') {
        require_not_demo();
        $data = json_decode(file_get_contents('php://input'), true);
        $userId = (int)($data['id'] ?? 0);
        if ($userId <= 0) {
            admin_err('Invalid user ID.');
        }
        try {
            require_once __DIR__ . '/../../includes/db.php';
            require_once __DIR__ . '/../../includes/api_helpers.php';
            $conn = db_connect();
            $target = user_export_account($conn, $userId);
            if ($target === null) {
                admin_err('User not found.');
            }
            user_erase_guards($conn, $userId, (string)($target['role'] ?? ''));
            user_anonymize_account($conn, $userId);
            log_user_action($conn, $adminActorId, 'USER_ANONYMIZED', 'users', $userId);
            echo json_encode(['status' => 'success']);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }
}
