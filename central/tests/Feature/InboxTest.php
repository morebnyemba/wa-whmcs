<?php

namespace Tests\Feature;

use App\Domain\Admin\Admin;
use App\Domain\Audit\AuditLog;
use App\Domain\Contacts\WaContact;
use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\ConversationService;
use App\Domain\Conversations\Inbox;
use App\Domain\Conversations\Media;
use App\Domain\Conversations\Message;
use App\Domain\Conversations\MessageStatusMachine;
use App\Domain\Integrations\Installation;
use App\Domain\WhatsApp\WhatsappNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\GatewayFixtures;
use Tests\TestCase;

/** T-17: inbox, conversation view, polling, read/unread/archive, media (FR-10, FR-11, FR-13, §9.4, ADR-010). */
class InboxTest extends TestCase
{
    use GatewayFixtures, RefreshDatabase;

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

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('framework/testing/media-t17'));
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- access ------------------------------------------------------------------------------------

    public function test_guests_are_redirected_to_login(): void
    {
        $conv = $this->conversation($this->one);

        $this->get('/inbox')->assertRedirect('/login');
        $this->get('/dashboard/poll')->assertRedirect('/login');
        $this->get('/conversations/'.$conv->id)->assertRedirect('/login');
        $this->post('/conversations/'.$conv->id.'/state', ['state' => 'read'])->assertRedirect('/login');
    }

    public function test_agent_sees_only_own_installation_and_not_unassigned_threads(): void
    {
        $mine = $this->conversation($this->one, ['profile' => 'Mine Person']);
        $other = $this->conversation($this->two, ['profile' => 'Other Person']);
        $unassigned = $this->conversation(null, ['profile' => 'Nobody Yet']);
        $agent = $this->admin('agent', [$this->one]);

        $this->assertSame([$mine->id], $this->listIds($agent));
        $this->actingAs($agent)->get('/inbox?installation='.$this->two->id)->assertForbidden();
        $this->actingAs($agent)->get('/conversations/'.$other->id)->assertForbidden();
        $this->actingAs($agent)->get('/conversations/'.$unassigned->id)->assertForbidden();

        $super = $this->admin();
        $this->assertEqualsCanonicalizing([$mine->id, $other->id, $unassigned->id], $this->listIds($super));
        $this->actingAs($super)->get('/inbox')->assertOk()
            ->assertSee('Mine Person')->assertSee('Other Person')->assertSee('Nobody Yet');
    }

    // ---- filters -------------------------------------------------------------------------------------

    public function test_filters_all_unread_read_unmatched_and_per_installation(): void
    {
        $unreadOne = $this->conversation($this->one, ['unread' => 2]);
        $readOne = $this->conversation($this->one);
        $unreadTwo = $this->conversation($this->two, ['unread' => 1]);
        $unmatched = $this->conversation(null, ['unread' => 1]);
        $ambiguous = $this->conversation(null, ['match_status' => 'ambiguous']);
        $archived = $this->conversation($this->one, ['archived' => true]);
        $admin = $this->admin();

        $this->assertEqualsCanonicalizing([$unreadOne->id, $readOne->id, $unreadTwo->id, $unmatched->id, $ambiguous->id], $this->listIds($admin));
        $this->assertEqualsCanonicalizing([$unreadOne->id, $unreadTwo->id, $unmatched->id], $this->listIds($admin, ['filter' => 'unread']));
        $this->assertEqualsCanonicalizing([$readOne->id, $ambiguous->id], $this->listIds($admin, ['filter' => 'read']));
        $this->assertEqualsCanonicalizing([$unmatched->id, $ambiguous->id], $this->listIds($admin, ['filter' => 'unmatched']));
        $this->assertEqualsCanonicalizing([$unreadOne->id, $readOne->id], $this->listIds($admin, ['installation' => $this->one->id]));
        $this->assertEqualsCanonicalizing([$unreadTwo->id], $this->listIds($admin, ['installation' => $this->two->id]));
        $this->assertEqualsCanonicalizing([$unreadOne->id], $this->listIds($admin, ['filter' => 'unread', 'installation' => $this->one->id]));
        $this->assertSame([$archived->id], $this->listIds($admin, ['filter' => 'archived']));
    }

    public function test_inbox_page_renders_filters_for_visible_installations_only(): void
    {
        $this->conversation($this->one, ['unread' => 3]);
        $agent = $this->admin('agent', [$this->one]);

        $html = $this->actingAs($agent)->get('/inbox?filter=unread')->assertOk()->getContent();

        foreach (['all', 'unread', 'read', 'unmatched', 'archived'] as $filter) {
            $this->assertStringContainsString('data-filter-link="'.$filter.'"', $html);
        }
        $this->assertStringContainsString('data-installation-link="'.$this->one->id.'"', $html);
        $this->assertStringNotContainsString('data-installation-link="'.$this->two->id.'"', $html);
        $this->assertStringContainsString('id="unread-total" data-count="3"', $html);
    }

    // ---- search --------------------------------------------------------------------------------------

    public function test_search_by_client_name_profile_name_and_email(): void
    {
        $client = $this->makeClient($this->one, 11, '+263771111111');
        $client->forceFill(['first_name' => 'Tendai', 'last_name' => 'Moyo', 'company' => 'Acme 100% Ltd'])->save();
        $linked = $this->conversation($this->one, ['client' => $client, 'wa_id' => '263771111111']);
        $profile = $this->conversation($this->two, ['profile' => 'Rudo Chikore']);
        $this->conversation($this->one, ['profile' => 'Somebody Else']);
        $admin = $this->admin();

        $this->assertSame([$linked->id], $this->listIds($admin, ['q' => 'tendai moyo']));
        $this->assertSame([$linked->id], $this->listIds($admin, ['q' => 'jane11@example']));
        $this->assertSame([$linked->id], $this->listIds($admin, ['q' => '100%']));
        $this->assertSame([$profile->id], $this->listIds($admin, ['q' => 'Chikore']));
        $this->assertSame([], $this->listIds($admin, ['q' => 'nobody-at-all']));
    }

    public function test_search_finds_cross_installation_thread_by_client_name_through_the_phone(): void
    {
        $a = $this->makeClient($this->one, 21, '+263772222222');
        $a->forceFill(['first_name' => 'Farai'])->save();
        $this->makeClient($this->two, 22, '+263772222222');
        $cross = $this->conversation(null, ['wa_id' => '263772222222', 'match_status' => 'matched']);

        $this->assertSame([$cross->id], $this->listIds($this->admin(), ['q' => 'Farai']));
    }

    public function test_search_by_phone_in_several_formats(): void
    {
        $conv = $this->conversation($this->one, ['wa_id' => '263773333333']);
        $this->conversation($this->one, ['wa_id' => '263774444444']);
        $admin = $this->admin();

        foreach (['+263 77 333 3333', '263773333333', '+263-773-333-333', '3333333'] as $q) {
            $this->assertSame([$conv->id], $this->listIds($admin, ['q' => $q]), $q);
        }
    }

    public function test_search_by_message_content_and_like_wildcards_are_literal(): void
    {
        $conv = $this->conversation($this->one);
        $this->inbound($conv, 'My invoice number 4521 is still unpaid');
        $other = $this->conversation($this->one);
        $this->inbound($other, 'Thanks for the quick help');
        $admin = $this->admin();

        $this->assertSame([$conv->id], $this->listIds($admin, ['q' => 'invoice unpaid']));
        $this->assertSame([$other->id], $this->listIds($admin, ['q' => 'quick']));
        $this->assertSame([], $this->listIds($admin, ['q' => '%_%']));

        $this->actingAs($admin)->get('/inbox?q=invoice')->assertOk()->assertSee('data-id="'.$conv->id.'"', false)
            ->assertDontSee('data-id="'.$other->id.'"', false);
    }

    public function test_search_never_reveals_other_installations(): void
    {
        $hidden = $this->conversation($this->two, ['profile' => 'Hidden Customer']);
        $this->inbound($hidden, 'secret words here');
        $agent = $this->admin('agent', [$this->one]);

        $this->assertSame([], $this->listIds($agent, ['q' => 'Hidden']));
        $this->assertSame([], $this->listIds($agent, ['q' => 'secret words']));
    }

    // ---- keyset pagination -------------------------------------------------------------------------

    public function test_keyset_pagination_walks_all_rows_once_even_with_equal_timestamps(): void
    {
        $same = now()->subHour()->startOfSecond();
        $ids = [];
        for ($i = 0; $i < 35; $i++) {
            $ids[] = $this->conversation($this->one, ['last_message_at' => $i < 10 ? $same : now()->subMinutes($i)])->id;
        }
        $admin = $this->admin();
        $inbox = app(Inbox::class);

        $first = $inbox->page($admin, []);
        $this->assertCount(Inbox::PAGE_SIZE, $first['conversations']);
        $this->assertNotNull($first['next_cursor']);
        $second = $inbox->page($admin, ['cursor' => $first['next_cursor']]);
        $this->assertCount(5, $second['conversations']);
        $this->assertNull($second['next_cursor']);

        $seen = $first['conversations']->pluck('id')->merge($second['conversations']->pluck('id'))->map(fn ($id) => (int) $id)->all();
        $this->assertCount(35, array_unique($seen));
        $this->assertEqualsCanonicalizing($ids, $seen);

        // Newest first, ties broken by id descending.
        $times = $first['conversations']->map(fn (Conversation $c) => $c->last_message_at->timestamp.'-'.str_pad((string) $c->id, 6, '0', STR_PAD_LEFT))->all();
        $sorted = $times;
        rsort($sorted);
        $this->assertSame($sorted, $times);

        $html = $this->actingAs($admin)->get('/inbox')->assertOk()->getContent();
        $this->assertStringContainsString('rel="next"', $html);
        $this->assertStringContainsString('cursor='.$first['next_cursor'], $html);
        $this->actingAs($admin)->get('/inbox?cursor='.$first['next_cursor'])->assertOk()->assertDontSee('rel="next"', false);
        $this->actingAs($admin)->get('/inbox?cursor=garbage!!')->assertOk();
    }

    // ---- conversation view: window and ticks --------------------------------------------------------

    public function test_conversation_shows_open_window_with_countdown_and_marks_read(): void
    {
        Carbon::setTestNow('2026-12-16 12:00:00');
        $conv = $this->conversation($this->one, ['unread' => 2, 'last_inbound_at' => now()->subHours(20)]);
        $this->inbound($conv, 'Hello there');

        $html = $this->actingAs($this->admin())->get('/conversations/'.$conv->id)->assertOk()->getContent();

        $this->assertStringContainsString('data-open="1"', $html);
        $this->assertStringContainsString('data-seconds-left="14400"', $html);
        $this->assertStringContainsString('04:00:00', $html);
        $this->assertStringContainsString('data-expires-at="2026-12-16T16:00:00', $html);
        $this->assertStringContainsString('Hello there', $html);
        $this->assertSame(0, (int) $conv->fresh()->unread_count);
    }

    public function test_conversation_shows_closed_window_when_expired_or_never_opened(): void
    {
        $expired = $this->conversation($this->one, ['last_inbound_at' => now()->subHours(25)]);
        $never = $this->conversation($this->one);
        $admin = $this->admin();

        $this->actingAs($admin)->get('/conversations/'.$expired->id)->assertOk()
            ->assertSee('data-open="0"', false)->assertSee('Customer service window closed')->assertSee('Only approved templates');
        $this->actingAs($admin)->get('/conversations/'.$never->id)->assertOk()
            ->assertSee('data-open="0"', false)->assertSee('has not written yet');
    }

    public function test_delivery_ticks_distinguish_accepted_delivered_and_read(): void
    {
        $conv = $this->conversation($this->one);
        $accepted = $this->outbound($conv, 'accepted');
        $delivered = $this->outbound($conv, 'delivered');
        $read = $this->outbound($conv, 'read');
        $failed = $this->outbound($conv, 'failed');
        $queued = $this->outbound($conv, 'queued');

        $html = $this->actingAs($this->admin())->get('/conversations/'.$conv->id)->assertOk()->getContent();

        $this->assertStringContainsString('data-tick="sent" data-status="accepted"', $html);
        $this->assertStringContainsString('data-tick="delivered" data-status="delivered"', $html);
        $this->assertStringContainsString('data-tick="read" data-status="read"', $html);
        $this->assertStringContainsString('data-tick="failed" data-status="failed"', $html);
        $this->assertStringContainsString('data-tick="pending" data-status="queued"', $html);
        $this->assertSame(['sent', 'delivered', 'read'], array_map(fn ($s) => Inbox::tick($s)['tick'], ['accepted', 'delivered', 'read']));
        $this->assertNotSame(Inbox::tick('accepted')['label'], Inbox::tick('delivered')['label']);

        $css = (string) file_get_contents(public_path('assets/app.css'));
        foreach (['sent', 'delivered', 'read'] as $tick) {
            $this->assertStringContainsString('.tick[data-tick="'.$tick.'"]::before', $css);
        }
        unset($accepted, $delivered, $read, $failed, $queued);
    }

    public function test_thread_pages_backwards_by_id(): void
    {
        $conv = $this->conversation($this->one);
        $messages = [];
        for ($i = 0; $i < Inbox::THREAD_PAGE_SIZE + 5; $i++) {
            $messages[] = $this->inbound($conv, 'msg '.$i);
        }
        $inbox = app(Inbox::class);

        $latest = $inbox->thread($admin = $this->admin(), $conv);
        $this->assertCount(Inbox::THREAD_PAGE_SIZE, $latest['messages']);
        $this->assertSame($messages[5]->id, $latest['messages']->first()->id);
        $this->assertSame(end($messages)->id, $latest['messages']->last()->id);
        $this->assertSame($messages[5]->id, $latest['older_cursor']);

        $older = $inbox->thread($admin, $conv, $latest['older_cursor']);
        $this->assertCount(5, $older['messages']);
        $this->assertNull($older['older_cursor']);

        $this->actingAs($this->admin())->get('/conversations/'.$conv->id.'?before='.$latest['older_cursor'])
            ->assertOk()->assertSee('data-live="0"', false)->assertSee('msg 0');
    }

    // ---- read / unread / archive ---------------------------------------------------------------------

    public function test_state_changes_read_unread_archive_unarchive(): void
    {
        $conv = $this->conversation($this->one, ['unread' => 3]);
        $admin = $this->admin('agent', [$this->one]);
        $url = '/conversations/'.$conv->id.'/state';

        $this->actingAs($admin)->postJson($url, ['state' => 'read'])->assertOk()
            ->assertJsonPath('changed', true)->assertJsonPath('conversation.unread_count', 0);
        $this->actingAs($admin)->postJson($url, ['state' => 'unread'])->assertOk()->assertJsonPath('conversation.unread_count', 1);
        $this->actingAs($admin)->postJson($url, ['state' => 'unread'])->assertOk()->assertJsonPath('changed', false);

        $this->actingAs($admin)->post($url, ['state' => 'archive'])->assertRedirect(route('inbox'));
        $this->assertNotNull($conv->fresh()->archived_at);
        $this->assertSame([], $this->listIds($admin));
        $this->assertSame([$conv->id], $this->listIds($admin, ['filter' => 'archived']));

        $this->actingAs($admin)->post($url, ['state' => 'unarchive'])->assertRedirect(route('conversations.show', $conv->id));
        $this->assertNull($conv->fresh()->archived_at);

        $audit = AuditLog::query()->where('subject_id', $conv->id)->orderBy('id')->pluck('action')->all();
        $this->assertSame(['conversation_archived', 'conversation_unarchived'], $audit);
        $this->assertSame($this->one->id, (int) AuditLog::query()->where('action', 'conversation_archived')->value('installation_id'));

        $this->actingAs($admin)->postJson($url, ['state' => 'explode'])->assertStatus(422);
    }

    public function test_state_change_is_forbidden_outside_visible_installations(): void
    {
        $conv = $this->conversation($this->two, ['unread' => 1]);
        $agent = $this->admin('agent', [$this->one]);

        $this->actingAs($agent)->postJson('/conversations/'.$conv->id.'/state', ['state' => 'archive'])->assertForbidden();
        $this->actingAs($agent)->postJson('/conversations/'.$conv->id.'/state', ['state' => 'read'])->assertForbidden();
        $this->assertNull($conv->fresh()->archived_at);
        $this->assertSame(1, (int) $conv->fresh()->unread_count);
    }

    public function test_new_inbound_message_unarchives_through_the_service(): void
    {
        $conv = $this->conversation($this->one, ['archived' => true]);
        app(ConversationService::class)->recordInbound($conv, now(), 'back again');

        $this->assertSame([$conv->id], $this->listIds($this->admin()));
    }

    // ---- poll ------------------------------------------------------------------------------------------

    public function test_poll_returns_changes_since_cursor_scoped_to_the_admin(): void
    {
        Carbon::setTestNow('2026-12-16 10:00:00');
        $old = $this->conversation($this->one);
        $mine = $this->conversation($this->one);
        $hidden = $this->conversation($this->two);
        $agent = $this->admin('agent', [$this->one]);
        $cursor = '2026-12-16 10:00:05';

        Carbon::setTestNow('2026-12-16 10:00:10');
        app(ConversationService::class)->recordInbound($mine, now(), 'new message');
        app(ConversationService::class)->recordInbound($hidden, now(), 'hidden message');

        $res = $this->actingAs($agent)->getJson('/dashboard/poll?since='.urlencode($cursor))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $ids = array_column($res->json('conversations'), 'id');

        $this->assertSame([$mine->id], $ids);
        $this->assertSame('new message', $res->json('conversations.0.preview'));
        $this->assertSame(1, $res->json('unread_total'));
        $this->assertSame('2026-12-16 10:00:10', $res->json('cursor'));
        $this->assertNotContains($old->id, $ids);
        $this->assertLessThan(20 * 1024, strlen((string) $res->getContent()));

        // Cursor is inclusive: polling again with the returned cursor still sees same-second changes.
        $this->actingAs($agent)->getJson('/dashboard/poll?since='.urlencode($res->json('cursor')))->assertOk()
            ->assertJsonPath('conversations.0.id', $mine->id);
    }

    public function test_poll_overlaps_the_cursor_so_late_commits_are_not_missed(): void
    {
        Carbon::setTestNow('2026-12-16 10:00:10');
        $late = $this->conversation($this->one);
        $stale = $this->conversation($this->one);
        // A transaction stamped updated_at just before the cursor second but committed after that poll read.
        DB::table('conversations')->where('id', $late->id)->update(['updated_at' => '2026-12-16 10:00:09']);
        DB::table('conversations')->where('id', $stale->id)->update(['updated_at' => '2026-12-16 10:00:05']);

        $res = $this->actingAs($this->admin())->getJson('/dashboard/poll?since='.urlencode('2026-12-16 10:00:10'))->assertOk();
        $ids = array_column($res->json('conversations'), 'id');

        $this->assertContains($late->id, $ids);
        $this->assertNotContains($stale->id, $ids);
        $this->assertSame('2026-12-16 10:00:10', $res->json('cursor'));
    }

    public function test_poll_for_open_conversation_returns_new_messages_statuses_and_window(): void
    {
        Carbon::setTestNow('2026-12-16 10:00:00');
        $conv = $this->conversation($this->one, ['last_inbound_at' => now()->subHour()]);
        $out = $this->outbound($conv, 'accepted');
        $seen = $this->inbound($conv, 'first');
        $cursor = now()->format('Y-m-d H:i:s');

        Carbon::setTestNow('2026-12-16 10:00:20');
        $this->assertTrue(MessageStatusMachine::transition($out, 'delivered'));
        $new = $this->inbound($conv, 'second');
        $admin = $this->admin();

        $res = $this->actingAs($admin)
            ->getJson('/dashboard/poll?since='.urlencode($cursor).'&conversation='.$conv->id.'&after='.$seen->id)
            ->assertOk();

        $this->assertSame([$new->id], array_column($res->json('messages'), 'id'));
        $this->assertSame('second', $res->json('messages.0.body'));
        $this->assertSame([['id' => $out->id, 'status' => 'delivered', 'tick' => 'delivered', 'label' => 'Delivered']], $res->json('statuses'));
        $this->assertTrue($res->json('conversation.window.open'));
        $this->assertSame(23 * 3600 - 20, $res->json('conversation.window.seconds_left'));

        $agent = $this->admin('agent', [$this->two]);
        $this->actingAs($agent)->getJson('/dashboard/poll?conversation='.$conv->id)->assertForbidden();
        $this->actingAs($admin)->getJson('/dashboard/poll?conversation=999999')->assertNotFound();
        $this->actingAs($admin)->getJson('/dashboard/poll?since=not-a-date')->assertOk();
    }

    // ---- media ------------------------------------------------------------------------------------------

    public function test_media_is_served_only_to_admins_who_can_see_the_conversation(): void
    {
        config(['wagw.media.path' => storage_path('framework/testing/media-t17')]);
        File::ensureDirectoryExists(storage_path('framework/testing/media-t17/2026/12'));
        file_put_contents(storage_path('framework/testing/media-t17/2026/12/abc.jpg'), 'JPEGDATA');

        $conv = $this->conversation($this->one);
        $message = $this->inbound($conv, null, 'image');
        $stored = Media::create(['message_id' => $message->id, 'meta_media_id' => 'm1', 'mime_type' => 'image/jpeg',
            'storage_path' => '2026/12/abc.jpg', 'status' => 'stored']);
        $pending = Media::create(['message_id' => $message->id, 'meta_media_id' => 'm2', 'mime_type' => 'image/svg+xml',
            'status' => 'pending']);

        $res = $this->actingAs($this->admin('agent', [$this->one]))->get('/media/'.$stored->id)->assertOk();
        $this->assertSame('image/jpeg', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('inline', (string) $res->headers->get('Content-Disposition'));
        $this->assertStringContainsString('media-'.$stored->id.'.jpg', (string) $res->headers->get('Content-Disposition'));

        $this->actingAs($this->admin('agent', [$this->two]))->get('/media/'.$stored->id)->assertForbidden();
        $this->actingAs($this->admin())->get('/media/'.$pending->id)->assertNotFound();
        $this->actingAs($this->admin())->get('/media/999999')->assertNotFound();

        $html = $this->actingAs($this->admin())->get('/conversations/'.$conv->id)->getContent();
        $this->assertStringContainsString(route('media.show', $stored->id), $html);
    }

    // ---- front end: responsive, CSP-safe, poll backoff -------------------------------------------------

    public function test_pages_are_responsive_csp_safe_and_configure_visibility_aware_polling(): void
    {
        config(['wagw.dashboard.poll_interval_ms' => 10000, 'wagw.dashboard.poll_hidden_interval_ms' => 60000,
            'wagw.dashboard.poll_idle_pause_ms' => 1800000]);
        $conv = $this->conversation($this->one, ['profile' => '<script>alert(1)</script>']);
        $this->inbound($conv, '<img src=x onerror=alert(1)>');
        $admin = $this->admin();

        foreach (['/inbox', '/conversations/'.$conv->id] as $url) {
            $html = $this->actingAs($admin)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('name="viewport" content="width=device-width, initial-scale=1', $html);
            $this->assertStringContainsString('assets/app.js', $html);
            $this->assertStringContainsString('assets/app.css', $html);
            $this->assertStringContainsString('data-poll-interval="10000"', $html);
            $this->assertStringContainsString('data-poll-hidden-interval="60000"', $html);
            $this->assertStringContainsString('data-poll-idle-ms="1800000"', $html);
            $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)[^>]*>/i', $html, 'no inline scripts (CSP)');
            $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'no inline styles (CSP)');
            $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
            $this->assertStringNotContainsString('<img src=x', $html);
        }

        $js = (string) file_get_contents(public_path('assets/app.js'));
        $this->assertStringContainsString('visibilitychange', $js);
        $this->assertStringContainsString('document.hidden ? hiddenMs : visibleMs', $js);
        $this->assertStringContainsString('idleMs', $js);
        $this->assertStringContainsString('Math.pow(2, failures)', $js);
        $this->assertStringNotContainsString('innerHTML', $js);
        // Countdown is anchored to the server's seconds_left, not the client clock against expires_at.
        $this->assertStringContainsString("getAttribute('data-seconds-left')", $js);

        $css = (string) file_get_contents(public_path('assets/app.css'));
        $this->assertMatchesRegularExpression('/@media \(max-width: 480px\)/', $css);
        $this->assertStringContainsString('min-width: 0', $css);
    }

    public function test_long_chats_scroll_in_their_own_area_with_day_headings_and_menus_closed(): void
    {
        $conv = $this->conversation($this->one);
        $old = $this->inbound($conv, 'from yesterday');
        $old->forceFill(['created_at' => now()->subDay()])->save();
        $this->inbound($conv, 'first today');
        $this->inbound($conv, 'second today');

        $html = $this->actingAs($this->admin())->get('/conversations/'.$conv->id)->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'class="thread-day"'), 'one heading per day, not per message');
        $this->assertStringContainsString('<span>Yesterday</span>', $html);
        $this->assertStringContainsString('<span>Today</span>', $html);
        $this->assertStringContainsString('data-jump-latest hidden', $html);
        // The template list opens over the chat on demand, also when the window is closed.
        $this->assertMatchesRegularExpression('/<details class="composer-pop templates" id="template-picker" data-composer-pop>/', $html);

        // Without position: relative the hidden tick labels escape the scroller and the page grows with the chat.
        $css = (string) file_get_contents(public_path('assets/app.css'));
        $this->assertMatchesRegularExpression('/\.pane-chat \.thread-wrap \{ position: relative; height: 100%; overflow-y: auto;/', $css);
    }

    // ---- helpers ------------------------------------------------------------------------------------------

    /** @param  array<string, mixed>  $filters */
    private function listIds(Admin $admin, array $filters = []): array
    {
        return app(Inbox::class)->listQuery($admin, $filters)->pluck('conversations.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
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

    /** @param  array<string, mixed>  $o */
    private function conversation(?Installation $inst, array $o = []): Conversation
    {
        $contact = WaContact::create([
            'wa_id' => $o['wa_id'] ?? (string) random_int(10 ** 11, 10 ** 12 - 1),
            'profile_name' => $o['profile'] ?? null,
        ]);
        $client = $o['client'] ?? null;

        $conv = Conversation::create([
            'whatsapp_number_id' => $this->shared->id,
            'wa_contact_id' => $contact->id,
            'installation_id' => $inst?->id,
            'whmcs_client_ref_id' => $client?->id,
            'match_status' => $o['match_status'] ?? ($inst ? 'matched' : 'unmatched'),
            'last_message_at' => $o['last_message_at'] ?? now()->subMinutes(random_int(1, 500)),
            'last_inbound_at' => $o['last_inbound_at'] ?? null,
            'unread_count' => $o['unread'] ?? 0,
            'archived_at' => ! empty($o['archived']) ? now() : null,
        ]);

        return $conv->refresh();
    }

    private function inbound(Conversation $conv, ?string $body, string $type = 'text'): Message
    {
        $message = new Message([
            'uuid' => (string) Str::uuid(),
            'conversation_id' => $conv->id,
            'installation_id' => $conv->installation_id,
            'direction' => 'in',
            'kind' => 'inbound',
            'type' => $type,
            'body' => $body,
            'wamid' => 'wamid.'.Str::random(20),
        ]);
        $message->forceFill(MessageStatusMachine::initial('received'))->save();

        return $message->refresh();
    }

    /** Test setup only: production code changes status through MessageStatusMachine. */
    private function outbound(Conversation $conv, string $status): Message
    {
        $message = $this->makeOutboundMessage($conv);
        $message->forceFill(['status' => $status, 'status_rank' => MessageStatusMachine::RANK[$status],
            'kind' => 'reply', 'type' => 'text', 'body' => 'reply '.$status, 'wamid' => 'wamid.'.Str::random(20)])->save();

        return $message->refresh();
    }
}
