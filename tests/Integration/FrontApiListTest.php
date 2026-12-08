<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Integration;

use App\Exception\BadRequestException;
use App\Exception\ResponseException;
use App\Security\UserRole;

final class FrontApiListTest extends DatabaseTestCase
{
    private array $schema = [];

    private \FrontApiContext $context;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/db.php';
        require_once __DIR__ . '/../../includes/api_helpers.php';
        require_once __DIR__ . '/../../includes/frontapi/context.php';
        require_once __DIR__ . '/../../includes/frontapi/list.php';
    }

    protected function setUp(): void
    {
        parent::setUp();

        require_once __DIR__ . '/../../includes/config_store.php';
        $stored = config_get('schema');
        $this->schema = is_array($stored) ? $stored : [];

        $this->context = new \FrontApiContext(
            $this->connection,
            $this->schema,
            '',
            UserRole::Editor,
            2
        );
    }

    /**
     * @param array<string, string> $parameters
     * @return array<string, mixed>
     */
    private function callList(string $table, array $parameters = []): array
    {
        $_GET = array_merge(['table' => $table], $parameters);

        ob_start();
        try {
            frontapi_list($this->context);
        } catch (ResponseException $sent) {
            // expected success termination
        }
        $output = (string) ob_get_clean();

        return (array) json_decode($output, true);
    }

    private function expectBadRequest(string $table, array $parameters, string $message): void
    {
        $_GET = array_merge(['table' => $table], $parameters);

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage($message);

        ob_start();
        try {
            frontapi_list($this->context);
        } finally {
            ob_end_clean();
        }
    }

    public function testListProjectsColumnsAndRowsForKnownTable(): void
    {
        $result = $this->callList('contacts');

        $this->assertSame('contacts', $result['table']['name']);
        $this->assertContains('id', $result['columns']);
        $this->assertContains('first_name', $result['columns']);
        $this->assertIsArray($result['rows']);
        $this->assertGreaterThan(0, $result['total']);
        $this->assertIsBool($result['truncated']);
    }

    public function testUnknownTableThrowsBadRequest(): void
    {
        $this->expectBadRequest('__nope__', [], 'Unknown table');
    }

    public function testUnknownColumnFilterThrowsBadRequest(): void
    {
        $this->expectBadRequest('contacts', [
            'column_filters' => json_encode(['__nope__' => ['val' => 'x']]),
        ], 'Unknown filter column "__nope__".');
    }

    public function testInvalidFilterValueThrowsBadRequest(): void
    {
        $this->expectBadRequest('contacts', [
            'column_filters' => json_encode(['id' => ['val' => 'not-a-number']]),
        ], 'Invalid filter value for column "id".');
    }

    public function testLimitProducesTruncatedMarker(): void
    {
        $result = $this->callList('contacts', ['limit' => '1']);

        $this->assertCount(1, $result['rows']);
        $this->assertTrue($result['truncated']);
        $this->assertGreaterThan(1, $result['total']);
    }

    public function testIncludeTotalZeroOmitsTheCount(): void
    {
        $result = $this->callList('contacts', ['include_total' => '0', 'limit' => '5']);

        $this->assertSame(0, $result['total']);
        foreach ($result['rows'] as $row) {
            $this->assertArrayNotHasKey('__spw_total', $row);
        }
    }

    public function testLegacyFilterOnIdReturnsTheMatchingRow(): void
    {
        $result = $this->callList('contacts', ['filter_col' => 'id', 'filter_val' => '1']);

        $this->assertSame(1, $result['total']);
        $this->assertSame('1', (string) $result['rows'][0]['id']);
    }

    public function testSearchScopedToARealColumnReturnsRows(): void
    {
        $sample = $this->callList('contacts', ['limit' => '1']);
        $firstName = (string) ($sample['rows'][0]['first_name'] ?? '');

        $result = $this->callList('contacts', [
            'search' => $firstName,
            'search_column' => 'first_name',
        ]);

        $this->assertIsArray($result['rows']);
        $this->assertGreaterThanOrEqual(1, $result['total']);
    }

    public function testExplicitOrderIsAppliedWithoutError(): void
    {
        $result = $this->callList('contacts', [
            'order' => 'first_name:asc,last_name:desc,id:asc',
            'limit' => '10',
        ]);

        $this->assertIsArray($result['rows']);
        $this->assertGreaterThanOrEqual(1, $result['total']);
    }
}
