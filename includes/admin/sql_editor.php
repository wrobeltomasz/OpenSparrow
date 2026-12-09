<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

use App\Exception\ControlFlowException;
use App\Exception\ResponseException;

if (!function_exists('sql_editor_enabled')) {
    function sql_editor_enabled(): bool
    {
        return SQL_EDITOR_ENABLED;
    }
}

if (!function_exists('sql_editor_first_keyword')) {
    function sql_editor_first_keyword(string $sql): ?string
    {
        $length = strlen($sql);
        $index = 0;

        while ($index < $length) {
            $char = $sql[$index];

            if (ctype_space($char)) {
                $index++;
                continue;
            }

            if ($char === '-' && ($sql[$index + 1] ?? '') === '-') {
                $index += 2;
                while ($index < $length && $sql[$index] !== "\n") {
                    $index++;
                }
                continue;
            }

            if ($char === '/' && ($sql[$index + 1] ?? '') === '*') {
                $index += 2;
                $nesting = 1;
                while ($index < $length && $nesting > 0) {
                    if ($sql[$index] === '/' && ($sql[$index + 1] ?? '') === '*') {
                        $nesting++;
                        $index += 2;
                    } elseif ($sql[$index] === '*' && ($sql[$index + 1] ?? '') === '/') {
                        $nesting--;
                        $index += 2;
                    } else {
                        $index++;
                    }
                }
                continue;
            }

            break;
        }

        $start = $index;
        while ($index < $length && (ctype_alpha($sql[$index]) || $sql[$index] === '_')) {
            $index++;
        }

        $word = strtoupper(substr($sql, $start, $index - $start));
        return $word === '' ? null : $word;
    }
}

if (!function_exists('sql_editor_tokens')) {
    function sql_editor_tokens(string $sql): array
    {
        $length = strlen($sql);
        $index = 0;
        $depth = 0;
        $tokens = [];

        while ($index < $length) {
            $char = $sql[$index];

            if (ctype_space($char)) {
                $index++;
                continue;
            }

            if ($char === '-' && ($sql[$index + 1] ?? '') === '-') {
                $index += 2;
                while ($index < $length && $sql[$index] !== "\n") {
                    $index++;
                }
                continue;
            }

            if ($char === '/' && ($sql[$index + 1] ?? '') === '*') {
                $index += 2;
                $nesting = 1;
                while ($index < $length && $nesting > 0) {
                    if ($sql[$index] === '/' && ($sql[$index + 1] ?? '') === '*') {
                        $nesting++;
                        $index += 2;
                    } elseif ($sql[$index] === '*' && ($sql[$index + 1] ?? '') === '/') {
                        $nesting--;
                        $index += 2;
                    } else {
                        $index++;
                    }
                }
                continue;
            }

            if ($char === "'" || $char === '"') {
                $quote = $char;
                $index++;
                while ($index < $length) {
                    if ($sql[$index] === $quote && ($sql[$index + 1] ?? '') === $quote) {
                        $index += 2;
                        continue;
                    }
                    if ($sql[$index] === $quote) {
                        $index++;
                        break;
                    }
                    $index++;
                }
                continue;
            }

            if ($char === '$') {
                $delimiterStart = $index;
                $index++;
                while ($index < $length && (ctype_alnum($sql[$index]) || $sql[$index] === '_')) {
                    $index++;
                }
                if ($index < $length && $sql[$index] === '$') {
                    $index++;
                    $delimiter = substr($sql, $delimiterStart, $index - $delimiterStart);
                    $position = strpos($sql, $delimiter, $index);
                    $index = $position === false ? $length : $position + strlen($delimiter);
                }
                continue;
            }

            if ($char === '(') {
                $depth++;
                $index++;
                continue;
            }

            if ($char === ')') {
                $depth = max(0, $depth - 1);
                $index++;
                continue;
            }

            if (ctype_alpha($char) || $char === '_') {
                $start = $index;
                while ($index < $length && (ctype_alnum($sql[$index]) || $sql[$index] === '_')) {
                    $index++;
                }
                $tokens[] = [
                    'word'  => strtoupper(substr($sql, $start, $index - $start)),
                    'depth' => $depth,
                ];
                continue;
            }

            $index++;
        }

        return $tokens;
    }
}

