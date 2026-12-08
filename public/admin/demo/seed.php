<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

use App\Exception\ResponseException;

require_once __DIR__ . '/demo_seed_logic.php';

function demo_seed_dispatch(AdminApiContext $context): void
{
    if (!defined('DEMO_MODE')) {
        http_response_code(403);
        return;
    }

    if ($context->action === 'demo_status') {
        $metaPath = realpath(__DIR__ . '/../../../config') . '/demo_meta.json';

        $snapshotEnvironment = getenv('RECORD_SNAPSHOTS_ENABLED');
        $snapshotsLockedByEnvironment = ($snapshotEnvironment !== false && $snapshotEnvironment !== '');
        if (file_exists($metaPath)) {
            $meta = json_decode(file_get_contents($metaPath), true);
            echo json_encode([
                'status'    => 'success',
                'installed' => true,
                'meta'      => $meta,
                'snapshots_locked_by_env' => $snapshotsLockedByEnvironment,
            ]);
        } else {
            echo json_encode([
                'status'    => 'success',
                'installed' => false,
                'snapshots_locked_by_env' => $snapshotsLockedByEnvironment,
            ]);
        }
        throw ResponseException::sent();
    }

    if ($context->action === 'demo_install') {
        if ($context->isDemoMode) {
            throw ResponseException::encoded(['status' => 'error', 'error' => 'Demo mode — writes disabled.']);
        }

        $body    = json_decode(file_get_contents('php://input'), true) ?? [];
        $type    = $body['type']    ?? '';
        $confirm = $body['confirm'] ?? '';

        $withRag   = !isset($body['rag_docs'])   || (bool) $body['rag_docs'];
        $withUsers = !isset($body['demo_users']) || (bool) $body['demo_users'];

        $withAudit = (!isset($body['audit_history']) || (bool) $body['audit_history']) && $withUsers;

        if ($type !== 'crm') {
            throw ResponseException::encoded(['status' => 'error', 'error' => 'Invalid demo type.']);
        }
        if ($confirm !== 'CONFIRM') {
            throw ResponseException::encoded(['status' => 'error', 'error' => 'Confirmation required.']);
        }

        throw ResponseException::encoded(demo_install_run($type, $withRag, $withUsers, $withAudit));
    }

    if ($context->action === 'demo_uninstall') {
        if ($context->isDemoMode) {
            throw ResponseException::encoded(['status' => 'error', 'error' => 'Demo mode — writes disabled.']);
        }

        $body    = json_decode(file_get_contents('php://input'), true) ?? [];
        $confirm = $body['confirm'] ?? '';
        if ($confirm !== 'CONFIRM') {
            throw ResponseException::encoded(['status' => 'error', 'error' => 'Confirmation required.']);
        }

        $configDirectory = realpath(__DIR__ . '/../../../config');
        $metaPath = $configDirectory . '/demo_meta.json';
        if (!file_exists($metaPath)) {
            throw ResponseException::encoded(['status' => 'error', 'error' => 'No demo installed.']);
        }

        $meta = json_decode(file_get_contents($metaPath), true) ?? [];

        demo_uninstall_run($meta, $metaPath);
    }
}

function demo_get_definition(string $type, $conn): array
{
    if ($type !== 'crm') {
        throw new \InvalidArgumentException("Unknown demo type: {$type}");
    }
    require_once __DIR__ . '/crm.php';
    return demo_def_crm($conn);
}
