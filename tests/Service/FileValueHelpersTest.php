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

    public function testTagsAreTrimmedDeduplicatedAndCapped(): void
    {
        $this->assertNull(FileValueHelpers::tagsToPgArray('  '));
        $this->assertSame('{"alpha","beta"}', FileValueHelpers::tagsToPgArray(' alpha , beta '));
    }

    public function testGeneratedUuidHasTheExpectedShape(): void
    {
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            FileValueHelpers::generateUuid()
        );
    }
}
