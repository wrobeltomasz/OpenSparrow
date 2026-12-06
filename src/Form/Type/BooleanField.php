<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace App\Form\Type;

use App\Domain\Schema\ColumnConfig;
use App\Form\BoundValue;
use App\Form\FieldTypeInterface;
use App\Form\RenderContext;

final class BooleanField implements FieldTypeInterface
{
    #[\Override]
    public function supports(ColumnConfig $column, bool $hasForeignKey): bool
    {
        return $column->isBool();
    }

    #[\Override]
    public function bind(string $columnName, array $postData): BoundValue
    {
        $value = isset($postData[$columnName]) ? 'true' : 'false';
        return new BoundValue($value, 'boolean');
    }

    #[\Override]
    public function render(ColumnConfig $column, mixed $currentValue, RenderContext $context): string
    {
        $value    = $context->isPrefilled($column->name)
            ? $context->prefilledValue($column->name)
            : (string)($currentValue ?? '');
        $truthy = ['t', 'true', '1', 'on'];
        $checked = (in_array(strtolower($value), $truthy, true) || $currentValue === true) ? 'checked' : '';
        $locked  = $context->isLocked($column->name);
        $name    = htmlspecialchars($column->name, ENT_QUOTES, 'UTF-8');

        $html = '<input type="checkbox" id="field-' . rawurlencode($column->name) . '"'
              . ($locked ? '' : ' name="' . $name . '"')
              . ($locked ? ' disabled' : '')
              . ' ' . $checked . ' />';

        if ($locked) {
            $html .= '<input type="hidden" name="' . $name . '" value="'
                   . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '" />';
        }
        return $html;
    }
}
