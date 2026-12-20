<?php

namespace Tests\Feature;

use App\Domain\Admin\Admin;
use App\Domain\Contacts\WhmcsClient;
use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\Media;
use App\Domain\Conversations\MediaPresenter;
use App\Domain\Conversations\Message;
use App\Domain\Conversations\MessageStatusMachine;
use App\Domain\Integrations\Installation;
use App\Domain\Integrations\WhmcsApiClient;
use App\Domain\Webhooks\InboundMessageHandler;
use App\Domain\WhatsApp\FakeGateway;
use App\Domain\WhatsApp\WhatsAppGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\GatewayFixtures;
use Tests\TestCase;

/** 0.2.7: inline media in the inbox, media retry, contacts list, client profile, Sync now, installation delete. */
class InboxMediaContactsTest extends TestCase
{
    use GatewayFixtures, RefreshDatabase;

    private string $mediaRoot;

    private FakeGateway $gateway;

    /** @var array<string, mixed> */
    private array $whmcsClient = [];

    private ?string $whmcsError = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->mediaRoot = storage_path('framework/testing/media-'.Str::lower((string) Str::ulid()));
        config(['wagw.media.path' => $this->mediaRoot]);
        $this->gateway = new FakeGateway;
        $this->app->instance(WhatsAppGateway::class, $this->gateway);
        Http::fake(function (HttpRequest $request) {
            if ($this->whmcsError !== null) {
                return Http::response(['result' => 'error', 'message' => $this->whmcsError]);
            }

            return Http::response(match ((string) ($request['action'] ?? '')) {
                'GetClientsDetails' => ['result' => 'success', 'client' => $this->whmcsClient],
                'GetClients' => ['result' => 'success', 'totalresults' => 0, 'clients' => ['client' => []]],
                default => ['result' => 'success', 'totalresults' => 0],
            });
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->mediaRoot);
        parent::tearDown();
    }

    // ---- media ---------------------------------------------------------------------------------------

    public function test_presenter_picks_inline_kinds_and_safe_download_names(): void
    {
        $this->assertSame('image', MediaPresenter::kind('image/webp', 'sticker'));
        $this->assertSame('audio', MediaPresenter::kind(MediaPresenter::mime('audio/ogg; codecs=opus')));
        $this->assertSame('document', MediaPresenter::kind('audio/amr'), 'browsers cannot play AMR: offer a download');
        $this->assertSame('video', MediaPresenter::kind('video/mp4'));
        $this->assertSame('document', MediaPresenter::kind('video/3gpp'));
        $this->assertSame('document', MediaPresenter::kind('application/pdf'));

        $this->assertSame('evil.php', MediaPresenter::cleanFilename('../../evil.php'));
        $this->assertSame('report.pdf', MediaPresenter::cleanFilename("C:\\Users\\x\\re\u{202E}port.pdf"));
        $this->assertNull(MediaPresenter::cleanFilename(' .. '));
        $this->assertSame('1.5 MB', MediaPresenter::size(1572864));
        $this->assertSame('12 KB', MediaPresenter::size(12288));

        $media = new Media(['mime_type' => 'application/pdf', 'filename' => 'invoice.php']);
        $media->id = 9;
        $this->assertSame('invoice.php.pdf', MediaPresenter::downloadName($media), 'the extension always matches the stored type');
    }

    public function test_inbound_document_keeps_its_cleaned_file_name(): void
    {
        [, , $info] = InboundMessageHandler::parse(['type' => 'document', 'document' => [
            'id' => '123', 'mime_type' => 'application/pdf', 'filename' => '../Quote May.pdf',
        ]]);
        $this->assertSame('Quote May.pdf', $info['filename']);
        [, , $image] = InboundMessageHandler::parse(['type' => 'image', 'image' => ['id' => '124', 'filename' => 'x.jpg']]);
        $this->assertNull($image['filename']);
    }

