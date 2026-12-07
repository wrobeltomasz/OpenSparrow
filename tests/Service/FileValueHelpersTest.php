<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Service;

use App\Service\FileValueHelpers;
use PHPUnit\Framework\TestCase;

final class FileValueHelpersTest extends TestCase
{
    public function testKnownExtensionsMatchTheirMimeTypes(): void
    {
        $this->assertTrue(FileValueHelpers::mimeMatchesExtension('png', 'image/png'));
        $this->assertTrue(FileValueHelpers::mimeMatchesExtension('pdf', 'application/pdf'));
        $this->assertTrue(FileValueHelpers::mimeMatchesExtension('docx', 'application/zip'));
    }

    public function testUnknownMimeOrExtensionIsRejected(): void
    {
        $this->assertFalse(FileValueHelpers::mimeMatchesExtension('png', 'text/plain'));
        $this->assertFalse(FileValueHelpers::mimeMatchesExtension('exe', 'application/octet-stream'));
    }

    public function testTypeDetectionMapsExtensionsToCategories(): void
    {
        $this->assertSame('image', FileValueHelpers::detectType('webp'));
        $this->assertSame('spreadsheet', FileValueHelpers::detectType('xlsx'));
        $this->assertSame('archive', FileValueHelpers::detectType('gz'));
        $this->assertSame('other', FileValueHelpers::detectType('unknown'));
    }

    public function testUploadErrorsMapToDistinctMessages(): void
    {
        $this->assertStringContainsString(
            'temporary directory',
            FileValueHelpers::uploadErrorMessage(UPLOAD_ERR_NO_TMP_DIR)
        );
        $this->assertSame('No file was uploaded.', FileValueHelpers::uploadErrorMessage(UPLOAD_ERR_NO_FILE));
        $this->assertStringContainsString('PHP error code 99', FileValueHelpers::uploadErrorMessage(99));
    }

    public function testTextListEscapesQuotesAndBackslashes(): void
    {
        $this->assertSame('{"a","b"}', FileValueHelpers::textListToPgArray(['a', 'b']));
        $this->assertSame('{"a\\"b"}', FileValueHelpers::textListToPgArray(['a"b']));
    }

    public function testTagsAreTrimmedAndEscaped(): void
    {
        $this->assertNull(FileValueHelpers::tagsToPgArray('  '));
        $this->assertSame('{"alpha","beta"}', FileValueHelpers::tagsToPgArray(' alpha , beta '));
        $this->assertSame('{"a\\"b","c\\\\d"}', FileValueHelpers::tagsToPgArray('a"b, c\\d'));
    }

    public function testTagsAreNotDeduplicated(): void
    {
        $this->assertSame('{"alpha","alpha"}', FileValueHelpers::tagsToPgArray('alpha, alpha'));
    }

    public function testTagsCapAtTwentyEntries(): void
    {
        $names = [];
        for ($index = 1; $index <= 25; $index++) {
            $names[] = 'tag' . $index;
        }
        $result = FileValueHelpers::tagsToPgArray(implode(',', $names));

        $this->assertSame('{"' . implode('","', array_slice($names, 0, 20)) . '"}', $result);
    }

    public function testTagsInputIsCappedAtFiveHundredCharacters(): void
    {
        $long = str_repeat('a', 500) . ',tail';
        $result = FileValueHelpers::tagsToPgArray($long);

        $this->assertStringNotContainsString('tail', (string) $result);
    }

    public function testUploadErrorsMapEveryCode(): void
    {
        $this->assertStringContainsString('too large', FileValueHelpers::uploadErrorMessage(UPLOAD_ERR_INI_SIZE));
        $this->assertStringContainsString('too large', FileValueHelpers::uploadErrorMessage(UPLOAD_ERR_FORM_SIZE));
        $this->assertStringContainsString('partially', FileValueHelpers::uploadErrorMessage(UPLOAD_ERR_PARTIAL));
        $this->assertStringContainsString('could not write', FileValueHelpers::uploadErrorMessage(UPLOAD_ERR_CANT_WRITE));
        $this->assertStringContainsString('extension blocked', FileValueHelpers::uploadErrorMessage(UPLOAD_ERR_EXTENSION));
    }

    public function testGeneratedUuidHasTheExpectedShape(): void
    {
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            FileValueHelpers::generateUuid()
        );
    }
}
