<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Security;

use PHPUnit\Framework\TestCase;

final class CronNotificationsLeakTest extends TestCase
{
    public function testCriticalErrorIsPersistedAsGenericMessage(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../includes/cron_notifications.php');

        $this->assertStringContainsString(
            "['Critical error — check server error log.', \$logId]",
            $source
        );
        $this->assertStringNotContainsString(
            "[substr(\$exception->getMessage(), 0, 2000), \$logId]",
            $source
        );
        $this->assertStringContainsString(
            "error_log('[cron_notifications] critical error: ' . \$exception->getMessage())",
            $source
        );
    }
}
