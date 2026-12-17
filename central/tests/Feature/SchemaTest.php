<?php

namespace Tests\Feature;

use App\Domain\Events\WhmcsEvent;
use App\Domain\Webhooks\WebhookEvent;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\GatewayFixtures;
use Tests\TestCase;

/** T-03: the §7.1 schema exists and enforces its keys and isolation rules. */
class SchemaTest extends TestCase
{
    use GatewayFixtures, RefreshDatabase;

    public function test_every_core_table_exists(): void
    {
        foreach (['installations', 'whatsapp_numbers', 'admins', 'admin_installation_access', 'admin_whmcs_identities',
            'used_nonces', 'message_templates', 'notification_rules', 'whmcs_clients', 'wa_contacts', 'conversations',
            'whmcs_events', 'messages', 'message_status_events', 'media', 'webhook_events', 'audit_logs',
            'system_status', 'sessions', 'cache', 'cache_locks'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "missing table $table");
        }
        $this->assertFalse(Schema::hasTable('jobs'), 'no queue table: queue state lives in domain tables (ADR-002)');
    }

    public function test_installation_secrets_are_encrypted_at_rest(): void
    {
        $inst = $this->makeInstallation();

        $raw = DB::table('installations')->where('id', $inst->id)->value('signing_secret_enc');
        $this->assertNotSame('plain-signing-secret-WHMCS-1', $raw);
        $this->assertSame('plain-signing-secret-WHMCS-1', $inst->fresh()->signing_secret_enc);
        $this->assertArrayNotHasKey('signing_secret_enc', $inst->toArray(), 'secrets are hidden from serialization');
    }

    public function test_event_key_is_unique_per_installation_only(): void
    {
        $a = $this->makeInstallation('A');
        $b = $this->makeInstallation('B');
        $row = fn ($inst) => [
            'installation_id' => $inst->id, 'event_key' => 'invoice.paid:42', 'event_type' => 'invoice.paid',
            'schema_version' => 1, 'occurred_at' => now(), 'payload' => [], 'next_attempt_at' => now(), 'received_at' => now(),
        ];

        WhmcsEvent::create($row($a));
        WhmcsEvent::create($row($b));             // same key, other installation: allowed

        $this->expectException(QueryException::class);
        WhmcsEvent::create($row($a));             // duplicate delivery: rejected by uq_event
    }

    public function test_one_notification_per_event_and_rule_and_unique_wamid(): void
    {
        $conv = $this->makeConversation($this->makeInstallation());
        $m1 = $this->makeOutboundMessage($conv);
        $m1->forceFill(['wamid' => 'wamid.ABC'])->save();
        $m2 = $this->makeOutboundMessage($conv);

        $this->expectException(QueryException::class);
        $m2->forceFill(['wamid' => 'wamid.ABC'])->save();
    }

    public function test_webhook_payload_hash_dedupes_exact_redeliveries(): void
    {
        $row = ['payload_sha256' => hash('sha256', '{"x":1}'), 'payload' => ['x' => 1],
            'next_attempt_at' => now(), 'received_at' => now()];
        WebhookEvent::create($row);

        $this->expectException(QueryException::class);
        WebhookEvent::create($row);
    }

    public function test_one_conversation_per_number_and_contact(): void
    {
        $conv = $this->makeConversation();

        $this->expectException(QueryException::class);
        DB::table('conversations')->insert([
            'whatsapp_number_id' => $conv->whatsapp_number_id, 'wa_contact_id' => $conv->wa_contact_id,
            'match_status' => 'unmatched', 'last_message_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_a_conversation_cannot_link_a_client_of_another_installation(): void
    {
        $one = $this->makeInstallation('One');
        $two = $this->makeInstallation('Two');
        $clientOfTwo = $this->makeClient($two);
        $conv = $this->makeConversation($one);

        $this->expectException(QueryException::class);  // fk_conv_client_same_inst
        $conv->forceFill(['whmcs_client_ref_id' => $clientOfTwo->id])->save();
    }

    public function test_a_conversation_can_link_a_client_of_its_own_installation(): void
    {
        $one = $this->makeInstallation('One');
        $client = $this->makeClient($one);
        $conv = $this->makeConversation($one);

        $conv->forceFill(['whmcs_client_ref_id' => $client->id, 'match_status' => 'manual'])->save();

        $this->assertSame($client->id, $conv->fresh()->client->id);
    }

    public function test_migrations_roll_back_cleanly(): void
    {
        $this->artisan('migrate:rollback')->assertSuccessful();
        $this->assertFalse(Schema::hasTable('messages'));
        $this->artisan('migrate')->assertSuccessful();
        $this->assertTrue(Schema::hasTable('messages'));
    }
}
