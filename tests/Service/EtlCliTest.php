<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Service;

use PHPUnit\Framework\TestCase;

final class EtlCliTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/etl_cli.php';
    }

    public function testParseArgsDefaultsToCronWithoutIdsOrDryRun(): void
    {
        $this->assertSame(
            ['triggered_by' => 'cron', 'only_id' => null, 'dry_run' => false],
            etl_cli_parse_args(['script.php'])
        );
    }

    public function testParseArgsRecognisesAdminAndOnlyId(): void
    {
        $this->assertSame(
            ['triggered_by' => 'admin', 'only_id' => 'job_1', 'dry_run' => false],
            etl_cli_parse_args(['script.php', 'admin', 'job_1'])
        );
    }

    public function testParseArgsTreatsDryAsNotAnId(): void
    {
        $this->assertSame(
            ['triggered_by' => 'admin', 'only_id' => null, 'dry_run' => true],
            etl_cli_parse_args(['script.php', 'admin', 'dry'])
        );
        $this->assertSame(
            ['triggered_by' => 'cron', 'only_id' => null, 'dry_run' => true],
            etl_cli_parse_args(['script.php', 'cron', 'anything', 'dry'])
        );
    }

    public function testModuleGateBlocksDisabledModuleForCron(): void
    {
        ob_start();
        $result = etl_cli_module_gate(false, 'daily', 'cron', 'etl');
        $output = (string) ob_get_clean();

        $this->assertSame(0, $result);
        $this->assertStringContainsString('[etl] Module is disabled. Exiting.', $output);
    }

    public function testModuleGateBlocksManualFrequencyForCron(): void
    {
        ob_start();
        $result = etl_cli_module_gate(true, 'manual', 'cron', 'etl_flow');
        $output = (string) ob_get_clean();

        $this->assertSame(0, $result);
        $this->assertStringContainsString('[etl_flow] Frequency set to manual', $output);
    }

    public function testModuleGateAllowsEnabledScheduledRun(): void
    {
        $this->assertNull(etl_cli_module_gate(true, 'daily', 'cron', 'etl'));
        $this->assertNull(etl_cli_module_gate(false, 'daily', 'admin', 'etl'));
    }
}
