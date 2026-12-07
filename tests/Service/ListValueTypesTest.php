<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Service;

use PHPUnit\Framework\TestCase;

final class ListValueTypesTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/frontapi/list.php';
    }

    public function testNumberTypeMatchesIntegersAndDecimals(): void
    {
        $this->assertTrue(column_type_matches_value('number', '42'));
        $this->assertTrue(column_type_matches_value('number', '-3.14'));
        $this->assertTrue(column_type_matches_value('integer', '0'));
        $this->assertTrue(column_type_matches_value('bigint', '123'));
        $this->assertTrue(column_type_matches_value('numeric(10,2)', '9.99'));
        $this->assertTrue(column_type_matches_value('float', '1.5'));
        $this->assertFalse(column_type_matches_value('number', 'abc'));
        $this->assertFalse(column_type_matches_value('number', '1.2.3'));
    }

    public function testBoolTypeMatchesOnlyBoolLiterals(): void
    {
        $this->assertTrue(column_type_matches_value('boolean', 'true'));
        $this->assertTrue(column_type_matches_value('boolean', 'FALSE'));
        $this->assertTrue(column_type_matches_value('boolean', '1'));
        $this->assertTrue(column_type_matches_value('boolean', '0'));
        $this->assertTrue(column_type_matches_value('boolean', 't'));
        $this->assertTrue(column_type_matches_value('boolean', 'f'));
        $this->assertFalse(column_type_matches_value('boolean', 'yes'));
    }

    public function testDateTypeValidatesCalendars(): void
    {
        $this->assertTrue(column_type_matches_value('date', '2026-01-31'));
        $this->assertFalse(column_type_matches_value('date', '2026-02-31'));
        $this->assertFalse(column_type_matches_value('date', '2026-13-01'));
    }

    public function testDatetimeTypeValidatesTimeComponents(): void
    {
        $this->assertTrue(column_type_matches_value('datetime', '2026-01-31 10:30:00'));
        $this->assertTrue(column_type_matches_value('timestamp', '2026-01-31T10:30'));
        $this->assertFalse(column_type_matches_value('datetime', '2026-01-31 25:00:00'));
        $this->assertFalse(column_type_matches_value('timestamp', '2026-01-31 10:61'));
    }

    public function testTextTypeAcceptsAnything(): void
    {
        $this->assertTrue(column_type_matches_value('text', 'anything'));
        $this->assertTrue(column_type_matches_value('character varying(255)', '42'));
        $this->assertTrue(column_type_matches_value('unknown-type', 'x'));
    }
}
