<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace App\Service;

final class FileValueHelpers
{
    public static function verifiableExtensionMap(): array
    {
        $octet = 'application/octet-stream';
        return [
            'jpg'  => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png'  => ['image/png'],
            'gif'  => ['image/gif'],
            'webp' => ['image/webp'],
            'pdf'  => ['application/pdf'],
            'doc'  => ['application/msword', $octet],
            'docx' => [
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/zip',
                $octet,
            ],
            'odt'  => ['application/vnd.oasis.opendocument.text', 'application/zip', $octet],
            'rtf'  => ['application/rtf', 'text/rtf', 'text/plain'],
            'xls'  => ['application/vnd.ms-excel', $octet],
            'xlsx' => [
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/zip',
                $octet,
            ],
            'ods'  => ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip', $octet],
            'csv'  => ['text/csv', 'text/plain', $octet],
            'zip'  => ['application/zip', $octet],
            'tar'  => ['application/x-tar', $octet],
            'gz'   => ['application/gzip', 'application/x-gzip', $octet],
        ];
    }

    public static function mimeMatchesExtension(string $extension, string $mime): bool
    {
        $mime = strtolower(trim($mime));
        $map  = self::verifiableExtensionMap();
        if (!isset($map[$extension])) {
            return false;
        }
        return in_array($mime, $map[$extension], true);
    }

    public static function uploadErrorMessage(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE =>
                'File is too large (exceeds the server upload limit).',
            UPLOAD_ERR_PARTIAL   => 'File was only partially uploaded — please retry.',
            UPLOAD_ERR_NO_FILE   => 'No file was uploaded.',
            UPLOAD_ERR_NO_TMP_DIR =>
                'Server temporary directory is missing or misconfigured '
                . '(set upload_tmp_dir to a writable path in .user.ini / the hosting panel).',
            UPLOAD_ERR_CANT_WRITE => 'Server could not write the uploaded file to disk (check temp dir permissions).',
            UPLOAD_ERR_EXTENSION  => 'A PHP extension blocked the upload.',
            default               => 'Upload failed (PHP error code ' . $code . ').',
        };
    }

    public static function detectType(string $extension): string
    {
        $map = [
            'image'       => ['jpg', 'jpeg', 'png', 'gif', 'webp'],
            'pdf'         => ['pdf'],
            'doc'         => ['doc', 'docx', 'odt', 'rtf'],
            'spreadsheet' => ['xls', 'xlsx', 'ods', 'csv'],
            'archive'     => ['zip', 'tar', 'gz'],
        ];
        foreach ($map as $type => $extensions) {
            if (in_array($extension, $extensions, true)) {
                return $type;
            }
        }
        return 'other';
    }

    public static function textListToPgArray(array $names): string
    {
        return '{' . implode(',', array_map(
            static fn(string $name): string => '"' . str_replace(['\\', '"'], ['\\\\', '\"'], $name) . '"',
            array_map('strval', $names)
        )) . '}';
    }

    public static function tagsToPgArray(string $tagsInput): ?string
    {
        $tagsInput = mb_substr(trim($tagsInput), 0, 500);
        if ($tagsInput === '') {
            return null;
        }
        $tagsList = array_slice(
            array_values(array_filter(array_map('trim', explode(',', $tagsInput)), fn($tag) => $tag !== '')),
            0,
            20
        );
        if (count($tagsList) === 0) {
            return null;
        }
        return '{' . implode(',', array_map(
            fn($tag) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $tag) . '"',
            $tagsList
        )) . '}';
    }

    public static function generateUuid(): string
    {
        $data    = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
