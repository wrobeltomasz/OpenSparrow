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

final class EnumField implements FieldTypeInterface
{
    #[\Override]
    public function supports(ColumnConfig $column, bool $hasForeignKey): bool
    {
        return $column->isEnum();
    }

    #[\Override]
    public function bind(string $columnName, array $postData): BoundValue
    {
        $value = $postData[$columnName] ?? null;
        if ($value === '' || $value === null) {
            $value = null;
        }
        return new BoundValue($value);
    }

    #[\Override]
    public function render(ColumnConfig $column, mixed $currentValue, RenderContext $context): string
    {
        $value     = $context->isPrefilled($column->name)
            ? $context->prefilledValue($column->name)
            : (string)($currentValue ?? '');
        $locked  = $context->isLocked($column->name);
        $name    = htmlspecialchars($column->name, ENT_QUOTES, 'UTF-8');
        $requiredAttribute = ($column->notNull && !$locked) ? 'required' : '';

        if ($locked) {
            $color             = $column->enumColors[$value] ?? null;
            $backgroundStyle   = $color
                ? 'background:' . htmlspecialchars($color, ENT_QUOTES, 'UTF-8') . ';'
                : 'background:#e2e8f0;';
            $textColor        = $color ? $this->readableTextColor($color) : '#333';
            $display = $value !== '' ? htmlspecialchars($value, ENT_QUOTES, 'UTF-8') : '&mdash;';
            $html    = '<span class="enum-badge" style="' . $backgroundStyle . 'color:' . $textColor . ';">'
                . $display . '</span>';
            $html   .= '<input type="hidden" name="' . $name . '" value="'
                     . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '" />';
            return $html;
        }

        $colorsJson = htmlspecialchars((string)json_encode($column->enumColors), ENT_QUOTES, 'UTF-8');
        $initialBackground = $column->enumColors[$value] ?? '';
        $initialStyle = $initialBackground
            ? 'background:' . htmlspecialchars($initialBackground, ENT_QUOTES, 'UTF-8') . ';'
                . 'color:' . $this->readableTextColor($initialBackground) . ';'
            : '';

        $html  = '<select id="field-' . rawurlencode($column->name) . '" name="' . $name . '" '
            . $requiredAttribute
            . ' data-enum-colors="' . $colorsJson . '" style="' . $initialStyle . '">';
        $html .= '<option value="">-- Select --</option>';
        foreach ($column->options as $option) {
            $optionValue   = (string)$option;
            $selected = $value === $optionValue ? 'selected' : '';
            $optionBackground = $column->enumColors[$optionValue] ?? '';
            $optionStyle = $optionBackground
                ? ' style="background:' . htmlspecialchars($optionBackground, ENT_QUOTES, 'UTF-8') . ';'
                    . 'color:' . $this->readableTextColor($optionBackground) . ';"'
                : '';
            $html    .= '<option value="' . htmlspecialchars($optionValue, ENT_QUOTES, 'UTF-8') . '"'
                      . $optionStyle . ' ' . $selected . '>'
                      . htmlspecialchars($optionValue, ENT_QUOTES, 'UTF-8')
                      . '</option>';
        }
        $html .= '</select>';
        return $html;
    }

    private function readableTextColor(string $color): string
    {
        $hexColor = ltrim($color, '#');
        if (strlen($hexColor) === 3) {
            $hexColor = $hexColor[0] . $hexColor[0] . $hexColor[1] . $hexColor[1] . $hexColor[2] . $hexColor[2];
        }
        if (strlen($hexColor) !== 6 || !ctype_xdigit($hexColor)) {
            return '#333';
        }
        $brightness = (hexdec(substr($hexColor, 0, 2)) * 299
                     + hexdec(substr($hexColor, 2, 2)) * 587
                     + hexdec(substr($hexColor, 4, 2)) * 114) / 1000;
        return $brightness > 128 ? '#333' : '#fff';
    }
}
