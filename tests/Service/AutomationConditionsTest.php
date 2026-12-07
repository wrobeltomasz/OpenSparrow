<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Service;

use PHPUnit\Framework\TestCase;

final class AutomationConditionsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/automations.php';
    }

    public function testCompareValuesOrdersNumerically(): void
    {
        $this->assertSame(1, auto_compare_values('10', '2'));
        $this->assertSame(-1, auto_compare_values('2', '10'));
        $this->assertSame(0, auto_compare_values('5', '5'));
    }

    public function testCompareValuesOrdersDatesChronologically(): void
    {
        $this->assertSame(-1, auto_compare_values('2026-01-01', '2026-02-01'));
        $this->assertSame(1, auto_compare_values('2026-02-01', '2026-01-01'));
    }

    public function testCompareValuesOrdersTextLexicographically(): void
    {
        $this->assertSame(-1, auto_compare_values('apple', 'banana'));
        $this->assertSame(1, auto_compare_values('banana', 'apple'));
        $this->assertSame(0, auto_compare_values('same', 'same'));
    }

    public function testCompareValuesReturnsNullForEmptyInputs(): void
    {
        $this->assertNull(auto_compare_values(null, 'x'));
        $this->assertNull(auto_compare_values('', 'x'));
        $this->assertNull(auto_compare_values('x', ''));
    }

    public function testConditionGroupsShortCircuitWithAndOr(): void
    {
        $record = ['status' => 'won'];

        $this->assertTrue(auto_check_conditions(
            ['type' => 'AND', 'rules' => [
                ['field' => 'status', 'operator' => '=', 'value' => 'won'],
                ['field' => 'status', 'operator' => 'is_not_empty', 'value' => ''],
            ]],
            $record
        ));
        $this->assertFalse(auto_check_conditions(
            ['type' => 'AND', 'rules' => [
                ['field' => 'status', 'operator' => '=', 'value' => 'won'],
                ['field' => 'status', 'operator' => '=', 'value' => 'lost'],
            ]],
            $record
        ));
        $this->assertTrue(auto_check_conditions(
            ['type' => 'OR', 'rules' => [
                ['field' => 'status', 'operator' => '=', 'value' => 'lost'],
                ['field' => 'status', 'operator' => '=', 'value' => 'won'],
            ]],
            $record
        ));
    }

    public function testNestedConditionGroupsAreEvaluated(): void
    {
        $record = ['status' => 'won', 'amount' => '100'];

        $this->assertTrue(auto_check_conditions(
            ['type' => 'AND', 'rules' => [
                ['type' => 'OR', 'rules' => [
                    ['field' => 'status', 'operator' => '=', 'value' => 'won'],
                    ['field' => 'status', 'operator' => '=', 'value' => 'closed'],
                ]],
                ['field' => 'amount', 'operator' => '>', 'value' => '50'],
            ]],
            $record
        ));
    }

    public function testEmptyConditionsAreAlwaysTrue(): void
    {
        $this->assertTrue(auto_check_conditions(['type' => 'AND', 'rules' => []], []));
        $this->assertTrue(auto_eval_condition([], []));
    }

    public function testChangedConditionsCompareOldRecord(): void
    {
        $record = ['status' => 'won'];
        $old = ['status' => 'lead'];

        $this->assertTrue(auto_eval_condition(
            ['field' => 'status', 'operator' => 'changed', 'value' => ''],
            $record,
            $old
        ));
        $this->assertTrue(auto_eval_condition(
            ['field' => 'status', 'operator' => 'changed_from', 'value' => 'lead'],
            $record,
            $old
        ));
        $this->assertTrue(auto_eval_condition(
            ['field' => 'status', 'operator' => 'changed_to', 'value' => 'won'],
            $record,
            $old
        ));
        $this->assertFalse(auto_eval_condition(
            ['field' => 'status', 'operator' => 'not_changed', 'value' => ''],
            $record,
            $old
        ));
    }
}
