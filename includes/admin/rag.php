<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

use App\Exception\ControlFlowException;
use App\Exception\ResponseException;

function admin_rag(AdminApiContext $context): void
{
    $action = $context->action;

    if ($action === 'rag_list') {
        try {
            require_once __DIR__ . '/../../includes/db.php';
            $conn       = db_connect();
            $ragFilesTable       = sys_table('rag_files');
            $ragChunksTable = sys_table('rag_chunks');
            $chunksTableExists       = (bool) @pg_query($conn, "SELECT 1 FROM {$ragChunksTable} LIMIT 0");
            $chunkExpr  = $chunksTableExists
            ? "(SELECT COUNT(*) FROM {$ragChunksTable} c WHERE c.file_id = f.id) AS chunk_count"
            : '0 AS chunk_count';
            $queryResult        = @pg_query(
                $conn,
                "SELECT f.id, f.filename, f.tags, f.file_size, f.uploaded_by, f.created_at, {$chunkExpr}"
                . " FROM {$ragFilesTable} f ORDER BY f.created_at DESC"
            );
            if (!$queryResult) {
                admin_db_fail($conn, 'rag_list');
            }
            $files = [];
            while ($row = pg_fetch_assoc($queryResult)) {
                $row['chunk_count'] = (int) ($row['chunk_count'] ?? 0);
                $files[] = $row;
            }
            echo json_encode(['status' => 'success', 'files' => $files]);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'rag_view' && os_request()->method() === 'GET') {
        try {
            require_once __DIR__ . '/../../includes/db.php';
            $conn = db_connect();
            $ragFilesTable = sys_table('rag_files');
            $id = (int) os_request()->query('id', '0');
            if ($id <= 0) {
                throw new AdminApiMessage('Invalid document ID.');
            }
            $queryResult = @pg_query_params(
                $conn,
                "SELECT id, filename, content, tags, file_size, created_at FROM {$ragFilesTable} WHERE id = \$1",
                [$id]
            );
            if (!$queryResult) {
                admin_db_fail($conn, 'rag_view');
            }
            $row = pg_fetch_assoc($queryResult);
            if (!$row) {
                throw new AdminApiMessage('Document not found.');
            }
            echo json_encode(['status' => 'success', 'document' => $row]);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'rag_upload') {
        require_not_demo();
        try {
            require_once __DIR__ . '/../../includes/db.php';
            $conn = db_connect();
            $ragFilesTable = sys_table('rag_files');

            if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
                $code = $_FILES['file']['error'] ?? -1;
                throw new AdminApiMessage('File upload error (code ' . $code . ').');
            }

            $uploadedName = (string) ($_FILES['file']['name'] ?? '');
            $temporaryPath      = (string) ($_FILES['file']['tmp_name'] ?? '');
            $fileSize     = (int)   ($_FILES['file']['size'] ?? 0);

            $extension = strtolower(pathinfo($uploadedName, PATHINFO_EXTENSION));
            if ($extension !== 'txt') {
                throw new AdminApiMessage('Only .txt files are accepted.');
            }

            $rawTagsJson = (string) os_request()->post('tags', '[]');
            $tags = json_decode($rawTagsJson, true);
            if (!is_array($tags)) {
                $tags = [];
            }
            $tags = array_values(array_filter(array_map('trim', $tags), fn($tag) => $tag !== ''));

            require_once __DIR__ . '/../../includes/rag_helpers.php';
            $ragConfig     = rag_config();
            $maxMb      = (int) ($ragConfig['max_file_size_mb'] ?? 10);
            $maxBytes   = $maxMb * 1024 * 1024;

            if ($fileSize > $maxBytes) {
                throw new AdminApiMessage("File too large. Maximum size is {$maxMb} MB.");
            }

            $content = file_get_contents($temporaryPath);
            if ($content === false) {
                throw new AdminApiMessage('Could not read uploaded file.');
            }

            if (!mb_check_encoding($content, 'UTF-8')) {
                throw new AdminApiMessage('File is not valid UTF-8 text.');
            }

            $nonPrintable = preg_match_all('/[^\x09\x0A\x0D\x20-\x7E\xA0-\xFF]/', $content);
            if ($nonPrintable > 0 && ($nonPrintable / max(1, strlen($content))) > 0.05) {
                throw new AdminApiMessage('File appears to contain binary content and was rejected.');
            }

            $tagLiteral  = php_array_to_pg_text($tags);
            $filename    = basename($uploadedName);
            $uploadedBy  = admin_user_id() ?? 0;

            $queryResult = @pg_query_params(
                $conn,
                "INSERT INTO {$ragFilesTable} (filename, content, tags, file_size, uploaded_by)"
                . " VALUES (\$1, \$2, \$3::text[], \$4, \$5) RETURNING id",
                [$filename, $content, $tagLiteral, $fileSize, $uploadedBy]
            );
            if (!$queryResult) {
                admin_db_fail($conn, 'rag_upload');
            }
            $row    = pg_fetch_assoc($queryResult);
            $fileId = (int) $row['id'];
            if ((bool) ($ragConfig['use_chunks'] ?? true)) {
                rag_store_chunks($conn, $fileId, $content, $ragConfig);
            }
            echo json_encode(['status' => 'success', 'id' => $fileId]);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'rag_delete') {
        require_not_demo();
        try {
            require_once __DIR__ . '/../../includes/db.php';
            $conn = db_connect();
            $ragFilesTable = sys_table('rag_files');
            $body = json_decode(file_get_contents('php://input'), true) ?? [];
            $id   = (int) ($body['id'] ?? 0);
            if ($id <= 0) {
                throw new AdminApiMessage('Invalid document ID.');
            }
            $queryResult = @pg_query_params($conn, "DELETE FROM {$ragFilesTable} WHERE id = \$1", [$id]);
            if (!$queryResult) {
                admin_db_fail($conn, 'rag_delete');
            }
            echo json_encode(['status' => 'success', 'deleted' => pg_affected_rows($queryResult)]);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'rag_rechunk') {
        require_not_demo();
        try {
            require_once __DIR__ . '/../../includes/db.php';
            require_once __DIR__ . '/../../includes/rag_helpers.php';
            $conn = db_connect();
            $ragFilesTable = sys_table('rag_files');
            $body = json_decode(file_get_contents('php://input'), true) ?? [];
            $id   = (int) ($body['id'] ?? 0);
            if ($id <= 0) {
                throw new AdminApiMessage('Invalid document ID.');
            }
            $queryResult = @pg_query_params($conn, "SELECT content FROM {$ragFilesTable} WHERE id = \$1", [$id]);
            if (!$queryResult) {
                admin_db_fail($conn, 'rag_rechunk');
            }
            $row = pg_fetch_assoc($queryResult);
            if (!$row) {
                throw new AdminApiMessage('Document not found.');
            }
            $config    = rag_config();
            $stored = rag_store_chunks($conn, $id, (string) $row['content'], $config);
            echo json_encode(['status' => 'success', 'chunks' => $stored]);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'rag_rechunk_all') {
        require_not_demo();
        try {
            require_once __DIR__ . '/../../includes/db.php';
            require_once __DIR__ . '/../../includes/rag_helpers.php';
            $conn = db_connect();
            $ragFilesTable = sys_table('rag_files');
            $config  = rag_config();

            $queryResult = @pg_query($conn, "SELECT id, content FROM {$ragFilesTable} ORDER BY id ASC");
            if (!$queryResult) {
                admin_db_fail($conn, 'rag_rechunk_all');
            }

            $processed = 0;
            while ($row = pg_fetch_assoc($queryResult)) {
                rag_store_chunks($conn, (int) $row['id'], (string) $row['content'], $config);
                $processed++;
            }

            echo json_encode(['status' => 'success', 'processed' => $processed]);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'rag_settings') {
        try {
            require_once __DIR__ . '/../../includes/rag_helpers.php';
            $config = rag_config();
            unset($config['__cached']);

            $config['ollama_api_key_configured'] = !empty($config['ollama_api_key_enc']);
            unset($config['ollama_api_key_enc']);
            echo json_encode(['status' => 'success', 'settings' => $config]);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'rag_settings_save') {
        require_not_demo();
        try {
            $body             = json_decode(file_get_contents('php://input'), true) ?? [];
            $ollamaUrl        = trim((string) ($body['ollama_url'] ?? ''));
            $model            = trim((string) ($body['ollama_model'] ?? ''));
            $maxContextFiles           = max(1, min(20, (int) ($body['max_context_files'] ?? 3)));
            $maxSizeMb        = max(1, min(100, (int) ($body['max_file_size_mb'] ?? 10)));
            $timeout          = max(10, min(600, (int) ($body['ollama_timeout'] ?? 120)));
            $sslVerify        = isset($body['ssl_verify']) ? (bool) $body['ssl_verify'] : true;
            $useChunks        = isset($body['use_chunks']) ? (bool) $body['use_chunks'] : true;
            $convTurns        = max(0, min(10, (int) ($body['conversation_turns'] ?? 0)));
            $aggLimit         = max(1, min(1000, (int) ($body['aggregate_view_limit'] ?? 100)));
            $chatContextEnabled = isset($body['chat_context_enabled']) ? (bool) $body['chat_context_enabled'] : false;
            $chatContextLimit   = max(1, min(1000, (int) ($body['chat_context_limit'] ?? 200)));
            $commentsContextEnabled = isset($body['comments_context_enabled'])
            ? (bool) $body['comments_context_enabled'] : false;
            $commentsContextLimit   = max(1, min(1000, (int) ($body['comments_context_limit'] ?? 200)));
            $chatEnabled      = isset($body['chat_enabled']) ? (bool) $body['chat_enabled'] : true;
            $apiKey           = isset($body['ollama_api_key']) ? trim((string) $body['ollama_api_key']) : '';
            $clearApiKey      = !empty($body['ollama_api_key_clear']);

            if ($chatEnabled) {
                if ($ollamaUrl === '' || $model === '') {
                    throw new AdminApiMessage('ollama_url and ollama_model are required when chat is enabled.');
                }
                if (!filter_var($ollamaUrl, FILTER_VALIDATE_URL)) {
                    throw new AdminApiMessage('ollama_url must be a valid URL.');
                }
            }

            require_once __DIR__ . '/../config_store.php';

            $existingConfig = config_get('rag') ?? [];

            $config = array_merge($existingConfig, [
            'ollama_url'           => $ollamaUrl,
            'ollama_model'         => $model,
            'max_context_files'    => $maxContextFiles,
            'max_file_size_mb'     => $maxSizeMb,
            'ollama_timeout'       => $timeout,
            'ollama_ssl_verify'    => $sslVerify,
            'use_chunks'           => $useChunks,
            'conversation_turns'   => $convTurns,
            'chat_enabled'         => $chatEnabled,
            'aggregate_view_limit' => $aggLimit,
            'chat_context_enabled' => $chatContextEnabled,
            'chat_context_limit'   => $chatContextLimit,
            'comments_context_enabled' => $commentsContextEnabled,
            'comments_context_limit'   => $commentsContextLimit,
            ]);

            require_once __DIR__ . '/../crypto.php';
            if ($clearApiKey) {
                unset($config['ollama_api_key_enc']);
            } elseif ($apiKey !== '') {
                $config['ollama_api_key_enc'] = secret_encrypt($apiKey);
            }

            $userId = admin_user_id();
            $result = config_save('rag', $config, null, $userId);
            if ($result['status'] !== 'ok') {
                throw new AdminApiMessage($result['error'] ?? 'Could not save RAG configuration.');
            }
            echo json_encode(['status' => 'success']);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'rag_aggregate_view_list' && os_request()->method() === 'GET') {
        try {
            require_once __DIR__ . '/../../includes/db.php';
            require_once __DIR__ . '/../config_store.php';
            $conn   = db_connect();
            $schema = config_get('schema') ?? [];
            $config    = config_get('rag') ?? [];
            $views  = is_array($config['aggregate_views'] ?? null) ? $config['aggregate_views'] : [];

            $tables = [];
            foreach (($schema['tables'] ?? []) as $name => $tableConfig) {
                if (empty($tableConfig['owner_restricted'])) {
                    $tables[] = $name;
                }
            }
            sort($tables);

            $availableViews = [];
            $queryResult = @pg_query(
                $conn,
                'SELECT n.nspname AS table_schema, c.relname AS table_name, c.relkind '
                . 'FROM pg_catalog.pg_class c '
                . 'JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace '
                . "WHERE c.relkind IN ('v', 'm') "
                . "AND n.nspname NOT IN ('pg_catalog', 'information_schema') "
                . "AND n.nspname NOT LIKE 'pg\\_toast%' AND n.nspname NOT LIKE 'pg\\_temp%' "
                . "AND pg_catalog.has_table_privilege(c.oid, 'SELECT') "
                . 'ORDER BY n.nspname, c.relname'
            );
            if ($queryResult) {
                while ($row = pg_fetch_assoc($queryResult)) {
                    $availableViews[] = [
                        'schema'       => $row['table_schema'],
                        'name'         => $row['table_name'],
                        'materialized' => $row['relkind'] === 'm',
                    ];
                }
            }

            echo json_encode([
            'status'          => 'success',
            'mappings'        => $views,
            'tables'          => $tables,
            'available_views' => $availableViews,
            ]);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'rag_aggregate_view_save') {
        require_not_demo();
        try {
            require_once __DIR__ . '/../../includes/db.php';
            require_once __DIR__ . '/../../includes/rag_helpers.php';
            require_once __DIR__ . '/../config_store.php';
            $conn  = db_connect();
            $body  = json_decode(file_get_contents('php://input'), true) ?? [];
            $table = trim((string) ($body['table'] ?? ''));
            $view  = trim((string) ($body['view'] ?? ''));

            if ($table === '') {
                throw new AdminApiMessage('Table is required.');
            }

            $schema    = config_get('schema') ?? [];
            $tableConfig  = $schema['tables'][$table] ?? null;
            if ($tableConfig === null) {
                throw new AdminApiMessage('Unknown table.');
            }
            if (!empty($tableConfig['owner_restricted'])) {
                throw new AdminApiMessage('Cannot attach an aggregate view to an owner-restricted table.');
            }

            $existingConfig = config_get('rag') ?? [];
            $views       = is_array($existingConfig['aggregate_views'] ?? null) ? $existingConfig['aggregate_views'] : [];

            if ($view === '') {
                unset($views[$table]);
            } else {
                $viewReference = rag_parse_qualified_view($view);
                if ($viewReference === null) {
                    throw new AdminApiMessage('Invalid view reference. Use the format "schema.view".');
                }

                $checkResult = @pg_query_params(
                    $conn,
                    'SELECT 1 FROM pg_catalog.pg_class c '
                    . 'JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace '
                    . "WHERE c.relkind IN ('v', 'm') AND n.nspname = $1 AND c.relname = $2 "
                    . "AND pg_catalog.has_table_privilege(c.oid, 'SELECT')",
                    [$viewReference['schema'], $viewReference['view']]
                );
                if (!$checkResult || pg_num_rows($checkResult) === 0) {
                    throw new AdminApiMessage(
                        "View \"{$viewReference['view']}\" was not found in schema \"{$viewReference['schema']}\"."
                    );
                }
                $views[$table] = $viewReference['schema'] . '.' . $viewReference['view'];
            }

            $config    = array_merge($existingConfig, ['aggregate_views' => $views]);
            $userId = admin_user_id();
            $result = config_save('rag', $config, null, $userId);
            if ($result['status'] !== 'ok') {
                throw new AdminApiMessage($result['error'] ?? 'Could not save the aggregate view mapping.');
            }
            echo json_encode(['status' => 'success', 'mappings' => $views]);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'rag_test_query') {
        try {
            require_once __DIR__ . '/../../includes/db.php';
            require_once __DIR__ . '/../../includes/rag_helpers.php';
            $body     = json_decode(file_get_contents('php://input'), true) ?? [];
            $query    = trim((string) ($body['query'] ?? ''));
            $tags     = array_values(array_filter(
                array_map('trim', (array) ($body['tags'] ?? [])),
                fn($tag) => $tag !== ''
            ));
            $language = mb_substr(trim((string) ($body['language'] ?? '')), 0, 10);

            if ($query === '') {
                throw new AdminApiMessage('Query is required.');
            }

            $config   = rag_config();
            $conn  = db_connect();
            $limit = (int) ($config['max_context_files'] ?? 3);
            $files = rag_retrieve($conn, $query, $tags, $limit);
            $prompt = rag_build_prompt($query, $files, '', $language);

            if (DEMO_MODE) {
                $ollamaResult = [
                'response' => '[Demo mode] Ollama disabled. Matched ' . count($files) . ' document(s).',
                'prompt_tokens' => 0,
                'completion_tokens' => 0,
                'total_ms' => 0,
                ];
            } else {
                require_once __DIR__ . '/../crypto.php';
                $ollamaResult = rag_call_ollama(
                    (string) $config['ollama_url'],
                    (string) $config['ollama_model'],
                    $prompt,
                    (int) ($config['ollama_timeout'] ?? 120),
                    (bool) ($config['ollama_ssl_verify'] ?? true),
                    secret_decrypt((string) ($config['ollama_api_key_enc'] ?? ''))
                );
            }

            $sources = array_map(fn($file) => [
            'filename' => $file['filename'],
            'tags'     => pg_text_array_to_php($file['tags'] ?? '{}'),
            ], $files);

            $parsed = rag_extract_suggestions($ollamaResult['response']);
            $responsePayload   = ['status' => 'success', 'answer' => $parsed['answer'], 'sources' => $sources];
            if (!empty($body['return_prompt'])) {
                $responsePayload['prompt'] = $prompt;
            }
            echo json_encode($responsePayload);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'rag_ollama_check') {
        try {
            require_once __DIR__ . '/../../includes/rag_helpers.php';
            require_once __DIR__ . '/../crypto.php';
            $body      = json_decode(file_get_contents('php://input'), true) ?? [];
            $config       = rag_config();
            $ollamaUrl = trim((string) ($body['ollama_url'] ?? $config['ollama_url'] ?? 'http://localhost:11434'));
            $sslVerify = isset($body['ssl_verify'])
            ? (bool) $body['ssl_verify']
            : (bool) ($config['ollama_ssl_verify'] ?? true);
            $apiKey    = secret_decrypt((string) ($config['ollama_api_key_enc'] ?? ''));
            $authenticationHeaders = ($apiKey !== null && $apiKey !== '') ? ['Authorization: Bearer ' . $apiKey] : [];

            if ($ollamaUrl === '') {
                throw new AdminApiMessage('ollama_url is required.');
            }
            if (!function_exists('curl_init')) {
                throw new AdminApiMessage('cURL extension required.');
            }

            $tagsUrl = rtrim($ollamaUrl, '/') . '/api/tags';
            $curlHandle      = curl_init($tagsUrl);
            if ($curlHandle === false) {
                throw new AdminApiMessage('Failed to initialize cURL.');
            }
            curl_setopt_array($curlHandle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => HTTP_CLIENT_TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => HTTP_CLIENT_CONNECT_TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => $sslVerify,
            CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
            CURLOPT_HTTPHEADER     => $authenticationHeaders,
            ]);
            $response = curl_exec($curlHandle);
            $httpCode = (int) curl_getinfo($curlHandle, CURLINFO_HTTP_CODE);
            $curlError  = curl_error($curlHandle);
            curl_close($curlHandle);

            if ($response === false || $response === '') {
                throw new AdminApiMessage('Cannot reach Ollama: ' . ($curlError ?: 'no response'));
            }
            if ($httpCode !== 200) {
                throw new AdminApiMessage('Ollama returned HTTP ' . $httpCode . '.');
            }

            $data = json_decode($response, true);
            if (!is_array($data)) {
                throw new AdminApiMessage('Unexpected response from Ollama.');
            }

            $models = [];
            foreach ($data['models'] ?? [] as $model) {
                $models[] = [
                'name'     => (string) ($model['name'] ?? ''),
                'size'     => (int)    ($model['size'] ?? 0),
                'modified' => (string) ($model['modified_at'] ?? $model['modified'] ?? ''),
                ];
            }

            $version = '';
            $versionCurlHandle = curl_init(rtrim($ollamaUrl, '/') . '/api/version');
            if ($versionCurlHandle !== false) {
                curl_setopt_array($versionCurlHandle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => HTTP_CLIENT_TIMEOUT,
                CURLOPT_CONNECTTIMEOUT => HTTP_CLIENT_CONNECT_TIMEOUT,
                CURLOPT_SSL_VERIFYPEER => $sslVerify,
                CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
                CURLOPT_HTTPHEADER     => $authenticationHeaders,
                ]);
                $versionResponse = curl_exec($versionCurlHandle);
                curl_close($versionCurlHandle);
                if ($versionResponse !== false) {
                    $versionData = json_decode($versionResponse, true);
                    $version = (string) ($versionData['version'] ?? '');
                }
            }

            echo json_encode(['status' => 'success', 'models' => $models, 'version' => $version]);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }

    if ($action === 'rag_stats' && os_request()->method() === 'GET') {
        try {
            require_once __DIR__ . '/../../includes/db.php';
            $conn             = db_connect();
            $ragQueriesTable      = sys_table('rag_queries');
            $ragQuerySourcesTable = sys_table('rag_query_sources');

            $summaryResult = @pg_query(
                $conn,
                "SELECT COUNT(*) AS total_queries,
                    COALESCE(ROUND(AVG(total_ms)), 0) AS avg_ms,
                    COALESCE(ROUND(AVG(prompt_tokens)), 0) AS avg_prompt_tokens,
                    COALESCE(ROUND(AVG(completion_tokens)), 0) AS avg_completion_tokens
             FROM {$ragQueriesTable}"
            );
            $summary = $summaryResult ? (pg_fetch_assoc($summaryResult) ?: []) : [];

            $hasPromptColumn = false;
            $columnCheckResult = @pg_query(
                $conn,
                "SELECT 1 FROM information_schema.columns"
                . " WHERE table_name = 'spw_rag_queries' AND column_name = 'prompt_snapshot' LIMIT 1"
            );
            if ($columnCheckResult && pg_num_rows($columnCheckResult) > 0) {
                $hasPromptColumn = true;
            }
            $promptSelect = $hasPromptColumn ? ', prompt_snapshot' : ', NULL AS prompt_snapshot';

            $recentResult = @pg_query(
                $conn,
                "SELECT id, query, tags, matched_files, model, prompt_tokens, completion_tokens, total_ms,
                    created_at{$promptSelect}
             FROM {$ragQueriesTable}
             ORDER BY created_at DESC
             LIMIT 50"
            );
            $recent = [];
            $ids    = [];
            if ($recentResult) {
                while ($row = pg_fetch_assoc($recentResult)) {
                    $recent[] = $row;
                    $ids[]    = (int) $row['id'];
                }
            }

            $sourcesByQuery = [];
            if (!empty($ids)) {
                $sourcesTableExists = @pg_query($conn, "SELECT 1 FROM {$ragQuerySourcesTable} LIMIT 0");
                if ($sourcesTableExists !== false) {
                    $idsList = implode(',', $ids);
                    $sourcesResult  = @pg_query(
                        $conn,
                        "SELECT query_id, file_id, chunk_id, chunk_index, filename, snippet, source_type, rank_position
                     FROM {$ragQuerySourcesTable}
                     WHERE query_id IN ({$idsList})
                     ORDER BY query_id, rank_position ASC"
                    );
                    if ($sourcesResult) {
                        while ($sourceRow = pg_fetch_assoc($sourcesResult)) {
                            $queryId = (int) $sourceRow['query_id'];
                            if (!isset($sourcesByQuery[$queryId])) {
                                $sourcesByQuery[$queryId] = [];
                            }
                            $sourcesByQuery[$queryId][] = $sourceRow;
                        }
                    }
                }
            }

            foreach ($recent as &$row) {
                $row['sources'] = $sourcesByQuery[(int) $row['id']] ?? [];
            }
            unset($row);

            echo json_encode(['status' => 'success', 'summary' => $summary, 'recent' => $recent]);
        } catch (ControlFlowException $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            echo json_encode(['status' => 'error', 'error' => admin_error_message($exception)]);
        }
        throw ResponseException::sent();
    }
}