    public function test_thread_shows_images_players_and_document_cards_and_serves_downloads(): void
    {
        $admin = $this->admin();
        $conv = $this->makeConversation($this->makeInstallation());
        $img = $this->storedMedia($conv, 'image', 'image/jpeg', 'JPEGDATA');
        $voice = $this->storedMedia($conv, 'audio', 'audio/ogg', 'OGGDATA');
        $doc = $this->storedMedia($conv, 'document', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'DOCX', 'Contract.docx');

        $page = $this->actingAs($admin)->get('/conversations/'.$conv->id)->assertOk();
        $page->assertSee('<img src="'.route('media.show', $img->id).'"', false);
        $page->assertSee('<audio controls preload="metadata" src="'.route('media.show', $voice->id).'"', false);
        $page->assertSee('Contract.docx')->assertSee('Word');
        $this->assertStringNotContainsString('style="', $page->getContent());

        $this->get('/media/'.$img->id)->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Content-Security-Policy', 'sandbox')
            ->assertHeader('Content-Disposition', 'inline; filename=media-'.$img->id.'.jpg');
        $this->get('/media/'.$img->id.'?download=1')->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename=media-'.$img->id.'.jpg');
        $this->assertStringStartsWith('attachment; filename=Contract.docx', (string) $this->get('/media/'.$doc->id)->headers->get('Content-Disposition'));
    }

    public function test_failed_download_can_be_retried_and_the_poll_reports_it(): void
    {
        $admin = $this->admin();
        $conv = $this->makeConversation($this->makeInstallation());
        $message = $this->inboundMessage($conv, 'image');
        $media = Media::create(['message_id' => $message->id, 'meta_media_id' => 'm-1', 'mime_type' => 'image/png', 'status' => 'failed', 'attempts' => 3]);

        $page = $this->actingAs($admin)->get('/conversations/'.$conv->id)->assertOk();
        $page->assertSee('could not be downloaded after 3 tries')->assertSee(route('media.retry', $media->id), false);

        $this->gateway->addMedia('m-1', 'PNGDATA', 'image/png');
        $this->postJson('/media/'.$media->id.'/retry')->assertOk()
            ->assertJsonPath('media.status', 'stored')
            ->assertJsonPath('media.kind', 'image');
        $this->assertSame('stored', $media->refresh()->status);

        $poll = $this->getJson('/dashboard/poll?since='.now()->subMinute()->format('Y-m-d H:i:s').'&conversation='.$conv->id.'&after='.$message->id)->assertOk();
        $this->assertSame($message->id, $poll->json('media.0.id'));
        $this->assertSame('stored', $poll->json('media.0.media.0.status'));

        // A stored file is not downloaded again.
        $this->postJson('/media/'.$media->id.'/retry')->assertStatus(409);
    }

    public function test_media_of_another_installation_is_not_found_for_an_agent(): void
    {
        $one = $this->makeInstallation('WHMCS-1');
        $two = $this->makeInstallation('WHMCS-2');
        $media = $this->storedMedia($this->makeConversation($two), 'image', 'image/jpeg', 'X');
        $agent = $this->admin('agent', [$one]);

        $this->actingAs($agent)->get('/media/'.$media->id)->assertForbidden();
        $this->actingAs($agent)->post('/media/'.$media->id.'/retry')->assertForbidden();
    }

    // ---- contacts ------------------------------------------------------------------------------------

