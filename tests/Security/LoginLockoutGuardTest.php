<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Security;

use PHPUnit\Framework\TestCase;

final class LoginLockoutGuardTest extends TestCase
{
    private const LOGIN = __DIR__ . '/../../public/login.php';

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

    public function testUsernameLockoutIsScopedPerIp(): void
    {
        $source = self::code(self::LOGIN);

        $this->assertSame(
            2,
            substr_count($source, 'WHERE username = \$2'),
            'public/login.php must keep exactly two username lockout lookups.'
        );

        $this->assertSame(
            2,
            substr_count($source, 'AND ip_hash = \$1'),
            'Both username lockout lookups must be scoped by ip_hash so a single '
            . 'attacker IP cannot lock the account for every other IP.'
        );

        $this->assertSame(
            2,
            substr_count($source, 'WHERE ip_hash = \$1'),
            'public/login.php must keep the per-IP lockout lookups unchanged.'
        );
    }

    public function testLockoutMessageStaysGeneric(): void
    {
        $source = self::code(self::LOGIN);

        $this->assertSame(
            2,
            substr_count($source, 'Too many failed attempts'),
            'The lockout message must stay generic for both thresholds so it never '
            . 'leaks which threshold (IP or username) triggered the block.'
        );
    }

    public function testIpKeepsBurstAndUsernameDropsIt(): void
    {
        $source = self::code(self::LOGIN);

        $this->assertStringContainsString(
            '$isLockedOut($row[\'newest_ip\'] ?? null, $row[\'nth_ip\'] ?? null, true)',
            $source,
            'The per-IP lockout must keep the burst-window requirement to avoid '
            . 'locking out shared (NAT/CGNAT) addresses on sustained traffic.'
        );

        $this->assertStringContainsString(
            '$isLockedOut($row[\'newest_username\'] ?? null, $row[\'nth_username\'] ?? null, false)',
            $source,
            'The per-username lockout must drop the burst-window requirement so a '
            . 'slow attack on a single account is still blocked.'
        );
    }

    public function testAttemptEpochsUseTheSessionTimezone(): void
    {
        $source = self::code(self::LOGIN);

        $this->assertSame(
            4,
            substr_count($source, "attempted_at AT TIME ZONE current_setting('TimeZone')"),
            'Every attempted_at epoch must be extracted after AT TIME ZONE so the '
            . 'naive timestamp is interpreted in the session timezone, not as UTC.'
        );

        $this->assertSame(
            1,
            substr_count($source, 'EXTRACT(EPOCH FROM now())'),
            'now() is a timestamptz and must keep its plain UTC epoch extraction.'
        );
    }
}
