<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Service;

use App\Service\ApiConfigValidator;
use App\Service\BooleanCoercer;
use App\Service\SharedLinkValidator;
use PHPUnit\Framework\TestCase;

final class BooleanCoercionTest extends TestCase
{
    public function testExistingImplementationsShareTheirContract(): void
    {
        $cases = [
            [true, false, true],
            [false, true, false],
            [1, false, true],
            [0, true, false],
            [2, true, false],
            [1.0, true, false],
            ['1', false, true],
            [' TRUE ', false, true],
            ['yes', false, true],
            ['on', false, true],
            ['off', true, false],
            ['garbage', true, false],
            [null, true, true],
            [null, false, false],
            [[], true, true],
        ];

        foreach ($cases as $index => [$value, $default, $expected]) {
            $label = 'Case ' . $index;
            $this->assertSame($expected, BooleanCoercer::coerce($value, $default), $label);
            $this->assertSame($expected, ApiConfigValidator::coerceBool($value, $default), $label);
            $this->assertSame($expected, SharedLinkValidator::coercBool($value, $default), $label);
        }
    }
}