    public function test_contacts_list_is_scoped_to_visible_installations_and_searchable(): void
    {
        $one = $this->makeInstallation('WHMCS-1');
        $two = $this->makeInstallation('WHMCS-2');
        $mine = $this->makeClient($one, 10, '+263771000010');
        $other = $this->makeClient($two, 20, '+263771000020');
        $other->forceFill(['first_name' => 'Hidden', 'email' => 'hidden@example.test'])->save();
        $agent = $this->admin('agent', [$one]);

        $this->actingAs($agent)->get('/contacts')->assertOk()
            ->assertSee('jane10@example.test')->assertDontSee('hidden@example.test');
        $this->actingAs($agent)->get('/contacts?q=771000010')->assertOk()->assertSee('jane10@example.test');
        $this->actingAs($agent)->get('/contacts?q=nobody')->assertOk()->assertSee('No clients match');
        $this->actingAs($agent)->get('/contacts?tab=whatsapp')->assertOk();

        $this->actingAs($agent)->get('/contacts/'.$mine->id)->assertOk()->assertSee('Sync now');
        $this->actingAs($agent)->get('/contacts/'.$other->id)->assertNotFound();
        $this->actingAs($agent)->post('/contacts/'.$other->id.'/sync')->assertNotFound();
    }

    public function test_sync_now_refreshes_details_but_never_consent_or_the_push_order(): void
    {
        $inst = $this->configured($this->makeInstallation());
        $client = $this->makeClient($inst, 42, '+263771000042');
        $pushedAt = now()->subDay()->startOfSecond();
        $client->forceFill(['whatsapp_e164' => '+263771000042', 'whatsapp_consent' => 'granted', 'synced_at' => $pushedAt])->save();
        $this->whmcsClient = ['id' => 42, 'firstname' => 'Janet', 'lastname' => 'Doe', 'companyname' => 'Acme',
            'email' => 'janet@example.test', 'countrycode' => 'ZW', 'phonenumber' => '0771 000 099', 'status' => 'Inactive'];

        $res = $this->actingAs($this->admin())->postJson('/contacts/'.$client->id.'/sync')->assertOk();
        $this->assertTrue($res->json('ok'));
        $this->assertContains('first_name', $res->json('changed'));

        $client->refresh();
        $this->assertSame(['Janet', 'Acme', 'janet@example.test', '+263771000099', 'Inactive'],
            [$client->first_name, $client->company, $client->email, $client->phone_e164, $client->client_status]);
        $this->assertSame(['+263771000042', 'granted'], [$client->whatsapp_e164, $client->whatsapp_consent]);
        $this->assertTrue($client->synced_at->equalTo($pushedAt), 'synced_at orders addon pushes and is left alone');
        $this->assertNotNull($client->api_synced_at);
        $this->assertTrue(DB::table('audit_logs')->where('action', 'client_synced')->exists());
    }

    public function test_sync_now_explains_why_it_failed(): void
    {
        $inst = $this->configured($this->makeInstallation());
        $client = $this->makeClient($inst, 42, '+263771000042');
        $this->whmcsError = 'Invalid IP 203.0.113.5';

        $res = $this->actingAs($this->admin())->postJson('/contacts/'.$client->id.'/sync')->assertStatus(422);
        $this->assertSame('ip_not_allowed', $res->json('reason'));
        $this->assertStringContainsString('API IP Access Restriction', $res->json('message'));
        $this->assertStringNotContainsString('203.0.113.5', $res->getContent(), 'WHMCS error text is never echoed');

        $this->assertSame('auth_failed', WhmcsApiClient::apiErrorCode('Authentication Failed'));
        $this->assertSame('api_error', WhmcsApiClient::apiErrorCode('Client Not Found'));

        $bare = $this->makeClient($this->makeInstallation('Bare'), 7, '+263771000007');
        $this->actingAs($this->admin())->post('/contacts/'.$bare->id.'/sync')
            ->assertRedirect('/contacts/'.$bare->id)->assertSessionHasErrors('sync');
    }

    // ---- installations -------------------------------------------------------------------------------

