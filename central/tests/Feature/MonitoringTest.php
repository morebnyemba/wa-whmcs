<?php

namespace Tests\Feature;

use App\Domain\Admin\Admin;
use App\Domain\Audit\AuditLog;
use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\Message;
use App\Domain\Integrations\Installation;
use App\Domain\Monitoring\AlertEvaluator;
use App\Domain\Monitoring\HealthSnapshot;
use App\Domain\Monitoring\SystemStatus;
use App\Domain\Notifications\NotificationRule;
use App\Domain\Outbound\OutboundSender;
use App\Domain\Templates\MessageTemplate;
use App\Domain\Webhooks\TemplateStatusHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\GatewayFixtures;
use Tests\TestCase;

class MonitoringTest extends TestCase
{
    use GatewayFixtures, RefreshDatabase;

    private Installation $inst1;

    private Installation $inst2;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-16 12:00:00');
        config(['wagw.alerts.email' => 'ops@example.test', 'mail.default' => 'array', 'wagw.meta.messaging_limit' => 250]);

        $this->inst1 = $this->makeInstallation('WHMCS-One');
        $this->inst2 = $this->makeInstallation('WHMCS-Two');
        $this->healthy();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- helpers -----------------------------------------------------------------------------------------

    /** A system with no alert condition: fresh runner run, fresh heartbeats. */
    private function healthy(): void
    {
        SystemStatus::put('runner.last_success', ['at' => now()->subMinute()->toIso8601String(), 'duration_ms' => 1200]);
        foreach ([$this->inst1, $this->inst2] as $inst) {
            $inst->forceFill(['last_heartbeat_at' => now()->subMinutes(2), 'outbox_backlog' => 0])->save();
        }
    }

    private function admin(string $role = 'super_admin', array $installations = []): Admin
    {
        $admin = Admin::create([
            'email' => $role.Str::random(5).'@example.test', 'name' => ucfirst($role), 'role' => $role, 'status' => 'active',
        ]);
        if ($installations !== []) {
            $admin->installations()->attach(array_map(fn (Installation $i) => $i->id, $installations));
        }

        return $admin;
    }

    /** Test setup only: production code changes status through MessageStatusMachine. */
    private function message(Conversation $conv, string $status, array $attrs = []): Message
    {
        $message = $this->makeOutboundMessage($conv);
        $rank = ['queued' => 0, 'deferred' => 0, 'skipped' => 0, 'sending' => 1, 'unknown' => 1, 'accepted' => 2,
            'delivered' => 3, 'read' => 4, 'failed' => 9][$status];
        $message->forceFill(['status' => $status, 'status_rank' => $rank] + $attrs)->save();

        return $message->refresh();
    }

    private function template(string $status = 'APPROVED', string $name = 'invoice_created'): MessageTemplate
    {
        return MessageTemplate::create([
            'waba_id' => '1234567890', 'meta_template_id' => (string) random_int(1000, 999999), 'name' => $name,
            'language' => 'en', 'category' => 'UTILITY', 'meta_status' => $status, 'param_style' => 'positional',
            'components_json' => [], 'synced_at' => now(),
        ]);
    }

    private function alertTypes(): array
    {
        return array_column(app(AlertEvaluator::class)->evaluate(), 'type');
    }

