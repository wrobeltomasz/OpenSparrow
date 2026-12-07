<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

namespace Tests\Service;

use PHPUnit\Framework\TestCase;

final class AutomationActionsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/automations.php';
    }

    public function testResolveTemplateSubstitutesCurrentUserId(): void
    {
        $this->assertSame(
            'owner is 42',
            auto_resolve_template('owner is {{ current_user.id }}', [], 42)
        );
    }

    public function testResolveTemplateSubstitutesToday(): void
    {
        $this->assertSame(
            'today: ' . date('Y-m-d'),
            auto_resolve_template('today: {{ today }}', [], 1)
        );
    }

    public function testResolveTemplateSubstitutesAppUrl(): void
    {
        $this->assertSame(
            'app: ' . APP_URL,
            auto_resolve_template('app: {{ app_url }}', [], 1)
        );
    }

    public function testResolveTemplateSubstitutesRecordAndOldRecordFields(): void
    {
        $record = ['name' => 'Anna'];
        $old = ['name' => 'Marek'];

        $this->assertSame(
            'from Anna to Marek',
            auto_resolve_template('from {{ record.name }} to {{ old_record.name }}', $record, 1, $old)
        );
    }

    public function testResolveTemplateReturnsEmptyForMissingFields(): void
    {
        $this->assertSame(
            'name is ',
            auto_resolve_template('name is {{ record.name }}', [], 1)
        );
    }

    public function testWebhookSecretFallsBackToPlainSecret(): void
    {
        $this->assertSame('plain-secret', auto_webhook_secret(['secret' => 'plain-secret']));
        $this->assertSame('', auto_webhook_secret([]));
    }

    public function testWebhookSecretPrefersEncryptedValue(): void
    {
        $encrypted = secret_encrypt('encrypted-secret');

        $this->assertSame('encrypted-secret', auto_webhook_secret([
            'secret' => 'plain-secret',
            'secret_enc' => $encrypted,
        ]));
    }

    public function testWebhookHeaderMapPrefersEncryptedValueOverPlain(): void
    {
        $encrypted = secret_encrypt('encrypted-value');

        $this->assertSame(
            ['X-Api-Key' => 'encrypted-value'],
            auto_webhook_header_map([
                'headers' => ['X-Api-Key' => 'plain-value'],
                'headers_enc' => ['X-Api-Key' => $encrypted],
            ])
        );
    }

    public function testWebhookHeaderMapFallsBackToPlainWhenEncryptedIsEmpty(): void
    {
        $this->assertSame(
            ['X-Api-Key' => 'plain-value'],
            auto_webhook_header_map([
                'headers' => ['X-Api-Key' => 'plain-value'],
                'headers_enc' => ['X-Api-Key' => ''],
            ])
        );
    }

    public function testWebhookHeadersDropReservedNames(): void
    {
        $headers = auto_webhook_headers([
            'headers' => [
                'Content-Type' => 'text/plain',
                'X-Sparrow-Signature' => 'x',
                'User-Agent' => 'x',
                'Host' => 'x',
                'Content-Length' => 'x',
            ],
        ], [], 1, null);

        $this->assertSame([], $headers);
    }

    public function testWebhookHeadersDropInvalidAndEmptyNames(): void
    {
        $headers = auto_webhook_headers([
            'headers' => [
                'Bad Header Name' => 'x',
                '' => 'x',
                'X-Empty' => '   ',
            ],
        ], [], 1, null);

        $this->assertSame([], $headers);
    }

    public function testWebhookHeadersResolveTemplatesAndSanitizeNewlines(): void
    {
        $headers = auto_webhook_headers([
            'headers' => [
                'X-Greeting' => "hello {{ current_user.id }}\r\nInjected: x",
            ],
        ], [], 7, null);

        $this->assertSame(['X-Greeting: hello 7 Injected: x'], $headers);
    }

    public function testWebhookTransientClassification(): void
    {
        $this->assertTrue(auto_webhook_is_transient('timed out', 0));
        $this->assertTrue(auto_webhook_is_transient('', 0));
        $this->assertTrue(auto_webhook_is_transient('', 408));
        $this->assertTrue(auto_webhook_is_transient('', 429));
        $this->assertTrue(auto_webhook_is_transient('', 500));
        $this->assertTrue(auto_webhook_is_transient('', 503));

        $this->assertFalse(auto_webhook_is_transient('', 200));
        $this->assertFalse(auto_webhook_is_transient('', 301));
        $this->assertFalse(auto_webhook_is_transient('', 400));
        $this->assertFalse(auto_webhook_is_transient('', 404));
        $this->assertFalse(auto_webhook_is_transient('', 499));
    }
}
