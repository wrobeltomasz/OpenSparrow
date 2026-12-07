<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Admin;

use PHPUnit\Framework\TestCase;

final class AdminApiContextTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../../includes/admin/context.php';
        require_once __DIR__ . '/../../includes/admin/procedures.php';
        require_once __DIR__ . '/../../includes/admin/health.php';
        require_once __DIR__ . '/../../includes/admin/dashboard.php';
        require_once __DIR__ . '/../../includes/admin/overview.php';
        require_once __DIR__ . '/../../includes/admin/sharing.php';
        require_once __DIR__ . '/../../includes/admin/api.php';
        require_once __DIR__ . '/../../includes/admin/migrations.php';
        require_once __DIR__ . '/../../includes/admin/m2m.php';
        require_once __DIR__ . '/../../includes/admin/cron.php';
        require_once __DIR__ . '/../../includes/admin/anonymization.php';
        require_once __DIR__ . '/../../includes/admin/automation_emails.php';
        require_once __DIR__ . '/../../includes/admin/automations.php';
        require_once __DIR__ . '/../../includes/admin/backup.php';
        require_once __DIR__ . '/../../includes/admin/clickstats.php';
        require_once __DIR__ . '/../../includes/admin/etl.php';
        require_once __DIR__ . '/../../includes/admin/etl_flow.php';
        require_once __DIR__ . '/../../includes/admin/performance.php';
        require_once __DIR__ . '/../../includes/admin/rag.php';
        require_once __DIR__ . '/../../includes/admin/schema.php';
        require_once __DIR__ . '/../../includes/admin/settings.php';
        require_once __DIR__ . '/../../includes/admin/sql_editor.php';
        require_once __DIR__ . '/../../includes/admin/users.php';
        require_once __DIR__ . '/../../includes/admin/config_files.php';
    }

    public function testContextExposesRequestValues(): void
    {
        $context = new \AdminApiContext('list_procedures', 'schema', true);

        $this->assertSame('list_procedures', $context->action);
        $this->assertSame('schema', $context->file);
        $this->assertTrue($context->isDemoMode);
    }

    public function testProceduresHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_procedures(new \AdminApiContext('overview', '', false));
    }

    public function testHealthHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_health(new \AdminApiContext('overview', '', false));
    }

    public function testDashboardHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_dashboard(new \AdminApiContext('overview', '', false));
    }

    public function testOverviewHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_overview(new \AdminApiContext('health', '', false));
    }

    public function testSharingHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_sharing(new \AdminApiContext('overview', '', false));
    }

    public function testApiHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_api(new \AdminApiContext('overview', '', false));
    }

    public function testMigrationsHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_migrations(new \AdminApiContext('overview', '', false));
    }

    public function testM2mHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_m2m(new \AdminApiContext('overview', '', false));
    }

    public function testCronHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_cron(new \AdminApiContext('overview', '', false));
    }

    public function testAnonymizationHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_anonymization(new \AdminApiContext('overview', '', false));
    }

    public function testAutomationEmailsHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_automation_emails(new \AdminApiContext('overview', '', false));
    }

    public function testAutomationsHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_automations(new \AdminApiContext('overview', '', false));
    }

    public function testBackupHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_backup(new \AdminApiContext('overview', '', false));
    }

    public function testClickstatsHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_clickstats(new \AdminApiContext('overview', '', false));
    }

    public function testEtlHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_etl(new \AdminApiContext('overview', '', false));
    }

    public function testEtlFlowHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_etl_flow(new \AdminApiContext('overview', '', false));
    }

    public function testPerformanceHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_performance(new \AdminApiContext('overview', '', false));
    }

    public function testRagHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_rag(new \AdminApiContext('overview', '', false));
    }

    public function testSchemaHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_schema(new \AdminApiContext('overview', '', false));
    }

    public function testSettingsHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_settings(new \AdminApiContext('overview', '', false));
    }

    public function testSqlEditorHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_sql_editor(new \AdminApiContext('overview', '', false));
    }

    public function testUsersHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_users(new \AdminApiContext('overview', '', false));
    }

    public function testConfigFilesHandlerIgnoresAnotherAction(): void
    {
        $this->expectOutputString('');

        admin_config_files(new \AdminApiContext('overview', '', false));
    }
}