    public function test_deleting_an_installation_keeps_history_and_cancels_unsent_notifications(): void
    {
        $keep = $this->makeInstallation('Keep');
        $gone = $this->makeInstallation('Broken site');
        $client = $this->makeClient($gone, 5, '+263771000005');
        $conv = $this->makeConversation($gone);
        $conv->forceFill(['whmcs_client_ref_id' => $client->id])->save();
        $queued = $this->makeOutboundMessage($conv, 'queued');
        $inbound = $this->inboundMessage($conv, 'text');
        DB::table('notification_rules')->insert(['installation_id' => $gone->id, 'event_type' => 'invoice.paid', 'enabled' => 0, 'param_map' => '{}', 'updated_at' => now()]);
        $admin = $this->admin();

        $this->actingAs($admin)->post('/settings/installations/'.$gone->id.'/delete', ['confirm_name' => 'broken site'])
            ->assertRedirect('/settings/installations')->assertSessionHasErrors('confirm_name');
        $this->assertNotNull(Installation::query()->find($gone->id));

        $this->actingAs($admin)->post('/settings/installations/'.$gone->id.'/delete', ['confirm_name' => 'Broken site'])
            ->assertRedirect('/settings/installations')->assertSessionHas('status');

        $this->assertNull(Installation::query()->find($gone->id));
        $this->assertNotNull(Installation::query()->find($keep->id));
        $conv->refresh();
        $this->assertSame([null, null, 'unmatched'], [$conv->installation_id, $conv->whmcs_client_ref_id, $conv->match_status]);
        $this->assertNotNull(Message::query()->find($inbound->id), 'messages are kept');
        $this->assertSame(['failed', 'Installation deleted'], [$queued->refresh()->status, $queued->error_title]);
        $this->assertSame(0, WhmcsClient::query()->where('installation_id', $gone->id)->count());
        $this->assertSame(0, DB::table('notification_rules')->where('installation_id', $gone->id)->count());
        $this->assertTrue(DB::table('audit_logs')->where('action', 'installation_deleted')->exists());
    }

    public function test_only_super_admins_can_delete_installations(): void
    {
        $inst = $this->makeInstallation('X');
        $this->actingAs($this->admin('agent', [$inst]))
            ->post('/settings/installations/'.$inst->id.'/delete', ['confirm_name' => 'X'])->assertForbidden();
        $this->assertNotNull(Installation::query()->find($inst->id));
    }

    public function test_api_test_button_reports_the_reason(): void
    {
        $inst = $this->configured($this->makeInstallation('Site'));
        $this->actingAs($this->admin())->post('/settings/installations/'.$inst->id.'/test-api')
            ->assertSessionHas('status');
        $this->whmcsError = 'Authentication Failed';
        $this->actingAs($this->admin())->post('/settings/installations/'.$inst->id.'/test-api')
            ->assertSessionHasErrors('whmcs_api');
    }

    // ---- helpers -------------------------------------------------------------------------------------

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

    private function configured(Installation $inst): Installation
    {
        $inst->forceFill(['whmcs_api_identifier_enc' => 'api-id', 'whmcs_api_secret_enc' => 'api-secret'])->save();

        return $inst->refresh();
    }

    private function inboundMessage(Conversation $conv, string $type): Message
    {
        $message = new Message([
            'uuid' => (string) Str::uuid(),
            'conversation_id' => $conv->id,
            'installation_id' => $conv->installation_id,
            'direction' => 'in',
            'kind' => 'inbound',
            'type' => $type,
            'wamid' => 'wamid.'.Str::random(12),
        ]);
        $message->forceFill(MessageStatusMachine::initial('received'))->save();

        return $message->refresh();
    }

    private function storedMedia(Conversation $conv, string $type, string $mime, string $content, ?string $filename = null): Media
    {
        $message = $this->inboundMessage($conv, $type);
        $relative = 'test/'.$message->id.'.bin';
        File::ensureDirectoryExists($this->mediaRoot.'/test');
        file_put_contents($this->mediaRoot.'/'.$relative, $content);

        return Media::create([
            'message_id' => $message->id, 'meta_media_id' => 'id-'.$message->id, 'mime_type' => $mime, 'filename' => $filename,
            'file_size' => strlen($content), 'storage_path' => $relative, 'status' => 'stored', 'attempts' => 1,
        ]);
    }
}
