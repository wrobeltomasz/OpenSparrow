<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Security;

use PHPUnit\Framework\TestCase;

final class ReThrowLeakGuardTest extends TestCase
{
    private const FILES = [
        'src/Persistence/PgConnection.php',
        'includes/config_store.php',
        'includes/etl_engine.php',
    ];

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

    public function testNoThrowEmbedsDriverErrorText(): void
    {
        foreach (self::FILES as $file) {
            $source = self::code(__DIR__ . '/../../' . $file);
            $path = realpath(__DIR__ . '/../../' . $file) ?: $file;

            $this->assertSame(
                0,
                preg_match('/throw\s+new\s+[^;]*pg_last_error[^;]*;/', $source),
                $file . ' must never embed pg_last_error() text in a thrown message — a throw '
                . 'site does not know its sink. Log the detail via error_log and throw a '
                . 'generic message instead.'
            );
            $this->assertStringContainsString(
                'error_log(',
                $source,
                $file . ' must log the raw driver error via error_log.'
            );
            $this->assertStringContainsString(
                'pg_last_error(',
                $source,
                $path . ' must still capture pg_last_error somewhere, otherwise this guard '
                . 'passes vacuously.'
            );
        }
    }
}
