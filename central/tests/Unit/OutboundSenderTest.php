<?php

namespace Tests\Unit;

use App\Domain\Contacts\WaContact;
use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\Message;
use App\Domain\Conversations\MessageStatusMachine;
use App\Domain\Documents\InvoiceDocuments;
use App\Domain\Integrations\Installation;
use App\Domain\Monitoring\SystemStatus;
use App\Domain\Notifications\MessagingLimitGuard;
use App\Domain\Outbound\Lease;
use App\Domain\Outbound\OutboundSender;
use App\Domain\Webhooks\WebhookIntake;
use App\Domain\WhatsApp\FakeGateway;
use App\Domain\WhatsApp\SendResult;
use App\Domain\WhatsApp\WhatsAppGateway;
use App\Domain\WhatsApp\WhatsappNumber;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\GatewayFixtures;
use Tests\TestCase;

/**
 * T-13: outbound sender, unknown-outcome protocol, auth pause, messaging-limit guard and the wagw:run runner.
 * T-23 adds the 'hardening' group at the end: parallel runners, lease overrun, Meta timeout after write and Meta outage.
 */
class OutboundSenderTest extends TestCase
{
    use GatewayFixtures, RefreshDatabase;

    private FakeGateway $fake;

    private Installation $inst;

    private WhatsappNumber $number;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->fake = new FakeGateway;
        $this->app->instance(WhatsAppGateway::class, $this->fake);
        $this->inst = $this->makeInstallation();
        $this->number = $this->makeSharedNumber();
    }

    // ---- helpers -----------------------------------------------------------------------------------------

    private function sender(): OutboundSender
    {
        return $this->app->make(OutboundSender::class);
    }

    private function conversation(?string $lastInbound = null): Conversation
    {
        $conv = $this->makeConversation($this->inst, $this->number);
        if ($lastInbound !== null) {
            $conv->forceFill(['last_inbound_at' => now()->modify($lastInbound)])->save();
        }

        return $conv->refresh();
    }

    private function template(?Conversation $conv = null, int $priority = 5): Message
    {
        $message = $this->makeOutboundMessage($conv ?? $this->conversation(), 'queued', $priority);
        $message->forceFill([
            'template_params' => ['name' => 'invoice_paid', 'language' => 'en_US',
                'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'INV-1']]]]],
            'body' => 'Invoice INV-1 is paid',
            'next_attempt_at' => now(),
        ])->save();

        return $message->refresh();
    }

    private function text(Conversation $conv, string $body = 'Hello'): Message
    {
        $message = $this->makeOutboundMessage($conv);
        $message->forceFill(['kind' => 'reply', 'type' => 'text', 'body' => $body, 'next_attempt_at' => now()])->save();

        return $message->refresh();
    }

    /** A template that Meta accepted $hoursAgo hours ago (fixture; bypasses the sender on purpose). */
    private function sentTemplate(Conversation $conv, float $hoursAgo): Message
    {
        $message = $this->makeOutboundMessage($conv);
        $message->forceFill(['status' => 'accepted', 'status_rank' => 2, 'template_params' => null,
            'accepted_at' => now()->subMinutes((int) ($hoursAgo * 60)), 'wamid' => 'wamid.'.Str::random(16)])->save();

        return $message;
    }

    private function inbound(Conversation $conv, float $hoursAgo): void
    {
        $message = new Message([
            'uuid' => (string) Str::uuid(), 'conversation_id' => $conv->id, 'installation_id' => $conv->installation_id,
            'direction' => 'in', 'kind' => 'inbound', 'type' => 'text', 'body' => 'hi', 'priority' => 5,
        ]);
        $message->forceFill(MessageStatusMachine::initial('received'));
        $message->save();
        $message->forceFill(['created_at' => now()->subMinutes((int) ($hoursAgo * 60))])->save();
    }

    /** @return list<string> uuids in send order */
    private function sentUuids(): array
    {
        return array_column($this->fake->sent, 'biz_opaque_callback_data');
    }

    // ---- send and lease ----------------------------------------------------------------------------------

    public function test_a_queued_template_is_sent_with_its_uuid_and_becomes_accepted_not_delivered(): void
    {
        $message = $this->template();

        $stats = $this->sender()->drain();

        $this->assertSame(1, $stats['accepted']);
        $message->refresh();
        $this->assertSame('accepted', $message->status);
        $this->assertSame(2, $message->status_rank);
        $this->assertSame(FakeGateway::wamidFor($message->uuid, 1), $message->wamid);
        $this->assertNotNull($message->accepted_at);
        $this->assertNull($message->delivered_at);
        $this->assertNull($message->claim_token);
        $this->assertSame(1, $message->attempts);
        $sent = $this->fake->sent[0];
        $this->assertSame($message->uuid, $sent['biz_opaque_callback_data']);
        $this->assertSame($this->number->phone_number_id, $sent['phone_number_id']);
        $this->assertSame('invoice_paid', $sent['payload']['template']['name']);
        $this->assertNotNull(SystemStatus::query()->find('meta.last_ok'));
    }

    public function test_messages_are_claimed_in_priority_order(): void
    {
        $p5 = $this->template(priority: 5);
        $p1 = $this->template(priority: 1);
        $p9 = $this->template(priority: 9);
        $p2 = $this->template(priority: 2);
        $p1b = $this->template(priority: 1);

        $this->sender()->drain();

        $this->assertSame([$p1->uuid, $p1b->uuid, $p2->uuid, $p5->uuid, $p9->uuid], $this->sentUuids());
    }

    public function test_a_message_under_a_live_lease_is_never_sent_twice(): void
    {
        $message = $this->template();
        $other = Lease::claim('messages', ['queued', 'deferred'], 'sending', 10, 120, ['priority' => 'asc'], ['status_rank' => 1]);
        $this->assertSame([$message->id], $other['ids']);

        $stats = $this->sender()->drain();

        $this->assertSame(0, $stats['claimed']);
        $this->fake->assertNothingSent();
        $this->assertSame('sending', $message->fresh()->status);
    }

    public function test_two_sequential_drains_send_each_message_exactly_once(): void
    {
        foreach (range(1, 6) as $i) {
            $this->template();
        }

        $this->sender()->drain();
        $this->sender()->drain();

        $this->fake->assertSentCount(6);
        $this->assertSame(6, count(array_unique($this->sentUuids())));
        $this->assertSame(6, Message::query()->where('status', 'accepted')->count());
    }

    public function test_a_deferred_message_waits_for_next_attempt_at(): void
    {
        $message = $this->template();
        $message->forceFill(['status' => 'deferred', 'next_attempt_at' => now()->addMinutes(3)])->save();

        $this->sender()->drain();
        $this->fake->assertNothingSent();

        $this->travel(4)->minutes();
        $this->sender()->drain();
        $this->assertSame('accepted', $message->fresh()->status);
    }

    // ---- budget --------------------------------------------------------------------------------------------

    public function test_no_work_starts_after_the_deadline(): void
    {
        $this->template();

        $stats = $this->sender()->drain(deadline: microtime(true) - 1);

        $this->assertSame(0, $stats['claimed']);
        $this->fake->assertNothingSent();
    }

    public function test_claimed_messages_left_when_the_budget_runs_out_go_back_uncounted(): void
    {
        $slow = new class extends FakeGateway
        {
            public function sendTemplate(string $phoneNumberId, string $to, string $templateName, string $languageCode, array $components, string $callbackData): SendResult
            {
                usleep(1_100_000);

                return parent::sendTemplate($phoneNumberId, $to, $templateName, $languageCode, $components, $callbackData);
            }
        };
        $this->app->instance(WhatsAppGateway::class, $slow);
        foreach (range(1, 3) as $i) {
            $this->template();
        }

        $stats = $this->sender()->drain(deadline: microtime(true) + 1.0);

        $this->assertSame(1, $stats['accepted']);
        $this->assertSame(2, $stats['released']);
        $back = Message::query()->where('status', 'deferred')->get();
        $this->assertCount(2, $back);
        foreach ($back as $m) {
            $this->assertSame(0, $m->attempts);
            $this->assertNull($m->claim_token);
            $this->assertTrue($m->next_attempt_at->lte(now()));
        }
    }

    public function test_the_runner_budget_defaults_to_45_seconds(): void
    {
        $this->assertSame(45, config('wagw.runner.budget_seconds'));
    }

    // ---- backoff -------------------------------------------------------------------------------------------

    public function test_backoff_schedule_is_1_2_4_to_128_minutes_with_bounded_jitter(): void
    {
        $expected = [1 => 1, 2 => 2, 3 => 4, 4 => 8, 5 => 16, 6 => 32, 7 => 64, 8 => 128];
        foreach ($expected as $attempt => $minutes) {
            $this->assertSame($minutes * 60, OutboundSender::backoffSeconds($attempt, 0.0));
            $this->assertSame((int) round($minutes * 60 * 1.2), OutboundSender::backoffSeconds($attempt, 0.2));
            $jittered = OutboundSender::backoffSeconds($attempt);
            $this->assertGreaterThanOrEqual($minutes * 60, $jittered);
            $this->assertLessThanOrEqual((int) round($minutes * 60 * 1.2), $jittered);
        }
    }

    public function test_a_retryable_error_defers_with_backoff_and_counts_the_attempt(): void
    {
        // next_attempt_at is stored with second precision; without a whole-second clock the wait can read 59.7 s.
        $this->freezeSecond();
        $message = $this->template();
        $this->fake->failNextSendWithCode(130429, 429);

        $stats = $this->sender()->drain();

        $this->assertSame(1, $stats['deferred']);
        $message->refresh();
        $this->assertSame('deferred', $message->status);
        $this->assertSame(0, $message->status_rank);
        $this->assertSame(1, $message->attempts);
        $this->assertSame(130429, $message->error_code);
        $wait = now()->diffInSeconds($message->next_attempt_at);
        $this->assertGreaterThanOrEqual(60, $wait);
        $this->assertLessThanOrEqual(73, $wait);

        // Second failure: 2 minutes.
        $this->travel(2)->minutes();
        $this->fake->timeoutBeforeWrite(); // network error before the request was written: safe to retry
        $this->sender()->drain();
        $message->refresh();
        $this->assertSame('deferred', $message->status);
        $this->assertSame(2, $message->attempts);
        $this->assertGreaterThanOrEqual(120, now()->diffInSeconds($message->next_attempt_at));
    }

    public function test_the_eighth_failed_attempt_is_final(): void
    {
        $message = $this->template();
        $message->forceFill(['attempts' => 7])->save();
        $this->fake->failNextSendWithCode(131000, 500);

        $this->sender()->drain();

        $message->refresh();
        $this->assertSame('failed', $message->status);
        $this->assertSame(9, $message->status_rank);
        $this->assertSame(8, $message->attempts);
        $this->assertNotNull($message->failed_at);
    }

    public function test_a_terminal_error_fails_with_code_and_title(): void
    {
        $message = $this->template();
        $this->fake->failNextSendWithCode(132001, 404, 'Template name does not exist');

        $this->sender()->drain();

        $message->refresh();
        $this->assertSame('failed', $message->status);
        $this->assertSame(132001, $message->error_code);
        $this->assertSame('Template name does not exist', $message->error_title);
    }

    // ---- unknown outcome (ADR-006) ---------------------------------------------------------------------------

    public function test_unknown_outcome_waits_15_minutes_then_requeues_once_then_fails(): void
    {
        $message = $this->template();
        $sender = $this->sender();

        $this->fake->timeoutAfterWrite();
        $this->assertSame(1, $sender->drain()['unknown']);
        $message->refresh();
        $this->assertSame('unknown', $message->status);
        $this->assertNull($message->wamid);

        // Not before 15 minutes, and an unknown message is never claimed by drain().
        $this->travel(14)->minutes();
        $this->assertSame(['lost' => 0, 'requeued' => 0, 'failed' => 0], $sender->sweep());
        $sender->drain();
        $this->fake->assertSentCount(1);

        $this->travel(2)->minutes();
        $this->assertSame(1, $sender->sweep()['requeued']);
        $message->refresh();
        $this->assertSame('queued', $message->status);
        $this->assertNotNull($message->unknown_requeued_at);

        // The single requeue is sent; it times out again and, with no callback, ends as failed.
        $this->fake->timeoutAfterWrite();
        $sender->drain();
        $this->assertSame('unknown', $message->fresh()->status);
        $this->travel(16)->minutes();
        $this->assertSame(['lost' => 0, 'requeued' => 0, 'failed' => 1], $sender->sweep());
        $message->refresh();
        $this->assertSame('failed', $message->status);
        $this->assertSame(2, $message->attempts);

        $sender->sweep();
        $sender->drain();
        $this->fake->assertSentCount(2); // never more than one repeat
    }

    public function test_a_callback_can_still_resolve_an_unknown_message(): void
    {
        $message = $this->template();
        $this->fake->timeoutAfterWrite();
        $this->sender()->drain();

        $this->assertTrue(MessageStatusMachine::transition($message->fresh(), 'accepted', ['wamid' => 'wamid.CALLBACK']));
        $this->travel(20)->minutes();
        $this->assertSame(0, $this->sender()->sweep()['requeued']);
        $this->assertSame('accepted', $message->fresh()->status);
    }

    public function test_an_expired_sending_lease_becomes_unknown_not_resent(): void
    {
        $message = $this->template();
        Lease::claim('messages', ['queued'], 'sending', 1, 120, ['id' => 'asc'], ['status_rank' => 1]);

        $this->travel(3)->minutes();
        $this->sender()->drain();
        $this->fake->assertNothingSent();

        $this->assertSame(1, $this->sender()->sweep()['lost']);
        $message->refresh();
        $this->assertSame('unknown', $message->status);
        $this->assertNull($message->claim_token);
    }

    // ---- auth pause --------------------------------------------------------------------------------------------

    public function test_an_auth_error_pauses_all_sending_for_15_minutes(): void
    {
        $first = $this->template(priority: 1);
        $second = $this->template(priority: 5);
        $this->fake->failNextSendWithCode(190, 401, 'Invalid OAuth access token');

        $stats = $this->sender()->drain();

        $this->assertSame(1, $stats['paused']);
        $this->fake->assertSentCount(1);
        $first->refresh();
        $this->assertSame('deferred', $first->status);
        $this->assertSame(0, $first->attempts, 'an auth error does not use up an attempt');
        $this->assertSame('deferred', $second->fresh()->status, 'handed back unsent while paused');
        $this->assertSame(0, $second->fresh()->attempts);
        $this->assertTrue($this->sender()->isPaused());
        $this->assertSame(190, SystemStatus::query()->find('meta.token_error')->value['code']);

        $this->travel(10)->minutes();
        $this->assertSame(0, $this->sender()->drain()['claimed']);
        $this->assertNull($this->sender()->sendNow($second));
        $this->fake->assertSentCount(1);

        $this->travel(6)->minutes();
        $this->assertFalse($this->sender()->isPaused());
        $this->sender()->drain();
        $this->assertSame('accepted', $first->fresh()->status);
        $this->assertSame('accepted', $second->fresh()->status);
    }

    // ---- window and opt-out at send time ------------------------------------------------------------------------

    public function test_free_form_text_is_refused_when_the_window_is_closed(): void
    {
        $closed = $this->text($this->conversation('-25 hours'));
        $open = $this->text($this->conversation('-2 hours'));

        $this->sender()->drain();

        $this->assertSame('failed', $closed->fresh()->status);
        $this->assertStringStartsWith('window_closed', $closed->fresh()->error_title);
        $this->assertSame('accepted', $open->fresh()->status);
        $this->fake->assertSentCount(1);
    }

    public function test_an_opted_out_recipient_is_not_sent_to(): void
    {
        $conv = $this->conversation();
        $conv->forceFill(['opted_out_at' => now()])->save();
        $message = $this->template($conv);

        $this->sender()->drain();

        $this->fake->assertNothingSent();
        $this->assertSame('failed', $message->fresh()->status);
    }

    public function test_send_now_sends_one_message_and_refuses_one_that_is_not_claimable(): void
    {
        $message = $this->text($this->conversation('-1 hour'));

        $this->assertSame(OutboundSender::RESULT_ACCEPTED, $this->sender()->sendNow($message));
        $this->assertSame('accepted', $message->status);
        $this->assertNull($this->sender()->sendNow($message));
        $this->fake->assertSentCount(1);
    }

    public function test_a_failed_message_can_be_requeued_manually(): void
    {
        $message = $this->template();
        $this->fake->failNextSendWithCode(132001);
        $this->sender()->drain();

        $this->assertTrue($this->sender()->requeueFailed($message->fresh()));
        $message->refresh();
        $this->assertSame('queued', $message->status);
        $this->assertSame(0, $message->attempts);
        $this->sender()->drain();
        $this->assertSame('accepted', $message->fresh()->status);
    }

    // ---- messaging-limit guard ---------------------------------------------------------------------------------

    private function fillLimit(int $recipients): void
    {
        foreach (range(1, $recipients) as $i) {
            $this->sentTemplate($this->conversation(), 2);
        }
    }

    public function test_the_guard_counts_distinct_business_initiated_recipients_in_24_hours(): void
    {
        $repeat = $this->conversation();
        $this->sentTemplate($repeat, 1);
        $this->sentTemplate($repeat, 3);                        // same user: counted once
        $this->sentTemplate($this->conversation(), 23);         // counted
        $this->sentTemplate($this->conversation(), 25);         // outside the rolling window
        $windowOpen = $this->conversation();
        $this->inbound($windowOpen, 5);
        $this->sentTemplate($windowOpen, 4);                    // window open at send time: not business-initiated
        $replied = $this->conversation('-1 hour');
        $reply = $this->text($replied);
        $reply->forceFill(['status' => 'accepted', 'status_rank' => 2, 'accepted_at' => now()])->save(); // free-form

        $guard = new MessagingLimitGuard(10);
        $guard->refresh();

        $this->assertSame(2, $guard->count());
        $this->assertSame(['count' => 2, 'limit' => 10, 'ratio' => 0.2], $guard->usage());
    }

    public function test_above_90_percent_priority_6_to_9_is_deferred(): void
    {
        config(['wagw.meta.messaging_limit' => 10]);
        $this->fillLimit(9);
        $low = $this->template(priority: 7);
        $normal = $this->template(priority: 5);

        $stats = $this->sender()->drain();

        $this->assertSame(1, $stats['limited']);
        $low->refresh();
        $this->assertSame('deferred', $low->status);
        $this->assertSame(0, $low->attempts);
        $this->assertEqualsWithDelta(15 * 60, now()->diffInSeconds($low->next_attempt_at), 2);
        $this->assertSame('accepted', $normal->fresh()->status);
        $this->assertSame([$normal->uuid], $this->sentUuids());
        $this->assertSame(10, SystemStatus::query()->find('meta.messaging_limit')->value['limit']);
    }

    public function test_at_100_percent_only_priority_1_and_2_go_out(): void
    {
        config(['wagw.meta.messaging_limit' => 10]);
        $this->fillLimit(10);
        $urgent = $this->template(priority: 1);
        $high = $this->template(priority: 2);
        $medium = $this->template(priority: 3);
        $low = $this->template(priority: 9);

        $stats = $this->sender()->drain();

        $this->assertSame(2, $stats['accepted']);
        $this->assertSame(2, $stats['limited']);
        $this->assertSame([$urgent->uuid, $high->uuid], $this->sentUuids());
        $this->assertSame('deferred', $medium->fresh()->status);
        $this->assertSame('deferred', $low->fresh()->status);
    }

    public function test_at_the_limit_known_recipients_open_windows_and_replies_still_go_out(): void
    {
        config(['wagw.meta.messaging_limit' => 3]);
        $known = $this->conversation();
        $this->sentTemplate($known, 2);
        $this->fillLimit(2);

        $again = $this->template($known, 9);                              // already counted: no new user
        $inWindow = $this->template($this->conversation('-3 hours'), 9);  // window open: not business-initiated
        $reply = $this->text($this->conversation('-3 hours'));

        $this->sender()->drain();

        $this->assertSame('accepted', $again->fresh()->status);
        $this->assertSame('accepted', $inWindow->fresh()->status);
        $this->assertSame('accepted', $reply->fresh()->status);
    }

    public function test_sends_in_the_same_drain_count_towards_the_limit(): void
    {
        config(['wagw.meta.messaging_limit' => 10]);
        $this->fillLimit(8);
        $a = $this->template(priority: 6);   // 8/10 -> allowed, 9/10 afterwards
        $b = $this->template(priority: 6);   // 90 % -> deferred

        $this->sender()->drain();

        $this->assertSame('accepted', $a->fresh()->status);
        $this->assertSame('deferred', $b->fresh()->status);
    }

    public function test_a_meta_messaging_limit_error_defers_without_using_an_attempt(): void
    {
        $message = $this->template();
        $this->fake->failNextSendWithCode(131048, 400);

        $stats = $this->sender()->drain();

        $this->assertSame(1, $stats['limited']);
        $message->refresh();
        $this->assertSame('deferred', $message->status);
        $this->assertSame(0, $message->attempts);
        $this->assertSame(131048, $message->error_code);
        $this->assertNotNull(SystemStatus::query()->find('meta.messaging_limit_hit'));
    }

    // ---- runner --------------------------------------------------------------------------------------------------

    public function test_wagw_run_sends_and_writes_runner_last_success(): void
    {
        $message = $this->template();

        $this->artisan('wagw:run')->assertSuccessful();

        $this->assertSame('accepted', $message->fresh()->status);
        $status = SystemStatus::query()->find('runner.last_success');
        $this->assertNotNull($status);
        $this->assertSame(1, $status->value['outbound']['accepted']);
        $this->assertArrayHasKey('events', $status->value);
        $this->assertArrayHasKey('sweep', $status->value);
        $this->assertArrayHasKey('duration_ms', $status->value);
    }

    public function test_wagw_run_stops_starting_sends_when_its_budget_is_spent(): void
    {
        $slow = new class extends FakeGateway
        {
            public function sendTemplate(string $phoneNumberId, string $to, string $templateName, string $languageCode, array $components, string $callbackData): SendResult
            {
                usleep(1_100_000);

                return parent::sendTemplate($phoneNumberId, $to, $templateName, $languageCode, $components, $callbackData);
            }
        };
        $this->app->instance(WhatsAppGateway::class, $slow);
        foreach (range(1, 3) as $i) {
            $this->template();
        }

        $this->artisan('wagw:run', ['--budget' => 1])->assertSuccessful();

        $outbound = SystemStatus::query()->find('runner.last_success')->value['outbound'];
        $this->assertSame(1, $outbound['accepted']);
        $this->assertSame(2, $outbound['released']);
        $this->assertSame(2, Message::query()->where('status', 'deferred')->where('attempts', 0)->count());
    }

    public function test_wagw_run_writes_runner_last_error_and_fails_when_a_stage_throws(): void
    {
        $this->app->instance(OutboundSender::class, new class($this->fake, new MessagingLimitGuard, new InvoiceDocuments($this->fake)) extends OutboundSender
        {
            public function drain(?float $deadline = null, ?int $max = null): array
            {
                throw new \RuntimeException('boom +15550001111');
            }
        });

        $this->artisan('wagw:run')->assertFailed();

        $this->assertNull(SystemStatus::query()->find('runner.last_success'));
        $error = SystemStatus::query()->find('runner.last_error')->value;
        $this->assertArrayHasKey('outbound', $error['errors']);
        $this->assertStringNotContainsString('15550001111', json_encode($error));
        // The other stages still ran: the sweep is independent of the failed drain.
        $this->assertArrayNotHasKey('sweep', $error['errors']);
    }

    public function test_wagw_run_exits_at_once_when_another_runner_holds_the_lock(): void
    {
        $message = $this->template();
        $lock = Cache::lock('wagw_runner', 60);
        $this->assertTrue($lock->get());

        $this->artisan('wagw:run')->assertSuccessful();

        $this->fake->assertNothingSent();
        $this->assertSame('queued', $message->fresh()->status);
        $this->assertNull(SystemStatus::query()->find('runner.last_success'));
        $lock->release();
    }

    public function test_wagw_run_is_scheduled_every_minute_without_overlapping(): void
    {
        $events = collect($this->app->make(Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'wagw:run'));

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_wa_contacts_without_a_wa_id_fail_instead_of_sending(): void
    {
        $conv = $this->conversation();
        WaContact::query()->whereKey($conv->wa_contact_id)->update(['wa_id' => null, 'bsuid' => 'BSUID1']);
        $message = $this->template($conv);

        $this->sender()->drain();

        $this->fake->assertNothingSent();
        $this->assertSame('failed', $message->fresh()->status);
    }

    // ---- T-23 hardening: concurrency and failure injection ---------------------------------------------------

    /** A FakeGateway that runs $during once, inside the next send, before Meta "answers". */
    private function hookedGateway(): FakeGateway
    {
        $gateway = new class extends FakeGateway
        {
            public ?\Closure $during = null;

            public function sendTemplate(string $phoneNumberId, string $to, string $templateName, string $languageCode, array $components, string $callbackData): SendResult
            {
                if ($this->during !== null) {
                    $during = $this->during;
                    $this->during = null;
                    $during();
                }

                return parent::sendTemplate($phoneNumberId, $to, $templateName, $languageCode, $components, $callbackData);
            }
        };
        $this->app->instance(WhatsAppGateway::class, $gateway);
        $this->fake = $gateway;

        return $gateway;
    }

    /** Runs wagw:run once a minute for $minutes minutes (a cron loop), calling $at[$minute] before that run. */
    private function cronLoop(int $minutes, array $at = []): void
    {
        for ($minute = 0; $minute <= $minutes; $minute++) {
            if (isset($at[$minute])) {
                $at[$minute]();
            }
            $this->artisan('wagw:run')->assertSuccessful();
            $this->travel(1)->minutes();
        }
    }

    /** Stores a Meta status webhook for $message as the endpoint would (signature already checked). */
    private function statusWebhook(Message $message, string $status, string $wamid): void
    {
        $payload = json_decode((string) file_get_contents(base_path('tests/Fixtures/meta/webhook_status_delivered.json')), true);
        $payload['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] = $this->number->phone_number_id;
        $payload['entry'][0]['changes'][0]['value']['statuses'] = [[
            'id' => $wamid, 'status' => $status, 'timestamp' => (string) now()->timestamp,
            'recipient_id' => (string) $message->conversation->waContact->wa_id, 'biz_opaque_callback_data' => $message->uuid,
        ]];
        $raw = (string) json_encode($payload);
        app(WebhookIntake::class)->store($raw, $payload);
    }

    #[Group('hardening')]
    public function test_two_runners_interleaved_mid_send_never_double_send(): void
    {
        $gateway = $this->hookedGateway();
        foreach (range(1, 10) as $i) {
            $this->template();
        }
        $second = null;
        // Runner B starts while runner A is inside its first Meta call (A holds 4 leased rows).
        $gateway->during = function () use (&$second): void {
            $second = $this->app->make(OutboundSender::class)->drain();
        };

        $first = $this->sender()->drain();

        $this->assertGreaterThan(0, $first['claimed']);
        $this->assertGreaterThan(0, $second['claimed']);
        $this->assertSame(10, $first['claimed'] + $second['claimed']);
        $this->assertSame(10, $first['accepted'] + $second['accepted']);
        $gateway->assertSentCount(10);
        $this->assertCount(10, array_unique($this->sentUuids()));
        $this->assertSame(10, Message::query()->where('status', 'accepted')->where('attempts', 1)->count());
    }

    #[Group('hardening')]
    public function test_two_runner_processes_in_parallel_never_double_send(): void
    {
        if (! function_exists('proc_open') || ! extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('Needs proc_open and pdo_sqlite.');
        }

        $dir = storage_path('framework/testing/t23-'.Str::lower((string) Str::ulid()));
        File::ensureDirectoryExists($dir);
        $db = $dir.DIRECTORY_SEPARATOR.'parallel.sqlite';
        touch($db);
        $script = $dir.DIRECTORY_SEPARATOR.'runner.php';
        file_put_contents($script, self::PARALLEL_RUNNER);
        $total = 24;

        try {
            $env = array_merge(getenv(), [
                'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $db, 'DB_URL' => '',
                'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'LOG_CHANNEL' => 'null',
                'WAGW_META_DRIVER' => 'fake', 'APP_MAINTENANCE_DRIVER' => 'file',
            ]);
            $this->runProcess([PHP_BINARY, base_path('artisan'), 'migrate', '--force', '--no-interaction'], $env, $dir, 'migrate');
            $this->runProcess([PHP_BINARY, $script, base_path(), 'seed', $dir, (string) $total], $env, $dir, 'seed');

            // Two runners in separate processes, released together once both have booted.
            $procs = [];
            foreach (['a', 'b'] as $name) {
                $procs[$name] = $this->startProcess([PHP_BINARY, $script, base_path(), $name, $dir], $env, $dir, $name);
            }
            $this->waitFor(fn () => file_exists("{$dir}/ready-a") && file_exists("{$dir}/ready-b"), $procs, 'both runners ready');
            touch("{$dir}/go");
            $this->waitFor(fn () => ! proc_get_status($procs['a'][0])['running'] && ! proc_get_status($procs['b'][0])['running'], $procs, 'both runners done');

            $results = [];
            foreach ($procs as $name => [$proc]) {
                proc_close($proc);
                $out = (string) file_get_contents("{$dir}/{$name}.out");
                $this->assertMatchesRegularExpression('/^RESULT /m', $out, "runner {$name} output:\n".$out.file_get_contents("{$dir}/{$name}.err"));
                preg_match('/^RESULT (.+)$/m', $out, $m);
                $results[$name] = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
            }

            $sent = array_merge($results['a']['sent'], $results['b']['sent']);
            $this->assertCount($total, $sent, 'every message was sent');
            $this->assertCount($total, array_unique($sent), 'no message was sent twice');
            $this->assertSame($total, $results['a']['stats']['accepted'] + $results['b']['stats']['accepted']);
            $this->assertGreaterThan(0, $results['a']['stats']['claimed'], 'runner a took part');
            $this->assertGreaterThan(0, $results['b']['stats']['claimed'], 'runner b took part');

            $pdo = new \PDO('sqlite:'.$db);
            $row = $pdo->query("SELECT COUNT(*) AS n, SUM(attempts) AS a FROM messages WHERE status = 'accepted' AND claim_token IS NULL")->fetch(\PDO::FETCH_ASSOC);
            $pdo = null;
            $this->assertSame([$total, $total], [(int) $row['n'], (int) $row['a']]);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    #[Group('hardening')]
    public function test_a_runner_that_overruns_its_lease_is_never_doubled_by_the_next_runner(): void
    {
        $gateway = $this->hookedGateway();
        $message = $this->template();
        $other = null;
        // Meta hangs past the 2-minute lease; the next cron run starts meanwhile.
        $gateway->during = function () use (&$other): void {
            $this->travel(3)->minutes();
            $next = $this->app->make(OutboundSender::class);
            $other = ['drain' => $next->drain(), 'sweep' => $next->sweep()];
        };

        $stats = $this->sender()->drain();

        $this->assertSame(0, $other['drain']['claimed'], 'an expired sending lease is never reclaimed');
        $this->assertSame(1, $other['sweep']['lost'], 'it is marked unknown instead');
        $this->assertSame(1, $stats['accepted'], 'the slow runner still records Meta\'s answer');
        $message->refresh();
        $this->assertSame('accepted', $message->status);
        $this->assertSame(FakeGateway::wamidFor($message->uuid, 1), $message->wamid);

        $this->travel(20)->minutes();
        $this->sender()->sweep();
        $this->sender()->drain();
        $gateway->assertSentCount(1);
        $this->assertSame('accepted', $message->fresh()->status);
    }

    #[Group('hardening')]
    public function test_meta_timeout_after_write_gives_at_most_one_duplicate_send_over_two_hours_of_cron(): void
    {
        $this->freezeSecond();
        $message = $this->template();
        $this->fake->timeoutAfterWrite()->timeoutAfterWrite();   // both attempts reach Meta, neither answer arrives

        $this->cronLoop(120);

        $this->fake->assertSentCount(2);
        $this->assertSame([$message->uuid, $message->uuid], $this->sentUuids(), 'the repeat carries the same callback data');
        $message->refresh();
        $this->assertSame('failed', $message->status);
        $this->assertSame(2, $message->attempts);
        $this->assertNotNull($message->unknown_requeued_at);
    }

    #[Group('hardening')]
    public function test_a_status_callback_before_the_unknown_wait_prevents_any_duplicate(): void
    {
        $this->freezeSecond();
        $message = $this->template();
        $this->fake->timeoutAfterWrite();

        // Meta did accept the first attempt; its 'sent' status arrives 5 minutes later.
        $this->cronLoop(60, [5 => fn () => $this->statusWebhook($message, 'sent', 'wamid.FIRST')]);

        $this->fake->assertSentCount(1);
        $message->refresh();
        $this->assertSame('accepted', $message->status);
        $this->assertSame('wamid.FIRST', $message->wamid);
        $this->assertNull($message->unknown_requeued_at);
    }

    #[Group('hardening')]
    public function test_a_status_callback_after_the_single_repeat_adds_no_third_send(): void
    {
        $this->freezeSecond();
        $message = $this->template();
        $this->fake->timeoutAfterWrite();

        // The repeat goes out at minute 16; the first attempt's status only arrives at minute 20.
        $this->cronLoop(90, [20 => fn () => $this->statusWebhook($message, 'delivered', 'wamid.FIRST')]);

        $this->fake->assertSentCount(2);
        $this->assertContains($message->fresh()->status, ['accepted', 'delivered']);
        $this->assertNotSame('failed', $message->fresh()->status);
    }

    #[Group('hardening')]
    public function test_a_meta_outage_defers_everything_and_recovery_sends_each_message_once(): void
    {
        $this->freezeSecond();
        $messages = array_map(fn () => $this->template(), range(1, 6));
        foreach ($messages as $m) {
            $this->fake->failNextSendWithCode(131000, 500, 'Something went wrong');
        }
        $this->fake->timeoutBeforeWrite();   // the first retry hits a refused connection: safe to retry

        $this->cronLoop(10);

        $accepted = array_filter($this->fake->sent, fn ($s) => $s['result']->isAccepted());
        $this->assertCount(6, $accepted);
        $this->assertCount(6, array_unique(array_column($accepted, 'biz_opaque_callback_data')));
        foreach ($messages as $m) {
            $this->assertSame('accepted', $m->fresh()->status);
        }
        $this->assertSame(0, Message::query()->whereIn('status', ['queued', 'deferred', 'sending', 'unknown', 'failed'])->count());
    }

    // ---- process helpers (parallel runner test) ------------------------------------------------------------------

    /** @return array{0: resource} */
    private function startProcess(array $command, array $env, string $dir, string $name): array
    {
        $proc = proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['file', "{$dir}/{$name}.out", 'w'],
            2 => ['file', "{$dir}/{$name}.err", 'w'],
        ], $pipes, base_path(), $env, ['bypass_shell' => true]);
        $this->assertIsResource($proc, "could not start {$name}");
        fclose($pipes[0]);

        return [$proc];
    }

    private function runProcess(array $command, array $env, string $dir, string $name): void
    {
        [$proc] = $this->startProcess($command, $env, $dir, $name);
        $this->waitFor(fn () => ! proc_get_status($proc)['running'], [$name => [$proc]], $name);
        $code = proc_close($proc);
        $this->assertSame(0, $code === -1 ? 0 : $code, "{$name} failed:\n".file_get_contents("{$dir}/{$name}.out").file_get_contents("{$dir}/{$name}.err"));
    }

    /** @param array<string, array{0: resource}> $procs */
    private function waitFor(callable $condition, array $procs, string $what, int $seconds = 120): void
    {
        $until = microtime(true) + $seconds;
        while (! $condition()) {
            if (microtime(true) > $until) {
                foreach ($procs as [$proc]) {
                    proc_terminate($proc);
                }
                $this->fail("Timed out waiting for: {$what}");
            }
            usleep(20_000);
        }
    }

    /**
     * Child process for the parallel runner test: boots the app against a shared SQLite file and either seeds
     * queued template messages or runs one OutboundSender::drain() once the parent creates the 'go' file.
     * Sends are slowed down (20 ms each) so the two runners really overlap. RunnerLock is not used on purpose:
     * this proves the lease alone prevents double sends.
     */
    private const PARALLEL_RUNNER = <<<'PHP'
<?php
[, $base, $mode, $dir] = $argv;
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.connections.sqlite.busy_timeout' => 30000, 'database.connections.sqlite.transaction_mode' => 'IMMEDIATE']);
Illuminate\Support\Facades\DB::purge('sqlite');

if ($mode === 'seed') {
    $number = App\Domain\WhatsApp\WhatsappNumber::create(['phone_number_id' => '300000000000001', 'display_phone_number' => '15550000009',
        'waba_id' => '1234567890', 'installation_id' => null, 'label' => 'Shared number']);
    for ($i = 1; $i <= (int) $argv[4]; $i++) {
        $contact = App\Domain\Contacts\WaContact::create(['wa_id' => (string) (263770000000 + $i)]);
        $conversation = App\Domain\Conversations\Conversation::create(['whatsapp_number_id' => $number->id,
            'wa_contact_id' => $contact->id, 'installation_id' => null, 'match_status' => 'unmatched', 'last_message_at' => now()]);
        $message = new App\Domain\Conversations\Message(['uuid' => (string) Illuminate\Support\Str::uuid(),
            'conversation_id' => $conversation->id, 'direction' => 'out', 'kind' => 'notification', 'type' => 'template', 'priority' => 5]);
        $message->forceFill(App\Domain\Conversations\MessageStatusMachine::initial('queued') + [
            'template_params' => ['name' => 'invoice_paid', 'language' => 'en_US', 'components' => []], 'next_attempt_at' => now()->subSecond()]);
        $message->save();
    }
    echo "RESULT {\"seeded\":{$i}}\n";
    exit(0);
}

$gateway = new class extends App\Domain\WhatsApp\FakeGateway {
    public function sendTemplate(string $phoneNumberId, string $to, string $templateName, string $languageCode, array $components, string $callbackData): App\Domain\WhatsApp\SendResult
    {
        usleep(20000);
        return parent::sendTemplate($phoneNumberId, $to, $templateName, $languageCode, $components, $callbackData);
    }
};
$app->instance(App\Domain\WhatsApp\WhatsAppGateway::class, $gateway);
$sender = $app->make(App\Domain\Outbound\OutboundSender::class);
Illuminate\Support\Facades\DB::select('SELECT 1');
touch($dir.'/ready-'.$mode);
$until = microtime(true) + 60;
while (! file_exists($dir.'/go') && microtime(true) < $until) {
    usleep(1000);
}
$stats = $sender->drain(microtime(true) + 60);
echo 'RESULT '.json_encode(['stats' => $stats, 'sent' => array_column($gateway->sent, 'biz_opaque_callback_data')])."\n";
PHP;
}
