<?php

namespace Tests\Support;

use App\Domain\Contacts\WaContact;
use App\Domain\Contacts\WhmcsClient;
use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\Message;
use App\Domain\Conversations\MessageStatusMachine;
use App\Domain\Integrations\Installation;
use App\Domain\WhatsApp\WhatsappNumber;
use Illuminate\Support\Str;

/** Small builders for schema-level tests (no factories needed yet). */
trait GatewayFixtures
{
    protected function makeInstallation(string $name = 'WHMCS-1'): Installation
    {
        return Installation::create([
            'public_id' => (string) Str::ulid(),
            'name' => $name,
            'whmcs_base_url' => 'https://'.Str::slug($name).'.example.test',
            'signing_secret_enc' => 'plain-signing-secret-'.$name,
        ]);
    }

    protected function makeSharedNumber(): WhatsappNumber
    {
        return WhatsappNumber::create([
            'phone_number_id' => (string) random_int(100000000, 999999999),
            'display_phone_number' => '+263 77 000 0000',
            'waba_id' => '1234567890',
            'installation_id' => null,
            'label' => 'Shared number',
        ]);
    }

    protected function makeClient(Installation $inst, int $whmcsId = 1, string $phone = '+263771234123'): WhmcsClient
    {
        return WhmcsClient::create([
            'installation_id' => $inst->id,
            'whmcs_client_id' => $whmcsId,
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => "jane{$whmcsId}@example.test",
            'country' => 'ZW',
            'phone_raw' => $phone,
            'phone_e164' => $phone,
            'client_status' => 'Active',
            'snapshot_hash' => sha1((string) $whmcsId),
            'synced_at' => now(),
        ]);
    }

    protected function makeConversation(?Installation $inst = null, ?WhatsappNumber $number = null): Conversation
    {
        $number ??= $this->makeSharedNumber();
        $contact = WaContact::create(['wa_id' => (string) random_int(10 ** 11, 10 ** 12 - 1)]);

        return Conversation::create([
            'whatsapp_number_id' => $number->id,
            'wa_contact_id' => $contact->id,
            'installation_id' => $inst?->id,
            'match_status' => $inst ? 'matched' : 'unmatched',
            'last_message_at' => now(),
        ]);
    }

    protected function makeOutboundMessage(Conversation $conv, string $status = 'queued', int $priority = 5): Message
    {
        $message = new Message([
            'uuid' => (string) Str::uuid(),
            'conversation_id' => $conv->id,
            'installation_id' => $conv->installation_id,
            'direction' => 'out',
            'kind' => 'notification',
            'type' => 'template',
            'priority' => $priority,
        ]);
        $message->forceFill(MessageStatusMachine::initial($status === 'deferred' ? 'queued' : $status));
        $message->save();
        if ($status === 'deferred') {
            $message->forceFill(['status' => 'deferred'])->save();
        }

        return $message->refresh();
    }
}
