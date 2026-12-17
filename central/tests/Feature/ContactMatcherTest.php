<?php

namespace Tests\Feature;

use App\Domain\Admin\Admin;
use App\Domain\Audit\AuditLog;
use App\Domain\Contacts\ContactMatcher;
use App\Domain\Contacts\WhmcsClient;
use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\ConversationService;
use App\Domain\Integrations\Installation;
use App\Domain\WhatsApp\WhatsappNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\GatewayFixtures;
use Tests\TestCase;

/** T-16: contact matching and manual link (FR-9, §6.2, §7.3, ADR-007, ADR-008). */
class ContactMatcherTest extends TestCase
{
    use GatewayFixtures, RefreshDatabase;

    private const WA_ID = '263771234123';

    private const E164 = '+263771234123';

    private Installation $one;

    private Installation $two;

    private WhatsappNumber $shared;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->one = $this->makeInstallation('WHMCS-1');
        $this->two = $this->makeInstallation('WHMCS-2');
        $this->shared = $this->makeSharedNumber();
    }

    // ---- automatic matching (ADR-007 rule 3) -----------------------------------------------------------

    public function test_no_client_gives_unmatched_with_null_installation(): void
    {
        $conversation = $this->inbound();

        $this->assertSame('unmatched', $conversation->match_status);
        $this->assertNull($conversation->installation_id);
        $this->assertNull($conversation->whmcs_client_ref_id);
    }

    public function test_one_client_in_one_installation_is_matched_and_sets_the_installation(): void
    {
        $client = $this->makeClient($this->two, 7, self::E164);

        $conversation = $this->inbound();

        $this->assertSame('matched', $conversation->match_status);
        $this->assertSame($this->two->id, (int) $conversation->installation_id);
        $this->assertSame($client->id, (int) $conversation->whmcs_client_ref_id);
        $this->assertSame($this->two->id, app(ConversationService::class)->inboundInstallationId($conversation));
    }

    public function test_whatsapp_field_matches_as_well_as_the_phone(): void
    {
        $client = $this->makeClient($this->one, 3, '+263772222222');
        $client->forceFill(['whatsapp_e164' => self::E164])->save();

        $conversation = $this->inbound();

        $this->assertSame('matched', $conversation->match_status);
        $this->assertSame($client->id, (int) $conversation->whmcs_client_ref_id);
    }

    public function test_several_clients_in_one_installation_are_ambiguous_and_never_auto_picked(): void
    {
        $this->makeClient($this->one, 1, self::E164);
        $this->makeClient($this->one, 2, self::E164);

        $conversation = $this->inbound();

        $this->assertSame('ambiguous', $conversation->match_status);
        $this->assertSame($this->one->id, (int) $conversation->installation_id);
        $this->assertNull($conversation->whmcs_client_ref_id);
    }

    public function test_one_client_in_each_installation_gives_a_cross_installation_thread(): void
    {
        $this->makeClient($this->one, 1, self::E164);
        $this->makeClient($this->two, 1, self::E164);

        $conversation = $this->inbound();

        $this->assertSame('matched', $conversation->match_status);
        $this->assertNull($conversation->installation_id);
        $this->assertNull($conversation->whmcs_client_ref_id);
        $this->assertCount(2, app(ContactMatcher::class)->candidates($conversation));
    }

    public function test_both_installations_with_several_clients_in_one_is_ambiguous_with_null_installation(): void
    {
        $this->makeClient($this->one, 1, self::E164);
        $this->makeClient($this->one, 2, self::E164);
        $this->makeClient($this->two, 1, self::E164);

        $conversation = $this->inbound();

        $this->assertSame('ambiguous', $conversation->match_status);
        $this->assertNull($conversation->installation_id);
    }

    public function test_a_dedicated_number_only_matches_inside_its_own_installation(): void
    {
        $this->makeClient($this->two, 1, self::E164);
        $dedicated = WhatsappNumber::create([
            'phone_number_id' => '300000000000001', 'display_phone_number' => '15550000002',
            'waba_id' => '1234567890', 'installation_id' => $this->one->id, 'label' => 'WHMCS-1 number',
        ]);

        $conversation = $this->inbound($dedicated);

        $this->assertSame('unmatched', $conversation->match_status);
        $this->assertSame($this->one->id, (int) $conversation->installation_id);
    }

    public function test_an_unmatched_conversation_is_matched_on_the_next_message_once_the_directory_knows_the_client(): void
    {
        $conversation = $this->inbound();
        $this->assertSame('unmatched', $conversation->match_status);

        $client = $this->makeClient($this->one, 9, self::E164);
        $conversation = $this->inbound();

        $this->assertSame('matched', $conversation->match_status);
        $this->assertSame($client->id, (int) $conversation->whmcs_client_ref_id);
    }

    public function test_the_matcher_is_wired_into_inbound_webhook_processing(): void
    {
        $this->assertTrue(class_exists(ConversationService::MATCHER));
        $this->assertInstanceOf(ContactMatcher::class, app(ConversationService::MATCHER));
    }

    // ---- manual link ---------------------------------------------------------------------------------

    public function test_manual_link_is_audited_and_never_overwritten_by_automatic_matching(): void
    {
        $auto = $this->makeClient($this->one, 1, self::E164);
        $other = $this->makeClient($this->two, 5, '+263773333333');
        $conversation = $this->inbound();
        $this->assertSame($auto->id, (int) $conversation->whmcs_client_ref_id);
        $admin = $this->admin();

        $this->actingAs($admin)->postJson("/conversations/{$conversation->id}/link", ['client_id' => $other->id])
            ->assertOk()
            ->assertJsonPath('conversation.match_status', 'manual')
            ->assertJsonPath('conversation.installation_id', $this->two->id)
            ->assertJsonPath('conversation.whmcs_client_ref_id', $other->id);

        $log = AuditLog::query()->where('action', 'contact_linked')->sole();
        $this->assertSame($admin->id, (int) $log->admin_id);
        $this->assertSame($this->two->id, (int) $log->installation_id);
        $this->assertSame($conversation->id, (int) $log->subject_id);
        $meta = is_array($log->meta) ? $log->meta : json_decode((string) $log->meta, true);
        $this->assertSame(5, $meta['whmcs_client_id']);
        $this->assertSame('matched', $meta['previous']['match_status']);

        // Neither the service path nor a direct matcher run touches a manual link.
        $conversation->refresh();
        $this->assertFalse(app(ConversationService::class)->match($conversation));
        $result = app(ContactMatcher::class)->match($conversation);
        $this->assertFalse($result['applied']);
        $conversation = $this->inbound();
        $this->assertSame('manual', $conversation->match_status);
        $this->assertSame($other->id, (int) $conversation->whmcs_client_ref_id);
    }

    public function test_unlink_is_audited_and_returns_the_conversation_to_automatic_matching(): void
    {
        $auto = $this->makeClient($this->one, 1, self::E164);
        $other = $this->makeClient($this->two, 5, '+263773333333');
        $conversation = $this->inbound();
        $admin = $this->admin();
        $this->actingAs($admin)->postJson("/conversations/{$conversation->id}/link", ['client_id' => $other->id])->assertOk();

        $this->actingAs($admin)->postJson("/conversations/{$conversation->id}/link", ['action' => 'unlink'])
            ->assertOk()
            ->assertJsonPath('conversation.match_status', 'matched')
            ->assertJsonPath('conversation.whmcs_client_ref_id', $auto->id);
        $this->assertSame(1, AuditLog::query()->where('action', 'contact_unlinked')->count());

        $this->actingAs($admin)->postJson("/conversations/{$conversation->id}/link", ['action' => 'unlink'])
            ->assertStatus(422)->assertJsonPath('error.code', 'not_linked');
    }

    public function test_link_requires_a_visible_conversation_and_a_client_in_a_visible_installation(): void
    {
        $mine = $this->makeClient($this->one, 1, '+263772222222');
        $foreign = $this->makeClient($this->two, 2, '+263773333333');
        $conversation = $this->makeConversation($this->one, $this->shared);
        $agent = $this->agent([$this->one->id]);

        $this->postJson("/conversations/{$conversation->id}/link", ['client_id' => $mine->id])->assertUnauthorized();

        $this->actingAs($agent)->postJson("/conversations/{$conversation->id}/link", ['client_id' => $foreign->id])
            ->assertForbidden();
        $this->actingAs($agent)->postJson("/conversations/{$conversation->id}/link", [
            'installation_id' => $this->two->id, 'whmcs_client_id' => 2,
        ])->assertForbidden();
        $this->assertSame('matched', $conversation->refresh()->match_status);

        $hidden = $this->makeConversation($this->two, $this->shared);
        $this->actingAs($agent)->postJson("/conversations/{$hidden->id}/link", ['client_id' => $mine->id])->assertForbidden();

        // An unmatched shared-number thread is only for admins who see every installation.
        $unmatched = $this->makeConversation(null, $this->shared);
        $this->actingAs($agent)->postJson("/conversations/{$unmatched->id}/link", ['client_id' => $mine->id])->assertForbidden();

        $this->actingAs($agent)->postJson("/conversations/{$conversation->id}/link", ['client_id' => $mine->id])
            ->assertOk()->assertJsonPath('conversation.match_status', 'manual');
        $this->assertSame(0, AuditLog::query()->where('action', 'contact_linked')->where('installation_id', $this->two->id)->count());
    }

    public function test_a_dedicated_number_thread_cannot_be_linked_to_another_installations_client(): void
    {
        $foreign = $this->makeClient($this->two, 5, '+263773333333');
        $own = $this->makeClient($this->one, 6, '+263774444444');
        $dedicated = WhatsappNumber::create([
            'phone_number_id' => '300000000000001', 'display_phone_number' => '15550000002',
            'waba_id' => '1234567890', 'installation_id' => $this->one->id, 'label' => 'WHMCS-1 number',
        ]);
        $conversation = $this->inbound($dedicated);
        $admin = $this->admin();

        $this->actingAs($admin)->postJson("/conversations/{$conversation->id}/link", ['client_id' => $foreign->id])
            ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->actingAs($admin)->postJson("/conversations/{$conversation->id}/link", [
            'installation_id' => $this->two->id, 'whmcs_client_id' => 5,
        ])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        Http::assertNothingSent();
        $this->assertSame('unmatched', $conversation->refresh()->match_status);
        $this->assertSame(0, AuditLog::query()->where('action', 'contact_linked')->count());

        $this->actingAs($admin)->postJson("/conversations/{$conversation->id}/link", ['client_id' => $own->id])
            ->assertOk()->assertJsonPath('conversation.installation_id', $this->one->id);
    }

    public function test_link_by_whmcs_id_fetches_the_client_from_the_external_api_and_stores_it_in_the_directory(): void
    {
        $this->withApiCredentials($this->one);
        Http::fake(['https://whmcs-1.example.test/includes/api.php' => Http::response([
            'result' => 'success', 'userid' => 42, 'id' => 42, 'firstname' => 'Ann', 'lastname' => 'Moyo',
            'companyname' => '', 'email' => 'ann@example.test', 'countrycode' => 'ZW',
            'phonenumberformatted' => '+263.771234123', 'status' => 'Active', 'password' => 'never-stored',
        ])]);
        $conversation = $this->inbound();

        $this->actingAs($this->admin())->postJson("/conversations/{$conversation->id}/link", [
            'installation_id' => $this->one->id, 'whmcs_client_id' => 42,
        ])->assertOk()->assertJsonPath('conversation.match_status', 'manual')
            ->assertJsonPath('conversation.installation_id', $this->one->id);

        $client = WhmcsClient::query()->where('installation_id', $this->one->id)->where('whmcs_client_id', 42)->sole();
        $this->assertSame('Ann', $client->first_name);
        $this->assertSame(self::E164, $client->phone_e164);
        $this->assertSame('unknown', $client->whatsapp_consent);
        $this->assertSame($client->id, (int) $conversation->refresh()->whmcs_client_ref_id);
        $this->assertSame('whmcs_api', AuditLog::query()->where('action', 'contact_linked')->sole()->meta['source']);

        Http::assertSent(fn (Request $r) => $r['action'] === 'GetClientsDetails' && (int) $r['clientid'] === 42
            && $r['identifier'] === 'api-id' && $r['responsetype'] === 'json');
    }

    public function test_link_by_whmcs_id_reports_unknown_clients_and_unreachable_whmcs(): void
    {
        $this->withApiCredentials($this->one);
        $conversation = $this->inbound();
        $admin = $this->admin();

        Http::fake(['*' => Http::sequence()
            ->push(['result' => 'error', 'message' => 'Client Not Found'])
            ->push('down', 503)]);
        $this->actingAs($admin)->postJson("/conversations/{$conversation->id}/link", [
            'installation_id' => $this->one->id, 'whmcs_client_id' => 99,
        ])->assertNotFound()->assertJsonPath('error.code', 'not_found');

        $response = $this->actingAs($admin)->postJson("/conversations/{$conversation->id}/link", [
            'installation_id' => $this->one->id, 'whmcs_client_id' => 98,
        ])->assertStatus(502)->assertJsonPath('error.code', 'whmcs_unavailable');
        $this->assertStringNotContainsString('api-secret', $response->getContent());

        $this->assertSame('unmatched', $conversation->refresh()->match_status);
        $this->assertSame(0, AuditLog::query()->where('action', 'contact_linked')->count());
    }

    // ---- search --------------------------------------------------------------------------------------

    public function test_search_is_scoped_to_visible_installations(): void
    {
        $this->makeClient($this->one, 1, '+263772222222');
        $this->makeClient($this->two, 2, '+263773333333');
        $agent = $this->agent([$this->one->id]);

        $this->getJson('/clients/search?q=jane')->assertUnauthorized();

        $results = $this->actingAs($agent)->getJson('/clients/search?q=jane')->assertOk()->json('results');
        $this->assertCount(1, $results);
        $this->assertSame($this->one->id, $results[0]['installation_id']);
        $this->assertSame('directory', $results[0]['source']);

        $this->actingAs($agent)->getJson('/clients/search?q=jane&installation_id='.$this->two->id)
            ->assertOk()->assertJsonCount(0, 'results')->assertJsonPath('fallback', false);

        $this->assertCount(2, $this->actingAs($this->admin())->getJson('/clients/search?q=jane')->json('results'));
    }

    public function test_search_matches_name_words_email_phone_digits_and_client_id(): void
    {
        $this->makeClient($this->one, 1234, '+263772222222');
        $admin = $this->admin();

        foreach (['Jane Doe', 'DOE', 'jane1234@example', '772222222', '1234'] as $q) {
            $this->assertCount(1, $this->actingAs($admin)->getJson('/clients/search?q='.urlencode($q))->json('results'), $q);
        }
        $this->actingAs($admin)->getJson('/clients/search?q=j')->assertStatus(422);
        // LIKE wildcards are literal.
        $this->assertCount(0, $this->actingAs($admin)->getJson('/clients/search?q='.urlencode('%_%'))->json('results'));
    }

    public function test_search_falls_back_to_the_external_api_when_the_directory_has_nothing(): void
    {
        $this->withApiCredentials($this->one);
        $this->withApiCredentials($this->two);
        Http::fake([
            'https://whmcs-1.example.test/*' => Http::response(['result' => 'success', 'totalresults' => 1, 'clients' => ['client' => [
                ['id' => 77, 'firstname' => 'Tendai', 'lastname' => 'Moyo', 'companyname' => 'Acme', 'email' => 'tendai@example.test', 'status' => 'Active'],
            ]]]),
            'https://whmcs-2.example.test/*' => Http::response('', 500),
        ]);

        $json = $this->actingAs($this->admin())->getJson('/clients/search?q=tendai')->assertOk()->json();

        $this->assertTrue($json['fallback']);
        $this->assertSame([$this->two->id], $json['unavailable']);
        $this->assertCount(1, $json['results']);
        $this->assertSame('whmcs', $json['results'][0]['source']);
        $this->assertSame(77, $json['results'][0]['whmcs_client_id']);
        $this->assertNull($json['results'][0]['client_id']);
        Http::assertSent(fn (Request $r) => $r['action'] === 'GetClients' && $r['search'] === 'tendai');
    }

    public function test_fallback_never_calls_installations_the_admin_cannot_see(): void
    {
        $this->withApiCredentials($this->one);
        $this->withApiCredentials($this->two);
        Http::fake(['*' => Http::response(['result' => 'success', 'clients' => ['client' => []]])]);

        $this->actingAs($this->agent([$this->one->id]))->getJson('/clients/search?q=nobody')->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://whmcs-1.example.test/'));
    }

    // ---- helpers -------------------------------------------------------------------------------------

    private function inbound(?WhatsappNumber $number = null): Conversation
    {
        $service = app(ConversationService::class);
        $conversation = $service->findOrCreate($number ?? $this->shared, $service->contactFor(self::WA_ID))['conversation'];
        $service->match($conversation);

        return $conversation->refresh();
    }

    private function admin(): Admin
    {
        return Admin::create(['email' => 'super@example.test', 'name' => 'Super', 'role' => 'super_admin', 'status' => 'active']);
    }

    /** @param list<int> $installations */
    private function agent(array $installations): Admin
    {
        $agent = Admin::create(['email' => 'agent@example.test', 'name' => 'Agent', 'role' => 'agent', 'status' => 'active']);
        $agent->installations()->sync($installations);

        return $agent;
    }

    private function withApiCredentials(Installation $installation): void
    {
        $installation->forceFill(['whmcs_api_identifier_enc' => 'api-id', 'whmcs_api_secret_enc' => 'api-secret'])->save();
    }
}
