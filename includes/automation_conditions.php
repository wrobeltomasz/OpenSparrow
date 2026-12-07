<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

function auto_check_conditions(array $group, array $record, ?array $oldRecord = null): bool
{
    $type  = strtoupper((string) ($group['type'] ?? 'AND'));
    $items = $group['rules'] ?? [];

    if (empty($items)) {
        return true;
    }

    foreach ($items as $item) {
        $result = isset($item['type'], $item['rules'])
            ? auto_check_conditions($item, $record, $oldRecord)
            : auto_eval_condition($item, $record, $oldRecord);

        if ($type === 'OR' && $result) {
            return true;
        }
        if ($type === 'AND' && !$result) {
            return false;
        }
    }

    return $type === 'AND';
}

function auto_compare_values(?string $recordValue, string $value): ?int
{
    if ($recordValue === null || $recordValue === '' || $value === '') {
        return null;
    }
    if (is_numeric($recordValue) && is_numeric($value)) {
        return (float) $recordValue <=> (float) $value;
    }
    $recordTimestamp = strtotime($recordValue);
    $valueTimestamp = strtotime($value);
    if ($recordTimestamp !== false && $valueTimestamp !== false) {
        return $recordTimestamp <=> $valueTimestamp;
    }
    return strcmp($recordValue, $value) <=> 0;
}

function auto_eval_condition(array $rule, array $record, ?array $oldRecord = null): bool
{
    $field = (string) ($rule['field'] ?? '');
    if ($field === '') {
        return true;
    }

    $operator     = (string) ($rule['operator'] ?? '=');
    $value  = (string) ($rule['value'] ?? '');

    $value  = preg_replace('/\{\{\s*today\s*\}\}/', date('Y-m-d'), $value) ?? $value;
    $recordValue = array_key_exists($field, $record) ? (string) ($record[$field] ?? '') : null;

    $oldValue = ($oldRecord !== null && array_key_exists($field, $oldRecord))
        ? (string) ($oldRecord[$field] ?? '')
        : null;

    return match ($operator) {
        '='            => $recordValue !== null && $recordValue === $value,
        '!='           => $recordValue !== null && $recordValue !== $value,
        'contains'     => $recordValue !== null && str_contains($recordValue, $value),
        'not_contains' => $recordValue !== null && !str_contains($recordValue, $value),
        'is_empty'     => $recordValue === null || $recordValue === '',
        'is_not_empty' => $recordValue !== null && $recordValue !== '',
        '>'            => auto_compare_values($recordValue, $value) === 1,
        '<'            => auto_compare_values($recordValue, $value) === -1,
        '>='           => in_array(auto_compare_values($recordValue, $value), [0, 1], true),
        '<='           => in_array(auto_compare_values($recordValue, $value), [0, -1], true),
        'changed'      => $recordValue !== $oldValue,
        'not_changed'  => $recordValue === $oldValue,
        'changed_from' => $oldValue !== null && $oldValue === $value && $recordValue !== $oldValue,
        'changed_to'   => $recordValue !== null && $recordValue === $value && $recordValue !== $oldValue,
        default        => false,
    };
}
