<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

function user_username_input(mixed $value): array
{
    if (!is_string($value)) {
        return ['', 'Username must be a text value.'];
    }

    $username = trim($value);
    if (preg_match('/^[a-zA-Z0-9_.-]{3,50}$/', $username) !== 1) {
        return ['', 'Username must be 3-50 characters and contain only letters, numbers, dots, dashes or underscores.'];
    }

    return [$username, null];
}
