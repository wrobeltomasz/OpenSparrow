<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Security;

use PHPUnit\Framework\TestCase;

final class SetupApiCsrfGuardTest extends TestCase
{
    private const SETUP_API = __DIR__ . '/../../public/setup_api.php';

    private const SETUP_PAGE = __DIR__ . '/../../public/setup.php';

    private const SETUP_JS = __DIR__ . '/../../public/assets/js/setup.js';

    private static function code(string $path): string
    {
        $output = '';
        foreach (token_get_all((string) file_get_contents($path)) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $output .= $token[1];
                continue;
            }
            $output .= $token;
        }
        return $output;
    }

    public function testSetupApiRequiresTheSessionCsrfTokenForPosts(): void
    {
        $source = self::code(self::SETUP_API);

        $this->assertStringContainsString(
            'start_session(',
            $source,
            'public/setup_api.php must start the guest session so the wizard CSRF token is readable.'
        );
        $this->assertStringContainsString(
            'os_require_csrf',
            $source,
            'public/setup_api.php must verify the shared CSRF token before running any setup action.'
        );
    }

    public function testSetupApiCsrfGateRunsBeforeAnyDatabaseConnection(): void
    {
        $source = self::code(self::SETUP_API);

        $csrfOffset = strpos($source, 'os_require_csrf');
        $this->assertNotFalse($csrfOffset, 'public/setup_api.php has no CSRF gate at all.');

        $connectOffset = strpos($source, 'pg_connect(');
        $this->assertNotFalse($connectOffset, 'public/setup_api.php never connects to PostgreSQL.');

        $this->assertLessThan(
            $connectOffset,
            $csrfOffset,
            'public/setup_api.php opens a database connection before checking the CSRF token.'
        );
    }

    public function testSetupPageIssuesTheToken(): void
    {
        $source = self::code(self::SETUP_PAGE);

        $this->assertStringContainsString(
            'os_ensure_csrf_token(',
            $source,
            'public/setup.php must ensure the session CSRF token exists.'
        );
        $this->assertStringContainsString(
            'name="csrf-token"',
            $source,
            'public/setup.php must publish the CSRF token for setup.js.'
        );
    }

    public function testSetupScriptSendsTheTokenWithEveryPost(): void
    {
        $source = (string) file_get_contents(self::SETUP_JS);

        $this->assertStringContainsString(
            'meta[name="csrf-token"]',
            $source,
            'public/assets/js/setup.js must read the CSRF token from the wizard page.'
        );
        $this->assertSame(
            2,
            substr_count($source, 'csrf_token: csrfToken'),
            'public/assets/js/setup.js must send csrf_token in both setup_api.php POST bodies.'
        );
    }
}
