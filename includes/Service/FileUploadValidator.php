<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace App\Service;

final class FileUploadValidator
{
    public static function validateMetadata(array $file, array $config): array
    {
        $maxBytes = ($config['max_file_size_mb'] ?? FILES_MAX_SIZE_MB) * 1024 * 1024;
        if ($file['size'] > $maxBytes) {
            return self::failure('File exceeds maximum size.', 413);
        }

        $originalName = $file['name'];
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        $allowedExtensions = array_intersect(
            $config['allowed_extensions'] ?? [],
            array_keys(FileValueHelpers::verifiableExtensionMap())
        );
        if (!in_array($extension, $allowedExtensions, true)) {
            return self::failure('Extension is not allowed.', 415);
        }

        $type = FileValueHelpers::detectType($extension);
        if (!in_array($type, $config['allowed_types'] ?? [], true)) {
            return self::failure('File type category is not allowed.', 415);
        }

        return [
            'valid'        => true,
            'originalName' => $originalName,
            'extension'    => $extension,
            'type'         => $type,
        ];
    }

    public static function validateMime(string $extension, string $mimeType): array
    {
        if (!FileValueHelpers::mimeMatchesExtension($extension, $mimeType)) {
            return self::failure('File content does not match its extension.', 415);
        }

        return ['valid' => true];
    }

    private static function failure(string $message, int $status): array
    {
        return [
            'valid'   => false,
            'message' => $message,
            'status'  => $status,
        ];
    }
}
