<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Rag;

use PHPUnit\Framework\TestCase;

final class RagThrottleTest extends TestCase
{
    private string $storagePath = '';

    protected function setUp(): void
    {
        $this->storagePath = sys_get_temp_dir() . '/os-rag-throttle-' . bin2hex(random_bytes(8));
        mkdir($this->storagePath, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->storagePath);
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $child = $path . '/' . $entry;
            if (is_dir($child)) {
                $this->removeDirectory($child);
            } else {
                @unlink($child);
            }
        }
        @rmdir($path);
    }

    private function fixture(): string
    {
        return __DIR__ . '/fixtures/semaphore_probe.php';
    }

    /**
     * @param array<string, string> $environment
     * @return array{output: string, code: int}
     */
    private function runProbe(string $mode, int $maxConcurrent, array $environment = []): array
    {
        $environment = array_merge([
            'OS_SEM_MODE' => $mode,
            'OS_SEM_MAX' => (string) $maxConcurrent,
            'OS_TEST_STORAGE_PATH' => $this->storagePath,
        ], $environment);

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open([PHP_BINARY, $this->fixture()], $descriptors, $pipes, dirname(__DIR__, 2), $environment + $_ENV);

        $this->assertIsResource($process, 'Could not start the semaphore probe process.');

        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        return ['output' => trim($output), 'code' => $code];
    }

    public function testAcquireAndReleaseRoundTrip(): void
    {
        $this->assertSame('ok', $this->runProbe('acquire-release', 1)['output']);
    }

    public function testAllSlotsExhausted(): void
    {
        $this->assertSame('ok', $this->runProbe('exhaust', 2)['output']);
    }

    public function testDisabledSemaphoreReturnsNull(): void
    {
        $this->assertSame('ok', $this->runProbe('disabled', 0)['output']);
    }

    public function testReleaseToleratesNonResource(): void
    {
        $this->assertSame('ok', $this->runProbe('release-nonresource', 1)['output']);
    }

    public function testBusySlotIsNotAcquiredAndIsReleasedAfterProcessExit(): void
    {
        $marker = $this->storagePath . '/held.marker';

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $holder = proc_open(
            [PHP_BINARY, $this->fixture()],
            $descriptors,
            $holderPipes,
            dirname(__DIR__, 2),
            [
                'OS_SEM_MODE' => 'hold',
                'OS_SEM_MAX' => '1',
                'OS_SEM_MARKER' => $marker,
                'OS_TEST_STORAGE_PATH' => $this->storagePath,
            ] + $_ENV
        );

        $this->assertIsResource($holder, 'Could not start the holder process.');

        $deadline = microtime(true) + 5;
        while (!is_file($marker) && microtime(true) < $deadline) {
            usleep(50000);
        }
        $this->assertFileExists($marker, 'The holder process did not acquire and mark its slot.');

        $this->assertSame('busy', $this->runProbe('acquire-busy', 1)['output']);

        fclose($holderPipes[1]);
        fclose($holderPipes[2]);
        proc_terminate($holder);
        proc_close($holder);

        $this->assertSame('ok', $this->runProbe('acquire-release', 1)['output']);
    }
}
