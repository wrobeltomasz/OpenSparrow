<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Security;

use PHPUnit\Framework\TestCase;

final class WorkflowProcedureLeakTest extends TestCase
{
    private const MODULE = __DIR__ . '/../../includes/frontapi/workflow_procedure.php';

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

    public function testProcedureErrorIsLoggedNotServedToTheClient(): void
    {
        $source = self::code(self::MODULE);

        $this->assertSame(
            0,
            preg_match('/throw\s+new\s+[A-Za-z]+Exception\([^;]*\$sqlError/s', $source),
            'includes/frontapi/workflow_procedure.php must never embed the raw database '
            . 'error message ($sqlError) in a thrown exception — the message reaches the '
            . 'client through the JSON error body. Log the detail and throw a generic message.'
        );
        $this->assertStringContainsString(
            'error_log(',
            $source,
            'includes/frontapi/workflow_procedure.php must keep the raw error in error_log.'
        );
        $this->assertStringContainsString(
            'Check the server error log for details.',
            $source,
            'includes/frontapi/workflow_procedure.php must answer the client with a generic message.'
        );
    }
}
