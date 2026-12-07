<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Framework\TestCase;

final class MenuBuilderTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/menu_builder.php';
    }

    private function tempFile(string $contents, ?int $size = null): string
    {
        $path = tempnam(sys_get_temp_dir(), 'os_menu_');
        file_put_contents($path, $contents);
        if ($size !== null) {
            $handle = fopen($path, 'r+');
            ftruncate($handle, $size);
            fclose($handle);
        }
        return $path;
    }

    public function testReadJsonDecodesAValidFile(): void
    {
        $path = $this->tempFile('{"items":[]}');

        $this->assertSame(['items' => []], menu_read_json($path));

        unlink($path);
    }

    public function testReadJsonRejectsInvalidJson(): void
    {
        $path = $this->tempFile('not-json');

        $this->assertNull(menu_read_json($path));

        unlink($path);
    }

    public function testReadJsonRejectsNonArrayJson(): void
    {
        $path = $this->tempFile('"just a string"');

        $this->assertNull(menu_read_json($path));

        unlink($path);
    }

    public function testReadJsonRejectsMissingFile(): void
    {
        $this->assertNull(menu_read_json(sys_get_temp_dir() . '/does-not-exist-' . bin2hex(random_bytes(4))));
    }

    public function testReadJsonRejectsOversizedFile(): void
    {
        $path = $this->tempFile('{"items":[]}', 600000);

        $this->assertNull(menu_read_json($path, 524288));

        unlink($path);
    }

    public function testReadJsonRespectsTheMaxByteCap(): void
    {
        $path = $this->tempFile('{"items":[]}', 200000);

        $this->assertNull(menu_read_json($path, 100000));

        unlink($path);
    }

    public function testCurrentPageReturnsScriptBasename(): void
    {
        $_SERVER['SCRIPT_NAME'] = '/app/index.php';

        $this->assertSame('index.php', menu_current_page());
    }

    public function testCurrentPageDefaultsToIndex(): void
    {
        unset($_SERVER['SCRIPT_NAME']);

        $this->assertSame('index.php', menu_current_page());
    }

    public function testConfigFromStoreRejectsInvalidBasename(): void
    {
        $this->assertSame([], menu_config_from_store('../secret'));
        $this->assertSame([], menu_config_from_store('has/slash'));
        $this->assertSame([], menu_config_from_store(str_repeat('a', 65)));
    }
}
