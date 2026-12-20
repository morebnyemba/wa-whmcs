<?php

namespace Tests\Feature;

use App\Domain\Admin\Admin;
use App\Domain\Contacts\WaContact;
use App\Domain\Contacts\WhmcsClient;
use App\Domain\Conversations\Conversation;
use App\Domain\Integrations\Installation;
use App\Domain\Integrations\WhmcsApiClient;
use App\Domain\WhatsApp\WhatsappNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\GatewayFixtures;
use Tests\TestCase;

/** T-19: customer information panel (FR-12, §7.4, ADR-008). WHMCS is faked; no network. */
class CustomerPanelTest extends TestCase
{
    use GatewayFixtures, RefreshDatabase;

    private Installation $one;

    private Installation $two;

    private WhatsappNumber $shared;

    /** @var array<string, int> */
    private array $calls = [];

    private bool $whmcsDown = false;

    private ?int $httpStatus = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->one = $this->configured($this->makeInstallation('WHMCS-1'));
        $this->two = $this->configured($this->makeInstallation('WHMCS-2'));
        $this->shared = $this->makeSharedNumber();
        $this->fakeWhmcs();
    }

    // ---- access ------------------------------------------------------------------------------------

    public function test_guests_are_redirected_and_other_installations_are_forbidden(): void
    {
        $client = $this->client($this->two, 7, '+263771000007');
        $conv = $this->conversation($this->two, $client);

        $this->get('/conversations/'.$conv->id.'/customer')->assertRedirect('/login');
        $this->actingAs($this->admin('agent', [$this->one]))
            ->getJson('/conversations/'.$conv->id.'/customer')->assertForbidden();
        $this->assertSame([], $this->calls);
        $this->getJson('/conversations/999999/customer')->assertNotFound();
    }

    // ---- content -----------------------------------------------------------------------------------

    public function test_panel_shows_directory_fields_services_domains_unpaid_invoices_and_profile_link(): void
    {
        $client = $this->client($this->one, 42, '+263771000042');
        $conv = $this->conversation($this->one, $client);

        $res = $this->actingAs($this->admin('agent', [$this->one]))
            ->getJson('/conversations/'.$conv->id.'/customer')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $c = $res->json('clients.0');
        $this->assertSame('Jane Doe', $c['name']);
        $this->assertSame(['id' => $this->one->id, 'name' => 'WHMCS-1'], $c['installation']);
        $this->assertSame(42, $c['whmcs_client_id']);
        $this->assertSame('jane42@example.test', $c['email']);
        $this->assertSame('+263771000042', $c['phone']);
        $this->assertSame('Active', $c['status']);
        $this->assertSame('https://whmcs-1.example.test/admin/clientssummary.php?userid=42', $c['profile_url']);

        $w = $c['whmcs'];
        $this->assertTrue($w['available']);
        $this->assertSame([['id' => 11, 'product' => 'Starter Hosting', 'domain' => 'jane.example', 'status' => 'Active', 'billing_cycle' => 'Monthly', 'next_due_date' => '2027-01-05']], $w['services']);
        $this->assertSame([['id' => 21, 'domain' => 'jane.example', 'status' => 'Active', 'expiry_date' => '2027-03-01', 'next_due_date' => null]], $w['domains']);
        $this->assertCount(2, $w['invoices']);
        $this->assertSame(['minor' => 1250, 'currency' => 'USD', 'formatted' => '$12.50 USD'], $w['invoices'][0]['total']);
        $this->assertSame('INV-1001', $w['invoices'][0]['number']);
        $this->assertSame([['minor' => 101250, 'currency' => 'USD', 'formatted' => '$1,012.50 USD']], $w['unpaid_totals']);
        $this->assertTrue($w['services_more']);
        $this->assertFalse($w['domains_more']);

        // Money is integers, never floats, in the JSON itself.
        $this->assertStringContainsString('"minor":1250,', $res->getContent());
        // Allowlist: nothing outside the mapped fields leaves the server; no secrets either.
        foreach (['hunter2', 'srv1.internal', 'cpuser', 'internal note', 'api-identifier-1', 'api-secret-1'] as $leak) {
            $this->assertStringNotContainsString($leak, $res->getContent());
        }

        // The read commands, with the client id, and the unpaid filter for invoices.
        Http::assertSent(fn (HttpRequest $r) => $r['action'] === 'GetInvoices' && $r['userid'] == 42 && $r['status'] === 'Unpaid');
        Http::assertSent(fn (HttpRequest $r) => $r['action'] === 'GetClientsProducts' && $r['clientid'] == 42);
        Http::assertSent(fn (HttpRequest $r) => $r['action'] === 'GetClientsDomains' && $r['clientid'] == 42);
    }

    public function test_html_fallback_page_and_conversation_placeholder(): void
    {
        $client = $this->client($this->one, 42, '+263771000042');
        $conv = $this->conversation($this->one, $client);
        $admin = $this->admin();

        $this->actingAs($admin)->get('/conversations/'.$conv->id.'/customer')->assertOk()
            ->assertSee('Jane Doe')->assertSee('WHMCS-1')->assertSee('jane42@example.test')->assertSee('+263771000042')
            ->assertSee('Starter Hosting')->assertSee('jane.example')->assertSee('INV-1001')->assertSee('$1,012.50 USD')
            ->assertSee('clientssummary.php?userid=42', false)->assertDontSee('hunter2');

        $this->actingAs($admin)->get('/conversations/'.$conv->id)->assertOk()
            ->assertSee('id="customer-panel"', false)
            ->assertSee(route('conversations.customer', $conv->id), false)
            ->assertSee('assets/customer-panel.js', false);
    }

    public function test_admin_path_is_configurable(): void
    {
        config(['wagw.whmcs.admin_path' => '/secret-admin/']);
        $this->assertSame('https://whmcs-1.example.test/secret-admin/clientssummary.php?userid=5', WhmcsApiClient::profileUrl($this->one, 5));
    }

    // ---- cache -------------------------------------------------------------------------------------

    public function test_panel_is_cached_five_minutes_and_refresh_skips_the_cache(): void
    {
        $client = $this->client($this->one, 42, '+263771000042');
        $conv = $this->conversation($this->one, $client);
        $admin = $this->admin();

        $this->actingAs($admin)->getJson('/conversations/'.$conv->id.'/customer')->assertJsonPath('clients.0.whmcs.cached', false);
        $this->actingAs($admin)->getJson('/conversations/'.$conv->id.'/customer')->assertJsonPath('clients.0.whmcs.cached', true);
        $this->assertSame(['GetClientsProducts' => 1, 'GetClientsDomains' => 1, 'GetInvoices' => 1], $this->calls);
        $this->assertTrue(Cache::has('whmcs:'.$this->one->id.':client:42:panel'));

        $this->actingAs($admin)->getJson('/conversations/'.$conv->id.'/customer?refresh=1')->assertJsonPath('clients.0.whmcs.cached', false);
        $this->assertSame(['GetClientsProducts' => 2, 'GetClientsDomains' => 2, 'GetInvoices' => 2], $this->calls);

        $this->travel(301)->seconds();
        $this->actingAs($admin)->getJson('/conversations/'.$conv->id.'/customer')->assertJsonPath('clients.0.whmcs.cached', false);
        $this->assertSame(3, $this->calls['GetInvoices']);
    }

    public function test_a_new_event_for_the_client_invalidates_the_cache(): void
    {
        $client = $this->client($this->one, 42, '+263771000042');
        $conv = $this->conversation($this->one, $client);
        $admin = $this->admin();

        $this->actingAs($admin)->getJson('/conversations/'.$conv->id.'/customer');
        $this->event($this->two, 42);   // same WHMCS id, other installation: no effect
        $this->event($this->one, 43);   // other client: no effect
        $this->actingAs($admin)->getJson('/conversations/'.$conv->id.'/customer')->assertJsonPath('clients.0.whmcs.cached', true);
        $this->assertSame(1, $this->calls['GetInvoices']);

        $this->event($this->one, 42);
        $this->actingAs($admin)->getJson('/conversations/'.$conv->id.'/customer')->assertJsonPath('clients.0.whmcs.cached', false);
        $this->actingAs($admin)->getJson('/conversations/'.$conv->id.'/customer')->assertJsonPath('clients.0.whmcs.cached', true);
        $this->assertSame(2, $this->calls['GetInvoices']);
    }

    // ---- WHMCS down --------------------------------------------------------------------------------

    public function test_whmcs_down_gives_directory_only_panel_with_notice_and_is_not_cached(): void
    {
        $client = $this->client($this->one, 42, '+263771000042');
        $conv = $this->conversation($this->one, $client);
        $admin = $this->admin();
        $this->whmcsDown = true;

        $res = $this->actingAs($admin)->getJson('/conversations/'.$conv->id.'/customer')->assertOk();
        $this->assertSame('Jane Doe', $res->json('clients.0.name'));
        $this->assertSame(42, $res->json('clients.0.whmcs_client_id'));
        $this->assertNotNull($res->json('clients.0.profile_url'));
        $this->assertFalse($res->json('clients.0.whmcs.available'));
        $this->assertSame('unreachable', $res->json('clients.0.whmcs.reason'));
        $this->assertStringContainsString('could not be reached', $res->json('clients.0.whmcs.notice'));
        $this->assertArrayNotHasKey('services', $res->json('clients.0.whmcs'));
        $this->assertSame(['GetClientsProducts' => 2], $this->calls, 'one retry on a dropped connection, then stops at the first failed call');
        $this->assertFalse(Cache::has('whmcs:'.$this->one->id.':client:42:panel'));

        $this->actingAs($admin)->get('/conversations/'.$conv->id.'/customer')->assertOk()
            ->assertSee('could not be reached')->assertSee('jane42@example.test');

        $this->whmcsDown = false;
        $this->actingAs($admin)->getJson('/conversations/'.$conv->id.'/customer')->assertJsonPath('clients.0.whmcs.available', true);
    }

    public function test_http_error_and_missing_credentials_also_degrade_to_directory_only(): void
    {
        $this->httpStatus = 500;
        $conv = $this->conversation($this->one, $this->client($this->one, 42, '+263771000042'));
        $this->actingAs($this->admin())->getJson('/conversations/'.$conv->id.'/customer')
            ->assertOk()->assertJsonPath('clients.0.whmcs.reason', 'http_500');

        $bare = $this->makeInstallation('WHMCS-3');
        $conv3 = $this->conversation($bare, $this->client($bare, 9, '+263771000009'));
        $res = $this->actingAs($this->admin())->getJson('/conversations/'.$conv3->id.'/customer')->assertOk();
        $this->assertSame('not_configured', $res->json('clients.0.whmcs.reason'));
        $this->assertStringContainsString('are not set', $res->json('clients.0.whmcs.notice'));
        $this->assertSame('jane9@example.test', $res->json('clients.0.email'));
    }

    // ---- match states ------------------------------------------------------------------------------

    public function test_cross_installation_thread_shows_each_matched_client(): void
    {
        $waId = '263771000050';
        $a = $this->client($this->one, 50, '+'.$waId);
        $b = $this->client($this->two, 60, '+'.$waId);
        $conv = $this->conversation(null, null, ['wa_id' => $waId, 'match_status' => 'matched']);

        $res = $this->actingAs($this->admin('agent', [$this->one, $this->two]))
            ->getJson('/conversations/'.$conv->id.'/customer')->assertOk();
        $this->assertSame([50, 60], array_column($res->json('clients'), 'whmcs_client_id'));
        $this->assertSame(['WHMCS-1', 'WHMCS-2'], array_column(array_column($res->json('clients'), 'installation'), 'name'));
        $this->assertTrue($res->json('clients.0.whmcs.available'));
        $this->assertTrue($res->json('clients.1.whmcs.available'));
        $this->assertTrue(Cache::has('whmcs:'.$this->two->id.':client:60:panel'));

        // An agent of one installation cannot open a thread that involves both.
        $this->actingAs($this->admin('agent', [$this->one]))
            ->getJson('/conversations/'.$conv->id.'/customer')->assertForbidden();
        unset($a, $b);
    }

    public function test_ambiguous_thread_lists_candidates_from_the_directory_without_api_calls(): void
    {
        $waId = '263771000070';
        $this->client($this->one, 70, '+'.$waId);
        $this->client($this->one, 71, '+'.$waId);
        $this->client($this->two, 72, '+'.$waId); // other installation: not shown for an installation-1 thread
        $conv = $this->conversation($this->one, null, ['wa_id' => $waId, 'match_status' => 'ambiguous']);

        $res = $this->actingAs($this->admin())->getJson('/conversations/'.$conv->id.'/customer')->assertOk();
        $this->assertSame([70, 71], array_column($res->json('clients'), 'whmcs_client_id'));
        $this->assertNull($res->json('clients.0.whmcs'));
        $this->assertStringContainsString('Several WHMCS clients match', $res->json('notice'));
        $this->assertSame([], $this->calls);
    }

    public function test_unmatched_thread_shows_a_notice_only(): void
    {
        $conv = $this->conversation($this->one, null, ['match_status' => 'unmatched']);

        $res = $this->actingAs($this->admin())->getJson('/conversations/'.$conv->id.'/customer')->assertOk();
        $this->assertSame([], $res->json('clients'));
        $this->assertStringContainsString('No WHMCS client is linked', $res->json('notice'));
        $this->assertSame([], $this->calls);
    }

    // ---- money and documentation --------------------------------------------------------------------

    public function test_money_parsing_uses_integer_minor_units(): void
    {
        $this->assertSame(1250, WhmcsApiClient::toMinor('12.50', 'USD'));
        $this->assertSame(1250, WhmcsApiClient::toMinor('12.5', 'USD'));
        $this->assertSame(123450, WhmcsApiClient::toMinor('1,234.50', 'USD'));
        $this->assertSame(-300, WhmcsApiClient::toMinor('-3', 'USD'));
        $this->assertSame(1000, WhmcsApiClient::toMinor('1000', 'JPY'));
        $this->assertSame(1235, WhmcsApiClient::toMinor('1.2345', 'KWD'));
        $this->assertSame(1001, WhmcsApiClient::toMinor('10.005', 'USD'));
        $this->assertSame(0, WhmcsApiClient::toMinor('0.00', 'USD'));
        $this->assertNull(WhmcsApiClient::toMinor('abc', 'USD'));
        $this->assertNull(WhmcsApiClient::toMinor(null, 'USD'));
        $this->assertSame('1,000 JPY', WhmcsApiClient::money(1000, 'JPY')['formatted']);
        $this->assertSame('0.05 USD', WhmcsApiClient::money(5, 'USD')['formatted']);
    }

    public function test_read_only_api_role_is_documented(): void
    {
        $doc = base_path('../docs/runbooks/whmcs-api-role.md');
        $this->assertFileExists($doc);
        $text = (string) file_get_contents($doc);
        foreach (WhmcsApiClient::READ_COMMANDS as $command) {
            $this->assertStringContainsString('`'.$command.'`', $text);
        }
        $this->assertStringContainsString('IP', $text);
    }

    // ---- helpers -----------------------------------------------------------------------------------

    private function fakeWhmcs(): void
    {
        Http::fake(function (HttpRequest $request) {
            $action = (string) ($request['action'] ?? '');
            $this->calls[$action] = ($this->calls[$action] ?? 0) + 1;
            if ($this->whmcsDown) {
                throw new ConnectionException('Connection timed out');
            }
            if ($this->httpStatus !== null) {
                return Http::response('oops', $this->httpStatus);
            }

            return Http::response(match ($action) {
                'GetClientsProducts' => ['result' => 'success', 'totalresults' => 3, 'products' => ['product' => [[
                    'id' => 11, 'name' => 'Starter Hosting', 'groupname' => 'Hosting', 'domain' => 'jane.example', 'status' => 'Active',
                    'billingcycle' => 'Monthly', 'nextduedate' => '2027-01-05', 'recurringamount' => '5.00',
                    'username' => 'cpuser', 'password' => 'hunter2', 'serverhostname' => 'srv1.internal', 'notes' => 'internal note',
                ]]]],
                'GetClientsDomains' => ['result' => 'success', 'totalresults' => 1, 'domains' => ['domain' => [[
                    'id' => 21, 'domainname' => 'jane.example', 'status' => 'Active', 'expirydate' => '2027-03-01',
                    'nextduedate' => '0000-00-00', 'notes' => 'internal note',
                ]]]],
                'GetInvoices' => ['result' => 'success', 'totalresults' => 2, 'invoices' => ['invoice' => [
                    ['id' => 1001, 'invoicenum' => 'INV-1001', 'date' => '2026-12-01', 'duedate' => '2026-12-10', 'total' => '12.50',
                        'status' => 'Unpaid', 'currencycode' => 'USD', 'currencyprefix' => '$', 'currencysuffix' => 'USD', 'notes' => 'internal note'],
                    ['id' => 1002, 'invoicenum' => '', 'date' => '2026-12-02', 'duedate' => '2026-12-12', 'total' => '1000.00',
                        'status' => 'Unpaid', 'currencycode' => 'USD', 'currencyprefix' => '$', 'currencysuffix' => 'USD'],
                ]]],
                default => ['result' => 'error', 'message' => 'unexpected'],
            });
        });
    }

    private function configured(Installation $inst): Installation
    {
        $n = $inst->id;
        $inst->forceFill(['whmcs_api_identifier_enc' => 'api-identifier-'.$n, 'whmcs_api_secret_enc' => 'api-secret-'.$n])->save();

        return $inst->refresh();
    }

    private function client(Installation $inst, int $whmcsId, string $phone): WhmcsClient
    {
        return $this->makeClient($inst, $whmcsId, $phone)->refresh();
    }

    /** @param  array<string, mixed>  $o */
    private function conversation(?Installation $inst, ?WhmcsClient $client, array $o = []): Conversation
    {
        $contact = WaContact::create(['wa_id' => $o['wa_id'] ?? ltrim((string) $client?->phone_e164, '+') ?: (string) random_int(10 ** 11, 10 ** 12 - 1)]);

        return Conversation::create([
            'whatsapp_number_id' => $this->shared->id,
            'wa_contact_id' => $contact->id,
            'installation_id' => $inst?->id,
            'whmcs_client_ref_id' => $client?->id,
            'match_status' => $o['match_status'] ?? ($client ? 'matched' : 'unmatched'),
            'last_message_at' => now(),
        ])->refresh();
    }

    private function admin(string $role = 'super_admin', array $installations = []): Admin
    {
        $admin = Admin::create([
            'email' => $role.Str::random(6).'@example.test', 'name' => ucfirst($role), 'role' => $role, 'status' => 'active',
        ]);
        if ($installations !== []) {
            $admin->installations()->attach(array_map(fn (Installation $i) => $i->id, $installations));
        }

        return $admin;
    }

    private function event(Installation $inst, int $whmcsClientId): void
    {
        DB::table('whmcs_events')->insert([
            'installation_id' => $inst->id,
            'event_key' => (string) Str::ulid(),
            'event_type' => 'invoice.paid',
            'schema_version' => 1,
            'occurred_at' => now(),
            'payload' => json_encode(['client' => ['id' => $whmcsClientId, 'first_name' => 'Jane', 'last_name' => 'Doe', 'email' => 'x@example.test', 'status' => 'Active'], 'subject' => []]),
            'status' => 'processed',
            'next_attempt_at' => now(),
            'received_at' => now(),
        ]);
    }
}
