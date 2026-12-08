<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Integration;

use App\Service\RecordOwnershipService;

final class RecordOwnershipServiceTest extends DatabaseTestCase
{
    private string $table;

    private const ADMIN_USER = 1;

    private const OWNER_USER = 2;

    private const OTHER_USER = 3;

    protected function setUp(): void
    {
        parent::setUp();
        $this->table = 'ow_test_' . bin2hex(random_bytes(6));
    }

    private function service(): RecordOwnershipService
    {
        return new RecordOwnershipService($this->connection);
    }

    public function testUnrestrictedTableIsAlwaysAccessible(): void
    {
        $this->assertTrue($this->service()->canAccess([], $this->table, 1, self::OTHER_USER));
    }

    public function testAdminBypassesOwnerRestriction(): void
    {
        $service = $this->service();
        $service->assign($this->table, 1, self::OWNER_USER, self::ADMIN_USER);

        $this->assertTrue($service->canAccess(
            ['owner_restricted' => true],
            $this->table,
            1,
            self::OTHER_USER,
            'admin'
        ));
    }

    public function testUnownedRestrictedRecordIsAccessible(): void
    {
        $this->assertTrue($this->service()->canAccess(
            ['owner_restricted' => true],
            $this->table,
            1,
            self::OTHER_USER
        ));
    }

    public function testOwnerCanAccessTheirRecordButOthersCannot(): void
    {
        $service = $this->service();
        $service->assign($this->table, 1, self::OWNER_USER, self::ADMIN_USER);

        $this->assertTrue($service->canAccess(['owner_restricted' => true], $this->table, 1, self::OWNER_USER));
        $this->assertFalse($service->canAccess(['owner_restricted' => true], $this->table, 1, self::OTHER_USER));
    }

    public function testAssignClosesThePreviousCurrentRow(): void
    {
        $service = $this->service();
        $service->assign($this->table, 1, self::OWNER_USER, self::ADMIN_USER);
        $service->assign($this->table, 1, self::OTHER_USER, self::ADMIN_USER);

        $this->assertSame(self::OTHER_USER, $service->ownerId($this->table, 1));

        $result = pg_query_params(
            $this->connection,
            'SELECT COUNT(*) AS total FROM ' . sys_table('record_owners')
            . ' WHERE table_name = $1 AND record_id = $2 AND is_current = true',
            [$this->table, 1]
        );
        $this->assertSame('1', pg_fetch_result($result, 0, 'total'));
    }

    public function testOwnerIdReturnsNullWithoutACurrentRow(): void
    {
        $this->assertNull($this->service()->ownerId($this->table, 1));
    }

    public function testFilterVisibleIdsReturnsUnfilteredForUnrestrictedTable(): void
    {
        $this->assertSame(
            [3, 1, 2],
            $this->service()->filterVisibleIds([], $this->table, [3, 1, 2, 1], self::OWNER_USER)
        );
    }

    public function testFilterVisibleIdsBlocksOtherOwnersButKeepsUnowned(): void
    {
        $service = $this->service();
        $service->assign($this->table, 1, self::OWNER_USER, self::ADMIN_USER);
        $service->assign($this->table, 2, self::OTHER_USER, self::ADMIN_USER);
        $service->assign($this->table, 3, self::OWNER_USER, self::ADMIN_USER);

        $visible = $service->filterVisibleIds(
            ['owner_restricted' => true],
            $this->table,
            [1, 2, 3, 4],
            self::OWNER_USER
        );

        $this->assertSame([1, 3, 4], $visible);
    }
}
