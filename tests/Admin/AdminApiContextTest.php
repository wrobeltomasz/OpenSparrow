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
}
