<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

use App\Exception\ResponseException;

function admin_config_files(AdminApiContext $context): void
{
    $action = $context->action;
    $file = $context->file;
    $isDemoMode = $context->isDemoMode;

    $menuSanitizeIcon = static function (string $icon): string {
        if ($icon === '') {
            return '';
        }

        if (
            !str_contains($icon, '..')
            && preg_match('#^assets/[a-z0-9_\-/.]+\.(png|svg|gif|jpe?g|webp)$#i', $icon)
        ) {
            return $icon;
        }
        return '';
    };

    if ($action === 'menu_config' && os_request()->method() === 'GET') {
        $catalog = [];

        require_once __DIR__ . '/../config_store.php';
        $dashRaw = config_get('dashboard') ?? [];
        $catalog['dashboard'] = [
        'type' => 'dashboard', 'key' => 'dashboard',
        'name'   => $dashRaw['menu_name'] ?? 'Dashboard',
        'icon'   => $menuSanitizeIcon((string)($dashRaw['menu_icon'] ?? 'assets/icons/material/dashboard.svg')),
        'hidden' => !empty($dashRaw['hidden']),
        'children' => [],
        ];

        $calendarRaw = config_get('calendar') ?? [];
        $catalog['calendar'] = [
        'type' => 'calendar', 'key' => 'calendar',
        'name'   => $calendarRaw['menu_name'] ?? 'Calendar',
        'icon'   => $menuSanitizeIcon((string)($calendarRaw['menu_icon'] ?? 'assets/icons/material/calendar_month.svg')),
        'hidden' => !empty($calendarRaw['hidden']),
        'children' => [],
        ];

        $filesRaw = config_get('files') ?? [];
        $catalog['files'] = [
        'type' => 'files', 'key' => 'files',
        'name'   => $filesRaw['menu_name'] ?? 'Files',
        'icon'   => $menuSanitizeIcon((string)($filesRaw['menu_icon'] ?? 'assets/icons/material/folder_open.svg')),
        'hidden' => !empty($filesRaw['hidden']),
        'children' => [],
        ];

        $schemaRaw = config_get('schema') ?? [];
        foreach ($schemaRaw['tables'] ?? [] as $tableName => $tableConfig) {
            $catalog[$tableName] = [
            'type' => 'table', 'key' => $tableName,
            'name'   => $tableConfig['display_name'] ?? $tableName,
            'icon'   => $menuSanitizeIcon((string)($tableConfig['icon'] ?? '')),
            'hidden' => !empty($tableConfig['hidden']),
            'children' => [],
            ];
        }

        $menuRaw = config_get('menu');
        $items   = [];
        $placed  = [];

        if ($menuRaw !== null && isset($menuRaw['items']) && is_array($menuRaw['items'])) {
            foreach ($menuRaw['items'] as $entry) {
                $key = $entry['key'] ?? '';
                if ($key === '' || !isset($catalog[$key])) {
                    continue;
                }
                $item = $catalog[$key];
                $item['children'] = [];
                foreach ($entry['children'] ?? [] as $configEntry) {
                    $configKey = $configEntry['key'] ?? '';
                    if ($configKey === '' || !isset($catalog[$configKey])) {
                        continue;
                    }
                    $child = $catalog[$configKey];
                    $child['children'] = [];
                    $item['children'][] = $child;
                    $placed[$configKey] = true;
                }
                $items[]      = $item;
                $placed[$key] = true;
            }

            foreach ($catalog as $key => $entry) {
                if (!isset($placed[$key])) {
                    $items[] = $entry;
                }
            }
        } else {
            $items = array_values($catalog);
        }

        throw ResponseException::encoded(['items' => $items]);
    }

    if ($action === 'menu_config' && os_request()->method() === 'POST') {
        require_not_demo('Demo mode — writes disabled.');

        $body = json_decode(file_get_contents('php://input'), true);
        if (!is_array($body) || !isset($body['items']) || !is_array($body['items'])) {
            http_response_code(400);
            admin_err('Invalid payload');
        }

        require_once __DIR__ . '/../config_store.php';
        $schemaRaw = config_get('schema') ?? [];
        $validKeys  = array_merge(['dashboard', 'calendar', 'files'], array_keys($schemaRaw['tables'] ?? []));
        $validTypes = ['dashboard', 'calendar', 'files', 'table'];

        $sanitized = [];
        foreach ($body['items'] as $entry) {
            $key  = $entry['key']  ?? '';
            $type = $entry['type'] ?? '';
            if (!in_array($key, $validKeys, true) || !in_array($type, $validTypes, true)) {
                continue;
            }
            $children = [];
            foreach ($entry['children'] ?? [] as $child) {
                $configKey = $child['key']  ?? '';
                $childType = $child['type'] ?? '';
                if (!in_array($configKey, $validKeys, true) || !in_array($childType, $validTypes, true)) {
                    continue;
                }

                $children[] = ['key' => $configKey, 'children' => []];
            }
            $sanitized[] = ['key' => $key, 'children' => $children];
        }

        $menuUserId = admin_user_id();
        $menuResult = config_save('menu', ['items' => $sanitized], null, $menuUserId);
        if ($menuResult['status'] !== 'ok') {
            http_response_code(500);
            admin_err($menuResult['error'] ?? 'Write failed');
        }
        admin_ok();
    }

    $allowedFiles = [
    'schema', 'dashboard', 'calendar', 'board', 'roadmap', 'database', 'security',
    'workflows', 'files', 'views', 'automations', 'user_records',
    ];

    $dbBackedFiles = [
    'automations', 'board', 'calendar', 'dashboard', 'files',
    'roadmap', 'schema', 'user_records', 'views', 'workflows',
    ];

    if ($action === 'get' && in_array($file, $allowedFiles, true)) {
        if (in_array($file, $dbBackedFiles, true)) {
            require_once __DIR__ . '/../config_store.php';
            $configRow = config_get_row($file);
            throw ResponseException::encoded([
            'config' => $configRow['value'] ?? new stdClass(),
            'version' => $configRow['version'] ?? 0,
            ]);
        }
        $filePath = __DIR__ . '/../../config/' . $file . '.json';
        if (file_exists($filePath)) {
            $fileContent = file_get_contents($filePath);

            if ($isDemoMode && $file === 'database') {
                $dbData = json_decode($fileContent, true);
                $dbData['host'] = 'hidden-for-demo.postgres.database.azure.com';
                $dbData['user'] = 'demo_user_hidden';
                $dbData['password'] = '********';
                $dbData['dbname'] = 'demo_db';
                echo json_encode($dbData);
            } else {
                echo $fileContent;
            }
        } else {
            echo json_encode(new stdClass());
        }
        throw ResponseException::sent();
    }

    if ($action === 'save' && in_array($file, $allowedFiles, true)) {
        require_not_demo('Saving ' . $file . ' configuration is disabled in Demo Mode.', 403);

        $data = file_get_contents('php://input');
        $filePath = __DIR__ . '/../../config/' . $file . '.json';
        $parsedData = json_decode($data, true);
        if (in_array($file, $dbBackedFiles, true)) {
            if (!is_array($parsedData)) {
                admin_err('Invalid JSON');
            }
            require_once __DIR__ . '/../config_store.php';

            $userId = admin_user_id();
            $expectedVersion = admin_expected_version($parsedData);
            unset($parsedData['version']);
            $result = config_save($file, $parsedData, $expectedVersion, $userId);
            if ($result['status'] === 'conflict') {
                http_response_code(409);
                admin_err('Config was modified by someone else — reload and retry.');
            }
            if ($result['status'] !== 'ok') {
                admin_err($result['error'] ?? 'Save failed');
            }
            admin_ok(['version' => $result['version']]);
        }
        if ($parsedData !== null) {
            if (!is_dir(__DIR__ . '/../../config/')) {
                mkdir(__DIR__ . '/../../config/', 0755, true);
            }
            file_put_contents($filePath, json_encode($parsedData, JSON_PRETTY_PRINT));
            echo json_encode(['status' => 'success']);
        } else {
            echo json_encode(['status' => 'error', 'error' => 'Invalid JSON']);
        }
        throw ResponseException::sent();
    }
}