    private function sentMail(): array
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()->all();
    }

    // ---- access and scope --------------------------------------------------------------------------------

    public function test_meta_card_says_not_used_yet_until_the_first_successful_call(): void
    {
        $this->actingAs($this->admin())->get('/monitoring')->assertOk()->assertSee('Not used yet');

        SystemStatus::put('meta.last_ok', ['at' => now()->toIso8601String()]);
        $this->actingAs($this->admin())->get('/monitoring')->assertOk()->assertSee('Connected')->assertDontSee('Not used yet');
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get('/monitoring')->assertRedirect('/login');
        $this->get('/notifications')->assertRedirect('/login');
        $this->post('/notifications/1/retry')->assertRedirect('/login');
    }

    public function test_super_admin_sees_everything_and_agents_see_only_their_installations(): void
    {
        $this->message($this->makeConversation($this->inst1), 'queued');
        $this->message($this->makeConversation($this->inst2), 'queued');
        $this->message($this->makeConversation($this->inst2), 'deferred');

        $this->actingAs($this->admin())->get('/monitoring')->assertOk()
            ->assertSee('WHMCS-One')->assertSee('WHMCS-Two')->assertSee('Unmatched conversations')
            ->assertDontSee('<script>', false)->assertDontSee('style="', false);

        $agent = $this->admin('agent', [$this->inst1]);
        $this->actingAs($agent)->get('/monitoring')->assertOk()
            ->assertSee('WHMCS-One')->assertDontSee('WHMCS-Two')->assertDontSee('Unmatched conversations');

        $scoped = HealthSnapshot::current($agent);
        $this->assertFalse($scoped['scope']['all']);
        $this->assertSame(1, $scoped['queue']['total']);
        $this->assertNull($scoped['webhooks']);
        $this->assertSame(3, HealthSnapshot::current()['queue']['total']);
    }

    public function test_notification_history_is_scoped_and_masks_phone_numbers(): void
    {
        $mine = $this->message($this->makeConversation($this->inst1), 'failed', ['error_code' => 131026, 'error_title' => 'Message undeliverable']);
        $theirs = $this->message($this->makeConversation($this->inst2), 'accepted');
        $waId = $mine->conversation->waContact->wa_id;

        $agent = $this->admin('agent', [$this->inst1]);
        $this->actingAs($agent)->get('/notifications')->assertOk()
            ->assertSee('data-message="'.$mine->id.'"', false)
            ->assertDontSee('data-message="'.$theirs->id.'"', false)
            ->assertSee('Message undeliverable')
            ->assertDontSee($waId)
            ->assertSee('•••'.substr($waId, -4));

        $this->actingAs($this->admin())->get('/notifications?status=accepted')->assertOk()
            ->assertSee('data-message="'.$theirs->id.'"', false)
            ->assertDontSee('data-message="'.$mine->id.'"', false);
    }

    // ---- accepted vs delivered vs read, billing ----------------------------------------------------------

    public function test_monitoring_separates_accepted_from_delivered_from_read(): void
    {
        $conv = $this->makeConversation($this->inst1);
        $this->message($conv, 'accepted', ['accepted_at' => now()->subHours(2), 'wamid' => 'wamid.a1']);
        $this->message($conv, 'accepted', ['accepted_at' => now()->subHours(3), 'wamid' => 'wamid.a2']);
        $this->message($conv, 'delivered', ['accepted_at' => now()->subHours(2), 'delivered_at' => now()->subHour(), 'wamid' => 'wamid.d1']);
        foreach (['wamid.r1', 'wamid.r2', 'wamid.r3'] as $wamid) {
            $this->message($conv, 'read', ['accepted_at' => now()->subHours(2), 'delivered_at' => now()->subHour(),
                'read_at' => now()->subMinutes(30), 'wamid' => $wamid]);
        }
        $this->message($conv, 'delivered', ['accepted_at' => now()->subDays(3), 'delivered_at' => now()->subDays(3), 'wamid' => 'wamid.old']);
        $this->message($conv, 'queued'); // never accepted: not part of delivery

        $d = HealthSnapshot::current()['delivery'];
        $this->assertSame(['total_accepted' => 6, 'accepted' => 2, 'delivered' => 1, 'read' => 3],
            array_intersect_key($d['24h'], array_flip(['total_accepted', 'accepted', 'delivered', 'read'])));
        $this->assertSame(6666, $d['24h']['delivered_rate_bp']);  // (1 + 3) / 6
        $this->assertSame(5000, $d['24h']['read_rate_bp']);
        $this->assertSame(7, $d['7d']['total_accepted']);
        $this->assertSame(2, $d['7d']['delivered']);

        $this->actingAs($this->admin())->get('/monitoring')->assertOk()
            ->assertSee('<td data-metric="accepted">2</td>', false)
            ->assertSee('<td data-metric="delivered">1</td>', false)
            ->assertSee('<td data-metric="read">3</td>', false);
    }

    public function test_monthly_billable_count_counts_each_billable_message_once_and_is_scoped(): void
    {
        $m1 = $this->message($this->makeConversation($this->inst1), 'read', ['wamid' => 'wamid.b1', 'accepted_at' => now()]);
        $m2 = $this->message($this->makeConversation($this->inst2), 'delivered', ['wamid' => 'wamid.b2', 'accepted_at' => now()]);
        $rows = [
            ['wamid.b1', $m1->id, 'delivered', now()->subDays(2), true, 'utility'],
            ['wamid.b1', $m1->id, 'read', now()->subDays(2), true, 'utility'],          // same message: counted once
            ['wamid.b2', $m2->id, 'delivered', now()->subDay(), true, 'marketing'],
            ['wamid.free', null, 'delivered', now()->subDay(), false, 'service'],      // not billable
            ['wamid.last', null, 'delivered', now()->subMonth(), true, 'utility'],     // previous month
        ];
        foreach ($rows as $i => [$wamid, $messageId, $status, $at, $billable, $category]) {
            DB::table('message_status_events')->insert([
                'message_id' => $messageId, 'wamid' => $wamid, 'status' => $status, 'occurred_at' => $at->format('Y-m-d H:i:s'),
                'pricing_category' => $category, 'billable' => $billable, 'webhook_event_id' => $i + 1,
            ]);
        }

        $billing = HealthSnapshot::current()['billing'];
        $this->assertSame('2026-12', $billing['month']);
        $this->assertSame(2, $billing['billable']);
        $this->assertSame(['marketing' => 1, 'utility' => 1], $billing['by_category']);

        $agent = $this->admin('agent', [$this->inst1]);
        $this->assertSame(1, HealthSnapshot::current($agent)['billing']['billable']);

        $this->actingAs($this->admin())->get('/monitoring')->assertOk()->assertSee('data-billable="2"', false);
    }

    // ---- alerts (§9.3) -----------------------------------------------------------------------------------

    public function test_a_healthy_system_has_no_alerts(): void
    {
        $this->assertSame([], $this->alertTypes());
    }

    public function test_runner_stalled(): void
    {
        SystemStatus::put('runner.last_success', ['at' => now()->subMinutes(9)->toIso8601String()]);
        $this->assertNotContains('runner_stalled', $this->alertTypes());

        SystemStatus::put('runner.last_success', ['at' => now()->subMinutes(11)->toIso8601String()]);
        $this->assertContains('runner_stalled', $this->alertTypes());

        SystemStatus::query()->whereKey('runner.last_success')->delete();
        $this->assertContains('runner_stalled', $this->alertTypes());
    }

    public function test_installation_silent_is_raised_per_installation(): void
    {
        $this->inst2->forceFill(['last_heartbeat_at' => now()->subMinutes(31)])->save();

        $alerts = app(AlertEvaluator::class)->evaluate();
        $silent = array_values(array_filter($alerts, fn ($a) => $a['type'] === 'installation_silent'));
        $this->assertCount(1, $silent);
        $this->assertSame('installation_silent:'.$this->inst2->id, $silent[0]['key']);
        $this->assertSame('page', $silent[0]['severity']);
        $this->assertStringContainsString('WHMCS-Two', $silent[0]['detail']);

        // Disabled installations are not expected to call in.
        $this->inst2->forceFill(['status' => 'disabled'])->save();
        $this->assertNotContains('installation_silent', $this->alertTypes());
    }

    public function test_meta_auth_failure_lasts_until_a_later_successful_call(): void
    {
        SystemStatus::put('meta.last_ok', ['at' => now()->subHour()->toIso8601String()]);
        SystemStatus::put(OutboundSender::TOKEN_ERROR_KEY, ['at' => now()->subMinutes(5)->toIso8601String(), 'code' => 190,
            'title' => 'Invalid OAuth access token', 'http_status' => 401]);
        SystemStatus::put(OutboundSender::PAUSE_KEY, ['until' => now()->addMinutes(10)->toIso8601String(), 'code' => 190, 'title' => 'x']);
        $this->assertContains('meta_auth_failure', $this->alertTypes());

        SystemStatus::put('meta.last_ok', ['at' => now()->toIso8601String()]);
        $this->assertNotContains('meta_auth_failure', $this->alertTypes());
    }

    public function test_failure_spike_needs_more_than_five_percent_of_at_least_twenty_sends(): void
    {
        $conv = $this->makeConversation($this->inst1);
        for ($i = 0; $i < 18; $i++) {
            $this->message($conv, 'accepted', ['accepted_at' => now()->subMinutes(10)]);
        }
        $this->message($conv, 'failed', ['failed_at' => now()->subMinutes(5), 'error_code' => 131026]);
        $this->assertNotContains('failure_spike', $this->alertTypes()); // 19 sends: below the minimum

        $this->message($conv, 'accepted', ['accepted_at' => now()->subMinutes(10)]);
        $this->assertNotContains('failure_spike', $this->alertTypes()); // 1 of 20 = 5 %: not above

        $this->message($conv, 'failed', ['failed_at' => now()->subMinutes(5), 'error_code' => 131026]);
        $this->assertContains('failure_spike', $this->alertTypes());    // 2 of 21

        $this->assertSame(21, HealthSnapshot::current()['failures']['sends']);
    }

    public function test_template_paused_or_disabled(): void
    {
        $tpl = $this->template('PAUSED');
        NotificationRule::create(['installation_id' => $this->inst1->id, 'event_type' => 'invoice.created', 'enabled' => false,
            'template_id' => $tpl->id, 'param_map' => [], 'updated_at' => now()]);
        $alerts = app(AlertEvaluator::class)->evaluate();
        $this->assertContains('template_paused', array_column($alerts, 'type'));

        $tpl->forceFill(['meta_status' => 'APPROVED'])->save();
        $this->assertNotContains('template_paused', $this->alertTypes());

        // A template webhook alert in the last 24 h raises it too.
        SystemStatus::put(TemplateStatusHandler::ALERT_KEY, ['at' => now()->subHour()->toIso8601String(), 'template_id' => $tpl->id,
            'name' => 'invoice_created', 'language' => 'en', 'status' => 'DISABLED', 'reason' => null, 'rules_disabled' => 1]);
        $this->assertContains('template_paused', $this->alertTypes());
    }

    public function test_messaging_limit_above_ninety_percent(): void
    {
        config(['wagw.meta.messaging_limit' => 10]);
        for ($i = 0; $i < 9; $i++) {
            $this->message($this->makeConversation($this->inst1), 'accepted', ['accepted_at' => now()->subHour()]);
        }
        $this->assertNotContains('messaging_limit', $this->alertTypes()); // 90 %: not above

        $this->message($this->makeConversation($this->inst1), 'accepted', ['accepted_at' => now()->subHour()]);
        $this->assertContains('messaging_limit', $this->alertTypes());
    }

    public function test_webhook_silence(): void
    {
        $this->message($this->makeConversation($this->inst1), 'accepted', ['accepted_at' => now()->subMinutes(30)]);
        $this->assertContains('webhook_silence', $this->alertTypes());

        DB::table('webhook_events')->insert(['payload_sha256' => str_repeat('a', 64), 'payload' => '{}', 'status' => 'processed',
            'next_attempt_at' => now(), 'received_at' => now()->subMinutes(20), 'processed_at' => now()->subMinutes(20)]);
        $this->assertNotContains('webhook_silence', $this->alertTypes());
    }

    public function test_dead_letters(): void
    {
        DB::table('webhook_events')->insert(['payload_sha256' => str_repeat('b', 64), 'payload' => '{}', 'status' => 'dead',
            'attempts' => 5, 'next_attempt_at' => now(), 'received_at' => now(), 'last_error' => 'RuntimeException: boom']);
        $this->assertContains('dead_letters', $this->alertTypes());

        $this->actingAs($this->admin())->get('/monitoring')->assertOk()->assertSee('RuntimeException: boom');
    }

    public function test_dead_letters_alert_reaches_scoped_agents_only_for_their_installations(): void
    {
        // Dead webhook delivery only: not attributable to an installation, so scoped agents do not see it.
        DB::table('webhook_events')->insert(['payload_sha256' => str_repeat('c', 64), 'payload' => '{}', 'status' => 'dead',
            'attempts' => 5, 'next_attempt_at' => now(), 'received_at' => now(), 'last_error' => 'RuntimeException: x']);
        app(AlertEvaluator::class)->run();
        $this->assertSame(['dead_letters'], array_column(AlertEvaluator::banner($this->admin()), 'type'));
        $this->assertSame([], AlertEvaluator::banner($this->admin('agent', [$this->inst1])));

        // A dead WHMCS event of installation 2 reaches agents of installation 2 only.
        DB::table('whmcs_events')->insert(['installation_id' => $this->inst2->id, 'event_key' => (string) Str::ulid(),
            'event_type' => 'invoice.created', 'schema_version' => 1, 'occurred_at' => now(), 'payload' => '{}',
            'status' => 'dead', 'attempts' => 5, 'next_attempt_at' => now(), 'received_at' => now()]);
        app(AlertEvaluator::class)->run();
        $this->assertSame([], AlertEvaluator::banner($this->admin('agent', [$this->inst1])));
        $this->assertSame(['dead_letters'], array_column(AlertEvaluator::banner($this->admin('agent', [$this->inst2])), 'type'));
    }

    public function test_outbox_backlog_by_size_or_age(): void
    {
        $this->inst1->forceFill(['outbox_backlog' => 501])->save();
        $this->assertContains('outbox_backlog', $this->alertTypes());

        $this->inst1->forceFill(['outbox_backlog' => 3])->save();
        $this->assertNotContains('outbox_backlog', $this->alertTypes()); // installation is new: nothing is an hour old

        Carbon::setTestNow(now()->addHours(2));
        $this->healthy();
        $this->inst1->forceFill(['outbox_backlog' => 3])->save();
        $this->assertContains('outbox_backlog', $this->alertTypes());    // pending and no event for over an hour
    }

    public function test_alerts_are_emailed_at_most_once_an_hour_per_alert(): void
    {
        SystemStatus::put('runner.last_success', ['at' => now()->subMinutes(20)->toIso8601String()]);
        $evaluator = app(AlertEvaluator::class);

        $first = $evaluator->run();
        $this->assertSame(['runner_stalled'], $first['emailed']);
        $this->assertCount(1, $this->sentMail());
        $mail = $this->sentMail()[0]->getOriginalMessage();
        $this->assertStringContainsString('Runner stalled', $mail->getSubject());
        $this->assertSame('ops@example.test', $mail->getTo()[0]->getAddress());

        Carbon::setTestNow(now()->addMinutes(30));
        $this->inst1->forceFill(['last_heartbeat_at' => now()])->save();
        $this->inst2->forceFill(['last_heartbeat_at' => now()])->save();
        $second = $evaluator->run();
        $this->assertSame([], $second['emailed']);
        $this->assertSame(['runner_stalled'], $second['suppressed']);

        // A different alert is not held back by the first one.
        $this->inst2->forceFill(['last_heartbeat_at' => now()->subHour()])->save();
        $third = $evaluator->run();
        $this->assertSame(['installation_silent:'.$this->inst2->id], $third['emailed']);
        $this->assertCount(2, $this->sentMail());

        Carbon::setTestNow(now()->addMinutes(31));
        $this->inst1->forceFill(['last_heartbeat_at' => now()])->save();
        $this->assertSame(['runner_stalled'], $evaluator->run()['emailed']); // installation_silent:2 still within its hour
        $this->assertCount(3, $this->sentMail());
    }

    public function test_no_email_without_recipient_and_the_command_refreshes_the_banner(): void
    {
        config(['wagw.alerts.email' => null]);
        SystemStatus::put('runner.last_success', ['at' => now()->subHour()->toIso8601String()]);

        $this->artisan('wagw:alerts')->assertSuccessful();
        $this->assertCount(0, $this->sentMail());
        $this->assertNull(SystemStatus::query()->find(AlertEvaluator::SENT_KEY)?->value['runner_stalled'] ?? null);

        $this->actingAs($this->admin())->get('/notifications')->assertOk()
            ->assertSee('Runner stalled')->assertSee('data-alerts="1"', false);
    }

    public function test_banner_hides_other_installations_alerts_from_agents(): void
    {
        $this->inst2->forceFill(['last_heartbeat_at' => now()->subHour()])->save();
        app(AlertEvaluator::class)->run();

        $this->assertCount(1, AlertEvaluator::banner($this->admin()));
        $this->assertSame([], AlertEvaluator::banner($this->admin('agent', [$this->inst1])));
        $this->assertCount(1, AlertEvaluator::banner($this->admin('agent', [$this->inst2])));
    }

    // ---- manual retry ------------------------------------------------------------------------------------

    public function test_failed_with_a_retryable_code_is_requeued_and_audited(): void
    {
        $tpl = $this->template();
        $message = $this->message($this->makeConversation($this->inst1), 'failed', ['template_id' => $tpl->id,
            'error_code' => 130429, 'error_title' => 'Rate limit hit', 'attempts' => 8, 'failed_at' => now()]);
        $admin = $this->admin('agent', [$this->inst1]);

        $this->actingAs($admin)->get('/notifications')->assertSee(route('notifications.retry', $message->id), false);
        $this->actingAs($admin)->post("/notifications/{$message->id}/retry")
            ->assertRedirect(route('notifications'))->assertSessionHas('status');

        $message->refresh();
        $this->assertSame('queued', $message->status);
        $this->assertSame(0, $message->status_rank);
        $this->assertSame(0, $message->attempts);
        $this->assertNull($message->error_code);
        $audit = AuditLog::query()->where('action', 'retry_requested')->sole();
        $this->assertSame($admin->id, (int) $audit->admin_id);
        $this->assertSame(['from' => 'failed', 'error_code' => 130429], $audit->meta);
    }

    public function test_deferred_is_brought_forward_without_changing_status(): void
    {
        $message = $this->message($this->makeConversation($this->inst1), 'deferred', ['next_attempt_at' => now()->addHour(),
            'error_code' => 130429]);

        $this->actingAs($this->admin())->post("/notifications/{$message->id}/retry")->assertSessionHas('status');

        $message->refresh();
        $this->assertSame('deferred', $message->status);
        $this->assertTrue($message->next_attempt_at->lte(now()));
    }

    public function test_ineligible_rows_are_not_retried(): void
    {
        $approved = $this->template();
        $paused = $this->template('PAUSED', 'paused_tpl');
        $conv = $this->makeConversation($this->inst1);
        $optedOut = $this->makeConversation($this->inst1);
        $optedOut->forceFill(['opted_out_at' => now()])->save();

        $cases = [
            'terminal code' => $this->message($conv, 'failed', ['template_id' => $approved->id, 'error_code' => 131026]),
            'no code (unknown twice / window closed)' => $this->message($conv, 'failed', ['template_id' => $approved->id, 'error_title' => 'window_closed: x']),
            'auth code' => $this->message($conv, 'failed', ['template_id' => $approved->id, 'error_code' => 190]),
            'accepted' => $this->message($conv, 'accepted', ['accepted_at' => now()]),
            'queued' => $this->message($conv, 'queued'),
            'opted out' => $this->message($optedOut, 'failed', ['template_id' => $approved->id, 'error_code' => 130429]),
            'template paused' => $this->message($conv, 'failed', ['template_id' => $paused->id, 'error_code' => 130429]),
        ];
        $admin = $this->admin();

        foreach ($cases as $label => $message) {
            $before = $message->status;
            $this->actingAs($admin)->post("/notifications/{$message->id}/retry")->assertSessionHasErrors('retry');
            $this->assertSame($before, $message->refresh()->status, $label);
        }
        $this->assertSame(0, AuditLog::query()->where('action', 'retry_requested')->count());
        $this->actingAs($admin)->get('/notifications')->assertDontSee('/retry', false);
    }

    public function test_retry_outside_the_admins_installations_is_forbidden(): void
    {
        $tpl = $this->template();
        $message = $this->message($this->makeConversation($this->inst2), 'failed', ['template_id' => $tpl->id, 'error_code' => 130429]);

        $this->actingAs($this->admin('agent', [$this->inst1]))->post("/notifications/{$message->id}/retry")->assertForbidden();
        $this->assertSame('failed', $message->refresh()->status);
        $this->post('/notifications/999999/retry')->assertNotFound();
    }
}
