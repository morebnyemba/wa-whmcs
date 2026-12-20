<?php

declare(strict_types=1);

namespace Wagw\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Wagw\Tests\Support\WhmcsTestCase;
use WHMCS\Database\Capsule;
use WHMCS\Module\Addon\Wagw\Admin\ClientPanel;
use WHMCS\Module\Addon\Wagw\Dispatch\Client;
use WHMCS\Module\Addon\Wagw\Outbox\Outbox;

/** 0.2.12: WhatsApp notifications panel on the client summary page and its Send on WhatsApp action. */
final class ClientPanelTest extends WhmcsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Outbox::ensureSchema();
    }

    private function record(string $key, string $type, int $clientId): void
    {
        Outbox::record($key, $type, ['event_key' => $key, 'event_type' => $type, 'schema_version' => 1,
            'occurred_at' => '2026-12-20T10:00:00Z', 'client' => ['id' => $clientId, 'first_name' => 'Jane'], 'subject' => []],
            new DateTimeImmutable('2026-12-20 10:00:00', new DateTimeZone('UTC')));
    }

    public function test_panel_lists_only_this_clients_events_and_offers_send_once_delivered(): void
    {
        $this->record('client.created:923', 'client.created', 923);
        $this->record('client.upserted:923:abc', 'client.upserted', 923);
        $this->record('invoice.created:55', 'invoice.created', 9230); // another client whose id starts the same
        $this->record('invoice.created:56', 'invoice.created', 923);
        Outbox::markAccepted(['client.created:923'], new DateTimeImmutable('now', new DateTimeZone('UTC')));

        $events = ClientPanel::eventsFor(923);
        $this->assertSame(['invoice.created:56', 'client.created:923'], array_column($events, 'event_key'));

        $html = ClientPanel::panel(923, 'addonmodules.php?module=wagw', 'tok<>"');
        $this->assertStringContainsString('Account created', $html);
        $this->assertStringContainsString('Invoice created', $html);
        $this->assertSame(1, substr_count($html, 'Send on WhatsApp</button>'), 'only events the dashboard received');
        $this->assertStringContainsString('action="addonmodules.php?module=wagw&amp;action=resend"', $html);
        $this->assertStringContainsString('value="tok&lt;&gt;&quot;"', $html, 'escaped');
        $this->assertStringNotContainsString('Jane', $html, 'no personal data from the payload');

        $this->assertStringContainsString('No WhatsApp events', ClientPanel::panel(1, 'addonmodules.php?module=wagw', 't'));
    }

    public function test_resend_asks_the_dashboard_and_shows_its_answer(): void
    {
        $this->queueJson(200, ['ok' => true, 'message' => 'Account created: WhatsApp message queued.']);
        $html = ClientPanel::resend($this->validVars(), ['event_key' => 'client.created:923', 'client_id' => '923'], $this->transport());

        $this->assertStringEndsWith(Client::PATH_EVENTS.'/resend', $this->requests[0]['url']);
        $this->assertSame(['event_key' => 'client.created:923'], json_decode($this->requests[0]['body'], true));
        $this->assertArrayHasKey('X-WAGW-Signature', self::headerMap($this->requests[0]['headers']));
        $this->assertStringContainsString('alert-success', $html);
        $this->assertStringContainsString('WhatsApp message queued', $html);
        $this->assertStringContainsString('clientssummary.php?userid=923', $html);

        $this->queueJson(422, ['ok' => false, 'message' => 'Not sent. The client has not given WhatsApp consent.']);
        $html = ClientPanel::resend($this->validVars(), ['event_key' => 'client.created:923', 'client_id' => '923'], $this->transport());
        $this->assertStringContainsString('alert-warning', $html);
        $this->assertStringContainsString('has not given WhatsApp consent', $html);

        $this->assertStringContainsString('No event was chosen', ClientPanel::resend($this->validVars(), [], $this->transport()));
        $this->assertCount(2, $this->requests);
        $this->assertGreaterThan(0, Capsule::table(Outbox::LOG_TABLE)->where('message', 'Send on WhatsApp')->count());
    }
}
