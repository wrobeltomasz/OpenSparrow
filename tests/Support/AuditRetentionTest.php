<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AuditRetentionTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/audit_retention.php';
    }

    protected function tearDown(): void
    {
        config_cache('settings', null, true);
    }

    public function testAcceptsWholeDayCounts(): void
    {
        $this->assertSame(30, audit_retention_days(30));
        $this->assertSame(30, audit_retention_days('30'));
        $this->assertSame(1, audit_retention_days(1));
        $this->assertSame(AUDIT_RETENTION_MAX_DAYS, audit_retention_days(AUDIT_RETENTION_MAX_DAYS));
    }

    public function testZeroMeansKeepForever(): void
    {
        $this->assertSame(AUDIT_RETENTION_FOREVER, audit_retention_days(0));
        $this->assertSame(AUDIT_RETENTION_FOREVER, audit_retention_days('0'));
    }

    public static function unusableWindows(): array
    {
        require_once __DIR__ . '/../../includes/audit_retention.php';

        return [
            'absent'        => [null],
            'negative'      => [-5],
            'not a number'  => ['abc'],
            'number + text' => ['90 dni'],
            'true'          => [true],
            'array'         => [[90]],
            'fractional'    => [3.5],
            'over the cap'  => [AUDIT_RETENTION_MAX_DAYS + 1],
        ];
    }

    #[DataProvider('unusableWindows')]
    public function testUnusableWindowFallsBackToForever(mixed $rawDays): void
    {
        $this->assertSame(AUDIT_RETENTION_FOREVER, audit_retention_days($rawDays));
    }

    public function testSettingsDefaultToForeverWhenUnset(): void
    {
        config_cache('settings', ['value' => [], 'version' => 1], true);

        $this->assertSame(
            [
                'audit_log_retention_days' => AUDIT_RETENTION_FOREVER,
                'record_snapshot_retention_days' => AUDIT_RETENTION_FOREVER,
            ],
            audit_retention_settings()
        );
    }

    public function testStoredSettingsAreReportedAsSaved(): void
    {
        config_cache('settings', [
            'value'   => ['audit_log_retention_days' => 365, 'record_snapshot_retention_days' => 30],
            'version' => 2,
        ], true);

        $this->assertSame(
            ['audit_log_retention_days' => 365, 'record_snapshot_retention_days' => 30],
            audit_retention_settings()
        );
    }
}
