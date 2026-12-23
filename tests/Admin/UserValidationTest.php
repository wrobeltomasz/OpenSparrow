<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Admin;

use PHPUnit\Framework\TestCase;

final class UserValidationTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/admin/helpers.php';
        $action = '__test__';
        require_once __DIR__ . '/../../includes/admin/users.php';
    }

    public function testUsernameInputMatchesLoginRules(): void
    {
        $this->assertSame(['valid.user-1_test', null], user_username_input(' valid.user-1_test '));
        $this->assertSame(['abc', null], user_username_input('abc'));
        $this->assertNotNull(user_username_input('ab')[1]);
        $this->assertNotNull(user_username_input(str_repeat('a', 51))[1]);
        $this->assertNotNull(user_username_input('invalid name')[1]);
        $this->assertSame('Username must be a text value.', user_username_input(['admin'])[1]);
    }

    public function testContactInputTrimsValuesAndNormalizesEmptyStrings(): void
    {
        [$values, $error] = admin_user_contact_input([
            'first_name' => ' Anna ',
            'last_name' => '',
            'email' => ' anna@example.com ',
            'phone' => '',
        ]);

        $this->assertSame(['Anna', null, 'anna@example.com', null], $values);
        $this->assertNull($error);
    }

    public function testContactInputRejectsInvalidValues(): void
    {
        $this->assertSame('Invalid email address.', admin_user_contact_input(['email' => 'bad'])[1]);
        $this->assertSame(
            'Contact details must be text values.',
            admin_user_contact_input(['first_name' => []])[1]
        );
    }

    public function testCustomValueValidationCoversEveryType(): void
    {
        $this->assertNull(admin_user_custom_value_error('12.50', ['label' => 'Amount', 'type' => 'number']));
        $this->assertNotNull(admin_user_custom_value_error('1,2', ['label' => 'Amount', 'type' => 'number']));
        $this->assertNull(admin_user_custom_value_error('2026-12-07', ['label' => 'Date', 'type' => 'date']));
        $this->assertNotNull(admin_user_custom_value_error('2026-02-30', ['label' => 'Date', 'type' => 'date']));
        $this->assertNotNull(admin_user_custom_value_error('bad', ['label' => 'Email', 'type' => 'email']));
        $this->assertNull(admin_user_custom_value_error('123', ['label' => 'Phone', 'type' => 'phone']));
        $this->assertNull(admin_user_custom_value_error('Text', ['label' => 'Field', 'type' => 'text']));
    }

    public function testCustomValuesAreTrimmedAndUnknownKeysRejected(): void
    {
        $definitions = [
            ['key' => 'amount', 'label' => 'Amount', 'type' => 'number'],
            ['key' => 'note', 'label' => 'Note', 'type' => 'text'],
        ];

        $this->assertSame(
            [['amount' => '12.5'], null],
            admin_user_custom_values_input([
                'custom_fields' => ['amount' => ' 12.5 ', 'note' => ''],
            ], $definitions)
        );
        $this->assertSame(
            'Unknown custom field: unknown',
            admin_user_custom_values_input(['custom_fields' => ['unknown' => 'x']], $definitions)[1]
        );
        $this->assertSame([[], null], admin_user_custom_values_input([], $definitions));
    }
}
