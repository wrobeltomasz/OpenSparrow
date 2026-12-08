<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace App\Service;

use PgSql\Connection;

final class FileAccessGuard
{
    public function __construct(private readonly Connection $conn)
    {
    }

    public function validateImageTarget(string $table, int $recordId, int $userId): array
    {
        if ($table === '' || $recordId <= 0) {
            jsonError('related_table and related_id are required for gallery uploads.', 400);
        }

        $schema = config_get('schema');
        $config = is_array($schema) ? images_config($schema, $table) : null;
        if ($config === null) {
            jsonError('This table does not accept images.', 403);
        }

        $tableConfig = $schema['tables'][$table];
        if (!can_access_record($this->conn, $tableConfig, $table, $recordId, $userId)) {
            jsonError('Forbidden', 403);
        }

        if (images_count($this->conn, $table, $recordId) >= $config['max_per_record']) {
            jsonError('Image limit reached for this record.', 409);
        }

        return ['table' => $table, 'id' => $recordId];
    }

    public function assertFileAccess(string $pgUuids, int $userId): void
    {
        $queryResult = pg_query_params(
            $this->conn,
            "SELECT DISTINCT related_table, related_id FROM " . sys_table('files')
            . " WHERE uuid = ANY($1) AND deleted_at IS NULL",
            [$pgUuids]
        );
        if (!$queryResult) {
            error_log('api_files assertFileAccess failed: ' . pg_last_error($this->conn));
            jsonError('Database error.', 500);
        }

        $schema = config_get('schema');
        while ($row = pg_fetch_assoc($queryResult)) {
            $relatedTable = trim((string) ($row['related_table'] ?? ''));
            $rowRelatedId = (string) ($row['related_id'] ?? '');
            if ($relatedTable === '' || $rowRelatedId === '') {
                continue;
            }
            $relatedTableConfig = $schema['tables'][$relatedTable] ?? null;
            if (!is_array($relatedTableConfig)) {
                error_log('api_files assertFileAccess: file attached to unconfigured table ' . $relatedTable);
                jsonError('File not found or already deleted.', 404);
            }
            if (
                !user_can_access_table($relatedTable)
                || !can_access_record(
                    $this->conn,
                    $relatedTableConfig,
                    $relatedTable,
                    (int) $rowRelatedId,
                    $userId
                )
            ) {
                jsonError('File not found or already deleted.', 404);
            }
        }
    }
}
