<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

use App\Exception\ControlFlowException;
use App\Exception\ResponseException;

$action = $action ?? '';

if (!function_exists('sql_editor_enabled')) {
    function sql_editor_enabled(): bool
    {
        $settings = admin_read_settings();
        return (bool) ($settings['sql_editor_enabled'] ?? false);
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

if (!function_exists('sql_editor_has_top_level_into')) {
    function sql_editor_has_top_level_into(string $sql): bool
    {
        $length = strlen($sql);
        $index = 0;
        $depth = 0;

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

            if ($char === "'") {
                $index++;
                while ($index < $length) {
                    if ($sql[$index] === "'" && ($sql[$index + 1] ?? '') === "'") {
                        $index += 2;
                        continue;
                    }
                    if ($sql[$index] === "'") {
                        $index++;
                        break;
                    }
                    $index++;
                }
                continue;
            }

            if ($char === '"') {
                $index++;
                while ($index < $length) {
                    if ($sql[$index] === '"' && ($sql[$index + 1] ?? '') === '"') {
                        $index += 2;
                        continue;
                    }
                    if ($sql[$index] === '"') {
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
                if (strtoupper(substr($sql, $start, $index - $start)) === 'INTO' && $depth === 0) {
                    return true;
                }
                continue;
            }

            $index++;
        }

        return false;
    }
}

if ($action === 'sql_editor_setting') {
    echo json_encode(['enabled' => sql_editor_enabled()]);
    throw ResponseException::sent();
}

if ($action === 'sql_editor_setting_save') {
    require_not_demo();

    $body = json_decode((string) file_get_contents('php://input'), true) ?? [];
    $enabled = (bool) ($body['enabled'] ?? false);

    $settings = admin_read_settings();
    $settings['sql_editor_enabled'] = $enabled;
    admin_save_settings($settings);

    admin_ok(['enabled' => $enabled]);
}

if ($action === 'sql_run') {
    require_not_demo('Demo mode — writes disabled.');

    if (!sql_editor_enabled()) {
        admin_err('SQL Editor is disabled. Enable it in the SQL Editor settings first.', 403);
    }

    $body = json_decode((string) file_get_contents('php://input'), true) ?? [];
    $sql = is_string($body['sql'] ?? null) ? trim($body['sql']) : '';

    if ($sql === '') {
        admin_err('Enter a SQL statement.');
    }
    if (strlen($sql) > 16384) {
        admin_err('Statement is too long (max 16 KB).');
    }

    $allowedVerbs = ['SELECT', 'WITH', 'INSERT', 'UPDATE', 'DELETE', 'MERGE', 'VALUES', 'TABLE', 'EXPLAIN', 'SHOW'];
    $verb = sql_editor_first_keyword($sql);

    if ($verb === null || !in_array($verb, $allowedVerbs, true)) {
        admin_err('Only SELECT/INSERT/UPDATE/DELETE statements are allowed (no DDL).');
    }
    if (($verb === 'SELECT' || $verb === 'EXPLAIN') && sql_editor_has_top_level_into($sql)) {
        admin_err('SELECT INTO is not allowed (it creates a table).');
    }

    try {
        $conn = admin_conn();

        @pg_query($conn, 'SET statement_timeout = ' . pg_escape_literal($conn, '10s'));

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

        log_user_action($conn, (int) (admin_user_id() ?? 0), 'SQL_RUN', 'sql_editor', null);
        error_log('[sql_editor] user=' . (admin_user_id() ?? '') . ' statement='
            . str_replace(["\n", "\r", "\t"], ' ', $sql));

        admin_ok([
            'columns' => $columns,
            'rows' => $rows,
            'truncated' => $truncated,
            'affected' => $affected,
        ]);
    } catch (ControlFlowException $signal) {
        throw $signal;
    } catch (Throwable $exception) {
        admin_err(admin_error_message($exception));
    }
}
