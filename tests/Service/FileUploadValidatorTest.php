<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Service;

use App\Service\FileUploadValidator;
use PHPUnit\Framework\TestCase;

final class FileUploadValidatorTest extends TestCase
{
    public function testValidMetadataReturnsOriginalNameExtensionAndType(): void
    {
        $result = FileUploadValidator::validateMetadata(
            ['name' => 'Report.PNG', 'size' => 1024],
            $this->configuration()
        );

        $this->assertSame([
            'valid'        => true,
            'originalName' => 'Report.PNG',
            'extension'    => 'png',
            'type'         => 'image',
        ], $result);
    }

    public function testSizeLimitIsCheckedBeforeExtensionAndType(): void
    {
        $result = FileUploadValidator::validateMetadata(
            ['name' => 'report.exe', 'size' => 1024 * 1024 + 1],
            $this->configuration()
        );

        $this->assertSame([
            'valid'   => false,
            'message' => 'File exceeds maximum size.',
            'status'  => 413,
        ], $result);
    }

    public function testExtensionMustBeConfiguredAndVerifiable(): void
    {
        $configuration = $this->configuration();
        $configuration['allowed_extensions'][] = 'exe';

        $this->assertSame(
            'Extension is not allowed.',
            FileUploadValidator::validateMetadata(
                ['name' => 'report.exe', 'size' => 10],
                $configuration
            )['message']
        );

        $configuration['allowed_extensions'] = ['pdf'];
        $this->assertSame(
            'Extension is not allowed.',
            FileUploadValidator::validateMetadata(
                ['name' => 'report.png', 'size' => 10],
                $configuration
            )['message']
        );
    }

    public function testDetectedTypeMustBeAllowed(): void
    {
        $configuration = $this->configuration();
        $configuration['allowed_types'] = ['pdf'];

        $result = FileUploadValidator::validateMetadata(
            ['name' => 'report.png', 'size' => 10],
            $configuration
        );

        $this->assertSame([
            'valid'   => false,
            'message' => 'File type category is not allowed.',
            'status'  => 415,
        ], $result);
    }

    public function testMimeMustMatchTheValidatedExtension(): void
    {
        $this->assertSame(
            ['valid' => true],
            FileUploadValidator::validateMime('png', ' IMAGE/PNG ')
        );
        $this->assertSame([
            'valid'   => false,
            'message' => 'File content does not match its extension.',
            'status'  => 415,
        ], FileUploadValidator::validateMime('png', 'text/plain'));
    }

    private function configuration(): array
    {
        return [
            'max_file_size_mb'   => 1,
            'allowed_extensions' => ['png', 'pdf'],
            'allowed_types'      => ['image', 'pdf'],
        ];
    }
}
