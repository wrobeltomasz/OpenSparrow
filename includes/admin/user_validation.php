<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

require_once __DIR__ . '/../user_validation.php';

function admin_user_contact_input(array $data): array
{
    foreach (['first_name', 'last_name', 'email', 'phone'] as $field) {
        if (isset($data[$field]) && !is_scalar($data[$field])) {
            return [[], 'Contact details must be text values.'];
        }
    }

    $first = trim((string)($data['first_name'] ?? ''));
    $last  = trim((string)($data['last_name'] ?? ''));
    $email = trim((string)($data['email'] ?? ''));
    $phone = trim((string)($data['phone'] ?? ''));

    if (mb_strlen($first) > 100 || mb_strlen($last) > 100) {
        return [[], 'First name and last name must be at most 100 characters.'];
    }
    if (mb_strlen($email) > 255) {
        return [[], 'Email must be at most 255 characters.'];
    }
    if (mb_strlen($phone) > 32) {
        return [[], 'Phone must be at most 32 characters.'];
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return [[], 'Invalid email address.'];
    }

    return [[
        $first !== '' ? $first : null,
        $last  !== '' ? $last  : null,
        $email !== '' ? $email : null,
        $phone !== '' ? $phone : null,
    ], null];
}

function admin_user_custom_value_error(string $value, array $definition): ?string
{
    $label = $definition['label'];

    switch ($definition['type']) {
        case 'email':
            if (mb_strlen($value) > 255 || !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                return 'Invalid email address for ' . $label . '.';
            }
            return null;
        case 'phone':
            if (mb_strlen($value) > 32) {
                return $label . ' must be at most 32 characters.';
            }
            return null;
        case 'number':
            if (mb_strlen($value) > 32 || preg_match('/^-?\d+(?:\.\d+)?$/', $value) !== 1) {
                return 'Invalid number for ' . $label . '.';
            }
            return null;
        case 'date':
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
                return 'Invalid date for ' . $label . '. Use YYYY-MM-DD.';
            }
            [$year, $month, $day] = array_map('intval', explode('-', $value));
            if (!checkdate($month, $day, $year)) {
                return 'Invalid date for ' . $label . '.';
            }
            return null;
        default:
            if (mb_strlen($value) > 255) {
                return $label . ' must be at most 255 characters.';
            }
            return null;
    }
}

function admin_user_custom_values_input(array $data, array $definitions): array
{
    if (!array_key_exists('custom_fields', $data)) {
        return [[], null];
    }
    $submitted = $data['custom_fields'];
    if (!is_array($submitted)) {
        return [[], 'Custom fields must be a JSON object.'];
    }

    $definedKeys = [];
    foreach ($definitions as $definition) {
        $definedKeys[$definition['key']] = true;
    }
    foreach ($submitted as $key => $value) {
        if (!is_string($key) || !isset($definedKeys[$key])) {
            return [[], 'Unknown custom field: ' . $key];
        }
    }

    $values = [];
    foreach ($definitions as $definition) {
        $key = $definition['key'];
        if (!array_key_exists($key, $submitted)) {
            continue;
        }
        $raw = $submitted[$key];
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            continue;
        }
        if (!is_scalar($raw)) {
            return [[], 'Custom field values must be text.'];
        }
        $value = trim((string)$raw);
        if ($value === '') {
            continue;
        }
        $error = admin_user_custom_value_error($value, $definition);
        if ($error !== null) {
            return [[], $error];
        }
        $values[$key] = $value;
    }

    return [$values, null];
}