if (!function_exists('sql_editor_has_top_level_word')) {
    function sql_editor_has_top_level_word(string $sql, string $word): bool
    {
        $word = strtoupper($word);
        foreach (sql_editor_tokens($sql) as $token) {
            if ($token['word'] === $word && $token['depth'] === 0) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('sql_editor_has_top_level_into')) {
    function sql_editor_has_top_level_into(string $sql): bool
    {
        return sql_editor_has_top_level_word($sql, 'INTO');
    }
}

function sql_editor_explain_uses_analyze(string $sql): bool
{
    $statementVerbs = [
        'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'MERGE', 'VALUES', 'TABLE', 'WITH',
        'CREATE', 'DECLARE', 'EXECUTE', 'IMPORT',
    ];

    foreach (sql_editor_tokens($sql) as $token) {
        if ($token['depth'] === 0 && in_array($token['word'], $statementVerbs, true)) {
            return false;
        }
        if ($token['word'] === 'ANALYZE' && $token['depth'] <= 1) {
            return true;
        }
    }

    return false;
}

function sql_editor_validate(string $sql): ?string
{
    $verb = sql_editor_first_keyword($sql);
    $allowedVerbs = ['SELECT', 'WITH', 'INSERT', 'UPDATE', 'DELETE', 'MERGE', 'VALUES', 'TABLE', 'EXPLAIN', 'SHOW'];

    if ($verb === null || !in_array($verb, $allowedVerbs, true)) {
        return 'Only SELECT/INSERT/UPDATE/DELETE statements are allowed (no DDL).';
    }
    if ($verb === 'EXPLAIN' && sql_editor_explain_uses_analyze($sql)) {
        return 'EXPLAIN ANALYZE is not allowed.';
    }
    if (in_array($verb, ['SELECT', 'WITH', 'EXPLAIN'], true) && sql_editor_has_top_level_into($sql)) {
        return 'SELECT INTO is not allowed (it creates a table).';
    }
    return null;
}

function sql_editor_is_write(string $sql): bool
{
    $verb = sql_editor_first_keyword($sql);
    return in_array($verb, ['INSERT', 'UPDATE', 'DELETE', 'MERGE', 'WITH'], true);
}

function sql_editor_execute(\PgSql\Connection $conn, string $sql, bool $isWrite): array
{
    if (pg_transaction_status($conn) !== PGSQL_TRANSACTION_IDLE) {
        error_log('[sql_editor] Connection is already inside a transaction.');
        throw new AdminApiMessage('Database transaction could not be started. Check server logs for details.');
    }

    $transactionStarted = false;
    $committed = false;

    try {
        $beginResult = @pg_query($conn, $isWrite ? 'BEGIN' : 'BEGIN READ ONLY');
        if ($beginResult === false) {
            admin_db_fail($conn, 'sql_editor_begin');
        }
        $transactionStarted = true;

        $timeoutResult = @pg_query($conn, "SET LOCAL statement_timeout = '10s'");
        if ($timeoutResult === false) {
            admin_db_fail($conn, 'sql_editor_timeout');
        }

        $result = @pg_query_params($conn, $sql, []);
        if ($result === false) {
            admin_db_fail($conn, 'sql_editor');
        }

        $columns = [];
        $rows = [];
        $truncated = false;
        $affected = null;

        $columnCount = pg_num_fields($result);
        if ($columnCount > 0) {
            for ($index = 0; $index < $columnCount; $index++) {
                $columns[] = pg_field_name($result, $index);
            }
            while (count($rows) < 500 && ($row = pg_fetch_assoc($result)) !== false) {
                $rows[] = $row;
            }
            if (pg_fetch_assoc($result) !== false) {
                $truncated = true;
            }
        } else {
            $affected = pg_affected_rows($result);
        }

        $commitResult = @pg_query($conn, 'COMMIT');
        if ($commitResult === false) {
            admin_db_fail($conn, 'sql_editor_commit');
        }
        $committed = true;
    } finally {
        if ($transactionStarted && !$committed) {
            @pg_query($conn, 'ROLLBACK');
        }
    }

    return [
        'columns' => $columns,
        'rows' => $rows,
        'truncated' => $truncated,
        'affected' => $affected,
    ];
}

function admin_sql_editor(AdminApiContext $context): void
{
    $action = $context->action;

    if ($action === 'sql_editor_setting') {
        echo json_encode(['enabled' => sql_editor_enabled()]);
        throw ResponseException::sent();
    }

    if ($action === 'sql_run') {
        require_not_demo('Demo mode — writes disabled.');

        if (!sql_editor_enabled()) {
            admin_err('SQL Editor is disabled. Set SQL_EDITOR_ENABLED=true to enable it.', 403);
        }

        $body = json_decode((string) file_get_contents('php://input'), true) ?? [];
        $sql = is_string($body['sql'] ?? null) ? trim($body['sql']) : '';

        if ($sql === '') {
            admin_err('Enter a SQL statement.');
        }
        if (strlen($sql) > 16384) {
            admin_err('Statement is too long (max 16 KB).');
        }

        $validationError = sql_editor_validate($sql);
        if ($validationError !== null) {
            admin_err($validationError);
        }

        $isWrite = sql_editor_is_write($sql);
        if ($isWrite && ($body['confirm_write'] ?? false) !== true) {
            admin_err('Write statements require confirm_write: true.', 403);
        }

        $verb = sql_editor_first_keyword($sql);
        $conn = admin_conn();

        try {
            $result = sql_editor_execute($conn, $sql, $isWrite);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            admin_err(admin_error_message($exception));
        }

        log_user_action($conn, (int) (admin_user_id() ?? 0), 'SQL_RUN', 'sql_editor', null);
        error_log('[sql_editor] user=' . (admin_user_id() ?? '') . ' verb=' . (string) $verb
            . ' write=' . ($isWrite ? '1' : '0') . ' sha256=' . hash('sha256', $sql));

        admin_ok($result);
    }
}
