<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Integration;

final class AutomationActionsTest extends DatabaseTestCase
{
    private int $probeUserId = 1;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/automations.php';
    }

    private function record(): array
    {
        return ['id' => '1', 'name' => 'Anna', 'status' => 'won'];
    }

    private function fetch(string $sql, array $parameters = []): array
    {
        $result = pg_query_params($this->connection, $sql, $parameters);
        $rows = $result === false ? [] : pg_fetch_all($result);
        if ($result !== false) {
            pg_free_result($result);
        }
        return $rows === false ? [] : $rows;
    }

    public function testExecuteActionRejectsUpdateOnDeleteEvent(): void
    {
        $error = auto_execute_action(
            $this->connection,
            'public',
            'contacts',
            1,
            [],
            ['type' => 'update', 'set' => ['name' => 'x']],
            7,
            'rule-1',
            'delete'
        );

        $this->assertSame('update: not available on delete events', $error);
    }

    public function testExecuteActionIgnoresUnknownActionTypes(): void
    {
        $this->assertNull(auto_execute_action(
            $this->connection,
            'public',
            'contacts',
            1,
            [],
            ['type' => '__nope__'],
            7
        ));
    }

    public function testUpdateActionAppliesTemplateAndSet(): void
    {
        $error = auto_action_update(
            $this->connection,
            'spw_crm',
            'contacts',
            1,
            $this->record(),
            ['set' => ['first_name' => '{{ current_user.id }}']],
            42
        );

        $this->assertNull($error);
    }

    public function testUpdateActionWithEmptySetIsANoOp(): void
    {
        $this->assertNull(auto_action_update(
            $this->connection,
            'spw_crm',
            'contacts',
            1,
            $this->record(),
            ['set' => ['' => 'value']],
            42
        ));
        $this->assertNull(auto_action_update(
            $this->connection,
            'spw_crm',
            'contacts',
            1,
            $this->record(),
            ['set' => []],
            42
        ));
    }

    public function testNotifyActionRequiresATitle(): void
    {
        $this->assertSame(
            'notify: title is required',
            auto_action_notify($this->connection, 1, 'rule-1', $this->record(), [], 42)
        );
    }

    public function testNotifyActionRejectsInvalidUserId(): void
    {
        $error = auto_action_notify(
            $this->connection,
            1,
            'rule-1',
            $this->record(),
            ['title' => 'hello', 'user_ids' => ['not-a-number']],
            42
        );

        $this->assertSame('notify: invalid user_id (not-a-number)', $error);
    }

    public function testNotifyActionDeduplicatesPerDay(): void
    {
        $action = ['title' => 'hello', 'user_ids' => [$this->probeUserId]];

        $this->assertNull(auto_action_notify($this->connection, 1, 'rule-1', $this->record(), $action, 42));
        $this->assertNull(auto_action_notify($this->connection, 1, 'rule-1', $this->record(), $action, 42));

        $rows = $this->fetch(
            'SELECT COUNT(*) AS total FROM ' . sys_table('users_notifications')
            . ' WHERE source_table = $1 AND source_id = $2',
            ['auto_rule-1', 1]
        );

        $this->assertSame(1, (int) $rows[0]['total']);
    }

    public function testNotifyActionDefaultsRecipientToCurrentUser(): void
    {
        $this->assertNull(auto_action_notify(
            $this->connection,
            2,
            'rule-2',
            $this->record(),
            ['title' => 'hello'],
            42
        ));

        $rows = $this->fetch(
            'SELECT user_id FROM ' . sys_table('users_notifications')
            . ' WHERE source_table = $1 AND source_id = $2',
            ['auto_rule-2', 2]
        );

        $this->assertSame([['user_id' => '42']], $rows);
    }

    public function testEmailActionRequiresRecipientsAndSubject(): void
    {
        $this->assertSame(
            'email: no recipients',
            auto_action_email($this->connection, 'contacts', 1, $this->record(), [], 42, 'rule-1')
        );
        $this->assertSame(
            'email: subject is required',
            auto_action_email($this->connection, 'contacts', 1, $this->record(), ['recipients' => 'a@b.c'], 42, 'rule-1')
        );
    }

    public function testEmailActionQueuesValidRecipientsAndSkipsInvalid(): void
    {
        $error = auto_action_email(
            $this->connection,
            'contacts',
            1,
            $this->record(),
            ['recipients' => ['good@example.com', 'not-an-email'], 'subject' => 'subject'],
            42,
            'rule-1',
            null,
            'update'
        );

        $this->assertSame('email: invalid recipient (not-an-email)', $error);

        $rows = $this->fetch(
            'SELECT recipient, subject FROM ' . sys_table('automation_emails') . ' WHERE rule_id = $1',
            ['rule-1']
        );

        $this->assertSame([['recipient' => 'good@example.com', 'subject' => 'subject']], $rows);
    }

    public function testCreateRecordActionValidatesTargetAndFields(): void
    {
        $this->assertSame(
            'create_record: target_table is required',
            auto_action_create_record($this->connection, $this->record(), [], 42)
        );
        $this->assertSame(
            'create_record: unknown target_table __nope__',
            auto_action_create_record($this->connection, $this->record(), ['target_table' => '__nope__'], 42)
        );
        $this->assertSame(
            'create_record: no fields set',
            auto_action_create_record($this->connection, $this->record(), ['target_table' => 'contacts', 'set' => []], 42)
        );
    }

    public function testLogRunInsertsARow(): void
    {
        auto_log_run($this->connection, 'rule-1', 'Rule', 'contacts', 1, 'update', 'ok', null);

        $rows = $this->fetch(
            'SELECT status FROM ' . sys_table('automation_runs') . ' WHERE rule_id = $1',
            ['rule-1']
        );

        $this->assertSame([['status' => 'ok']], $rows);
    }
}
