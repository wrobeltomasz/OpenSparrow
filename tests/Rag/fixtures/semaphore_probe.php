<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

$storagePath = getenv('OS_TEST_STORAGE_PATH');
if (is_string($storagePath) && $storagePath !== '') {
    putenv('STORAGE_PATH=' . $storagePath);
}

require __DIR__ . '/../../../includes/rag_throttle.php';

$mode = (string) getenv('OS_SEM_MODE');
$maxConcurrent = (int) getenv('OS_SEM_MAX');

switch ($mode) {
    case 'acquire-release':
        $handle = rag_semaphore_acquire($maxConcurrent);
        if (!is_resource($handle)) {
            fwrite(STDOUT, 'FAIL null');
            exit(1);
        }
        rag_semaphore_release($handle);
        $again = rag_semaphore_acquire($maxConcurrent);
        if (!is_resource($again)) {
            fwrite(STDOUT, 'FAIL reacquire');
            exit(1);
        }
        rag_semaphore_release($again);
        fwrite(STDOUT, 'ok');
        break;

    case 'exhaust':
        $first = rag_semaphore_acquire($maxConcurrent);
        $second = rag_semaphore_acquire($maxConcurrent);
        $third = rag_semaphore_acquire($maxConcurrent);
        if (!is_resource($first) || !is_resource($second) || $third !== null) {
            fwrite(STDOUT, 'FAIL exhaustion');
            exit(1);
        }
        rag_semaphore_release($first);
        rag_semaphore_release($second);
        fwrite(STDOUT, 'ok');
        break;

    case 'disabled':
        if (rag_semaphore_acquire(0) !== null) {
            fwrite(STDOUT, 'FAIL not null');
            exit(1);
        }
        fwrite(STDOUT, 'ok');
        break;

    case 'release-nonresource':
        rag_semaphore_release('not-a-resource');
        rag_semaphore_release(null);
        fwrite(STDOUT, 'ok');
        break;

    case 'acquire-busy':
        $handle = rag_semaphore_acquire($maxConcurrent);
        if ($handle !== null) {
            rag_semaphore_release($handle);
            fwrite(STDOUT, 'FAIL acquired');
            exit(1);
        }
        fwrite(STDOUT, 'busy');
        break;

    case 'hold':
        $handle = rag_semaphore_acquire($maxConcurrent);
        if (!is_resource($handle)) {
            fwrite(STDOUT, 'FAIL cannot hold');
            exit(1);
        }
        $marker = (string) getenv('OS_SEM_MARKER');
        if ($marker !== '') {
            file_put_contents($marker, 'held');
        }
        sleep(30);
        rag_semaphore_release($handle);
        break;

    default:
        fwrite(STDOUT, 'FAIL unknown mode');
        exit(2);
}

exit(0);
