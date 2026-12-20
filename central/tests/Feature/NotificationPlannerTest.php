<?php

namespace Tests\Feature;

use App\Domain\Admin\Admin;
use App\Domain\Audit\AuditLog;
use App\Domain\Contacts\WhmcsClient;
use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\Message;
use App\Domain\Events\EventIngestor;
use App\Domain\Events\EventProcessor;
use App\Domain\Events\WhmcsEvent;
use App\Domain\Integrations\Installation;
use App\Domain\Notifications\NotificationPlanner;
use App\Domain\Notifications\NotificationRule;
use App\Domain\Templates\MessageTemplate;
use App\Domain\Templates\MissingParameterException;
use App\Domain\Templates\TemplateRenderer;
use App\Domain\WhatsApp\WhatsappNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\GatewayFixtures;
use Tests\TestCase;

class NotificationPlannerTest extends TestCase
{
    use GatewayFixtures, RefreshDatabase;

    private const PHONE = '+263771234567';

    private const WHATSAPP = '+263772345678';

    private Installation $inst;

    private WhatsappNumber $number;

    private MessageTemplate $paid;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->inst = $this->makeInstallation('WHMCS-1');
        $this->number = $this->makeSharedNumber();
        $this->paid = $this->positionalTemplate();
    }

    // ----- seeding --------------------------------------------------------------------------------------

    public function test_all_rules_are_seeded_disabled_per_installation_and_seeding_is_idempotent(): void
    {
        $second = $this->makeInstallation('WHMCS-2');

        $this->assertSame(28, NotificationRule::seedDefaultsForAll());
        $this->assertSame(0, NotificationRule::seedDefaultsForAll());
        $this->assertSame(0, NotificationRule::seedDefaults($second));

        foreach ([$this->inst, $second] as $inst) {
            $rules = NotificationRule::query()->where('installation_id', $inst->id)->get();
            $this->assertCount(14, $rules);
            $this->assertEqualsCanonicalizing(NotificationRule::notifiableEventTypes(), $rules->pluck('event_type')->all());
            $this->assertTrue($rules->every(fn ($r) => $r->enabled === false && $r->consent_required === true
                && $r->template_id === null && $r->param_map === [] && $r->recipient_policy === 'whatsapp_field_then_phone'));
        }
        $this->assertFalse(NotificationRule::query()->where('event_type', 'client.upserted')->exists());
        $this->assertSame(1, NotificationRule::query()->where('event_type', 'invoice.paid')->value('priority'));
    }

    public function test_seeding_keeps_existing_rules_untouched(): void
    {
        $rule = $this->enabledRule('invoice.paid');
        NotificationRule::seedDefaults($this->inst);

        $this->assertTrue($rule->refresh()->enabled);
        $this->assertSame(14, NotificationRule::query()->where('installation_id', $this->inst->id)->count());
    }

    public function test_database_seeder_seeds_rules(): void
    {
        $this->seed();
        $this->assertSame(14, NotificationRule::query()->where('installation_id', $this->inst->id)->where('enabled', false)->count());
    }

    // ----- planner: queueing and idempotency -----------------------------------------------------------

    public function test_eligible_event_queues_one_template_message_with_rendered_components(): void
    {
        $rule = $this->enabledRule('invoice.paid');
        $event = $this->ingest('invoice.paid', ['whatsapp_consent' => 'granted']);

        $result = app(NotificationPlanner::class)->plan($event);

        $this->assertSame('queued', $result['outcome']);
        $this->assertTrue($result['created']);
        $message = Message::query()->findOrFail($result['message_id']);
        $this->assertSame('queued', $message->status);
        $this->assertSame(0, $message->status_rank);
        $this->assertNull($message->skip_reason);
        $this->assertSame('out', $message->direction);
        $this->assertSame('notification', $message->kind);
        $this->assertSame('template', $message->type);
        $this->assertSame($this->inst->id, (int) $message->installation_id);
        $this->assertSame($rule->id, (int) $message->rule_id);
        $this->assertSame($event->id, (int) $message->whmcs_event_id);
        $this->assertSame($this->paid->id, (int) $message->template_id);
        $this->assertSame(1, $message->priority);
        $this->assertNotNull($message->next_attempt_at);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $message->uuid);
        $this->assertSame('Hi Jane, we received your payment for invoice #INV-1042 ($25.00). Thank you!', $message->body);
        $this->assertSame([
            'name' => 'invoice_paid',
            'language' => 'en_US',
            'components' => [
                ['type' => 'body', 'parameters' => [
                    ['type' => 'text', 'text' => 'Jane'],
                    ['type' => 'text', 'text' => 'INV-1042'],
                    ['type' => 'text', 'text' => '$25.00'],
                ]],
                ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => '1042']]],
            ],
        ], $message->template_params);

        // Conversation on the shared number with the WhatsApp custom-field number, matched to the client.
        $conversation = $message->conversation;
        $this->assertSame($this->number->id, (int) $conversation->whatsapp_number_id);
        $this->assertSame('263772345678', $conversation->waContact->wa_id);
        $this->assertSame('matched', $conversation->match_status);
        $this->assertSame($this->inst->id, (int) $conversation->installation_id);
        $this->assertSame(WhmcsClient::query()->value('id'), (int) $conversation->whmcs_client_ref_id);
        $this->assertStringStartsWith('Hi Jane', (string) $conversation->last_message_preview);
    }

    public function test_planner_produces_exactly_one_message_per_event_and_rule_even_when_run_twice(): void
    {
        $this->enabledRule('invoice.paid');
        $event = $this->ingest('invoice.paid', ['whatsapp_consent' => 'granted']);
        $planner = app(NotificationPlanner::class);

        $first = $planner->plan($event);
        $second = $planner->plan($event);
        $planner->forgetCache();
        $third = app(NotificationPlanner::class)->plan($event->fresh());

        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertFalse($third['created']);
        $this->assertSame($first['message_id'], $second['message_id']);
        $this->assertSame($first['message_id'], $third['message_id']);
        $this->assertSame(1, Message::query()->count());
        $this->assertSame(1, Conversation::query()->count());

        // Through the processor too: a reprocessed event (e.g. after an expired lease) adds nothing.
        $processor = app(EventProcessor::class);
        $processor->processBatch();
        DB::table('whmcs_events')->update(['status' => 'received', 'next_attempt_at' => now()->subMinute()]);
        $processor->processBatch();
        $this->assertSame(1, Message::query()->count());
    }

    public function test_skipped_messages_are_also_unique_per_event_and_rule(): void
    {
        $this->enabledRule('invoice.paid');
        $event = $this->ingest('invoice.paid', ['whatsapp_consent' => 'unknown']);

        app(NotificationPlanner::class)->plan($event);
        app(NotificationPlanner::class)->plan($event);

        $this->assertSame(1, Message::query()->count());
        $this->assertSame('no_consent', Message::query()->value('skip_reason'));
    }

    // ----- planner: skip reasons -----------------------------------------------------------------------

    public function test_missing_consent_is_skipped_with_no_consent(): void
    {
        $this->enabledRule('invoice.paid');
        foreach (['unknown', 'denied'] as $i => $consent) {
            $event = $this->ingest('invoice.paid', ['whatsapp_consent' => $consent, 'id' => 10 + $i], key: 'invoice.paid:'.(500 + $i));
            $result = app(NotificationPlanner::class)->plan($event);

            $this->assertSame('skipped', $result['outcome']);
            $this->assertSame('no_consent', $result['reason']);
            $message = Message::query()->findOrFail($result['message_id']);
            $this->assertSame('skipped', $message->status);
            $this->assertSame('no_consent', $message->skip_reason);
            $this->assertNull($message->next_attempt_at);
            $this->assertNull($message->template_params);
        }
    }

    public function test_consent_withdrawn_after_the_event_is_respected(): void
    {
        $this->enabledRule('invoice.paid');
        $event = $this->ingest('invoice.paid', ['whatsapp_consent' => 'granted']);
        // A newer snapshot (e.g. client.upserted) withdrew consent before the runner got to the event.
        $this->ingest('client.upserted', ['whatsapp_consent' => 'denied'], key: 'client.upserted:1:abc', occurredAt: '2026-12-16T11:00:00Z');

        $this->assertSame('no_consent', app(NotificationPlanner::class)->plan($event)['reason']);
    }

    public function test_consent_requirement_can_only_be_dropped_when_the_operator_allows_it(): void
    {
        $rule = $this->enabledRule('invoice.paid');
        $rule->forceFill(['consent_required' => false])->save();
        $event = $this->ingest('invoice.paid', ['whatsapp_consent' => 'unknown']);

        $this->assertSame('no_consent', app(NotificationPlanner::class)->plan($event)['reason']);

        Message::query()->delete();
        config(['wagw.notifications.allow_consent_not_required' => true]);
        $this->assertSame('queued', app(NotificationPlanner::class)->plan($event)['outcome']);
    }

    public function test_opted_out_contact_is_skipped_even_without_a_consent_requirement(): void
    {
        config(['wagw.notifications.allow_consent_not_required' => true]);
        $this->enabledRule('invoice.paid')->forceFill(['consent_required' => false])->save();
        $first = $this->ingest('invoice.paid', ['whatsapp_consent' => 'granted']);
        $this->assertSame('queued', app(NotificationPlanner::class)->plan($first)['outcome']);

        Conversation::query()->update(['opted_out_at' => now()]); // STOP received on the shared number

        $second = $this->ingest('invoice.paid', ['whatsapp_consent' => 'granted'], key: 'invoice.paid:2000');
        $result = app(NotificationPlanner::class)->plan($second);
        $this->assertSame('skipped', $result['outcome']);
        $this->assertSame('opted_out', $result['reason']);
        $this->assertSame(1, Conversation::query()->count());
    }

    public function test_template_must_be_approved(): void
    {
        $rule = $this->enabledRule('invoice.paid');
        $this->paid->forceFill(['meta_status' => 'PAUSED'])->save();
        $event = $this->ingest('invoice.paid', ['whatsapp_consent' => 'granted']);

        $result = app(NotificationPlanner::class)->plan($event);
        $this->assertSame('skipped', $result['outcome']);
        $this->assertSame('template_not_approved', $result['reason']);
        $this->assertSame('template_not_approved', Message::query()->value('skip_reason'));

        // No template at all is the same reason.
        $rule->forceFill(['template_id' => null])->save();
        $other = $this->ingest('invoice.paid', ['whatsapp_consent' => 'granted'], key: 'invoice.paid:3000');
        $this->assertSame('template_not_approved', app(NotificationPlanner::class)->plan($other)['reason']);
    }

    public function test_template_from_another_waba_is_not_sendable(): void
    {
        $this->enabledRule('invoice.paid');
        $this->paid->forceFill(['waba_id' => '999'])->save();
        $event = $this->ingest('invoice.paid', ['whatsapp_consent' => 'granted']);

        $this->assertSame('template_not_approved', app(NotificationPlanner::class)->plan($event)['reason']);
    }

    public function test_missing_payload_field_is_skipped_with_missing_param(): void
    {
        $this->enabledRule('invoice.paid');
        $event = $this->ingest('invoice.paid', ['whatsapp_consent' => 'granted'], invoice: ['id' => 1042, 'total' => self::money(2500)]);

        $result = app(NotificationPlanner::class)->plan($event);
        $this->assertSame('skipped', $result['outcome']);
        $this->assertSame('missing_param', $result['reason']);
        $message = Message::query()->findOrFail($result['message_id']);
        $this->assertSame('missing_param', $message->skip_reason);
        $this->assertNull($message->body);
    }

    public function test_no_recipient_is_recorded_on_the_event(): void
    {
        $this->enabledRule('invoice.paid');
        $event = $this->ingest('invoice.paid', ['whatsapp_consent' => 'granted', 'whatsapp_raw' => null, 'phone_raw' => null]);

        $result = app(NotificationPlanner::class)->plan($event);
        $this->assertSame(['outcome' => 'skipped', 'reason' => 'no_recipient', 'message_id' => null], array_intersect_key($result, array_flip(['outcome', 'reason', 'message_id'])));
        $this->assertSame(0, Message::query()->count());

        $stats = app(EventProcessor::class)->processBatch();
        $this->assertSame(1, $stats['processed']);
        $row = WhmcsEvent::query()->findOrFail($event->id);
        $this->assertSame('processed', $row->status);
        $this->assertSame('skipped: no_recipient', $row->last_error);
        $this->assertNotNull($row->processed_at);
    }

    public function test_invalid_number_is_told_apart_from_a_missing_one(): void
    {
        $this->enabledRule('invoice.paid');
        $event = $this->ingest('invoice.paid', ['whatsapp_consent' => 'granted', 'whatsapp_raw' => '12', 'phone_raw' => 'call me']);

        $this->assertSame('invalid_number', app(NotificationPlanner::class)->plan($event)['reason']);
    }

    public function test_recipient_policy_order(): void
    {
        $rule = $this->enabledRule('invoice.paid');
        $planner = fn () => app(NotificationPlanner::class);

        $rule->forceFill(['recipient_policy' => 'phone_only'])->save();
        $e1 = $this->ingest('invoice.paid', ['whatsapp_consent' => 'granted'], key: 'invoice.paid:1');
        $m1 = Message::query()->findOrFail($planner()->plan($e1)['message_id']);
        $this->assertSame('263771234567', $m1->conversation->waContact->wa_id);

        // whatsapp_field_then_phone falls back to the main phone (local format, normalised with the country).
        $rule->forceFill(['recipient_policy' => 'whatsapp_field_then_phone'])->save();
        $e2 = $this->ingest('invoice.paid', ['whatsapp_consent' => 'granted', 'whatsapp_raw' => null, 'phone_raw' => '0771234567', 'id' => 2], key: 'invoice.paid:2');
        $m2 = Message::query()->findOrFail($planner()->plan($e2)['message_id']);
        $this->assertSame('263771234567', $m2->conversation->waContact->wa_id);

        $rule->forceFill(['recipient_policy' => 'whatsapp_field_only'])->save();
        $e3 = $this->ingest('invoice.paid', ['whatsapp_consent' => 'granted', 'whatsapp_raw' => null, 'id' => 3], key: 'invoice.paid:3');
        $this->assertSame('no_recipient', $planner()->plan($e3)['reason']);
    }

    public function test_disabled_missing_and_directory_only_rules_ignore_the_event(): void
    {
        NotificationRule::seedDefaults($this->inst); // all disabled
        $disabled = $this->ingest('invoice.paid', ['whatsapp_consent' => 'granted']);
        $upserted = $this->ingest('client.upserted', ['whatsapp_consent' => 'granted'], key: 'client.upserted:1:x');

        $plan = app(NotificationPlanner::class)->plan($disabled);
        $this->assertSame('ignored', $plan['outcome']);
        $this->assertSame('rule_disabled', $plan['reason']);
        $this->assertSame('directory_only', app(NotificationPlanner::class)->plan($upserted)['reason']);

        $other = $this->makeInstallation('No rules');
        $event = $this->ingest('invoice.paid', ['whatsapp_consent' => 'granted'], installation: $other);
        $this->assertSame('no_rule', app(NotificationPlanner::class)->plan($event)['reason']);

        $stats = app(EventProcessor::class)->processBatch();
        $this->assertSame(3, $stats['ignored']);
        $this->assertSame(0, Message::query()->count());
        $this->assertSame(3, WhmcsEvent::query()->where('status', 'ignored')->count());
    }

    public function test_named_template_renders_named_parameters(): void
    {
        $template = MessageTemplate::create([
            'waba_id' => $this->number->waba_id, 'meta_template_id' => '333', 'name' => 'service_suspended',
            'language' => 'en_US', 'category' => 'UTILITY', 'meta_status' => 'APPROVED', 'param_style' => 'named',
            'components_json' => [['type' => 'BODY', 'text' => 'Hello {{first_name}}, your service {{service_name}} has been suspended.']],
            'synced_at' => now(),
        ]);
        $this->enabledRule('service.suspended', $template, ['first_name' => 'client.first_name', 'service_name' => 'service.product_name']);
        $event = $this->ingest('service.suspended', ['whatsapp_consent' => 'granted'], key: 'service.suspended:77:2026-12-16');

        $message = Message::query()->findOrFail(app(NotificationPlanner::class)->plan($event)['message_id']);
        $this->assertSame('Hello Jane, your service Starter Hosting has been suspended.', $message->body);
        $this->assertSame([['type' => 'body', 'parameters' => [
            ['type' => 'text', 'text' => 'Jane', 'parameter_name' => 'first_name'],
            ['type' => 'text', 'text' => 'Starter Hosting', 'parameter_name' => 'service_name'],
        ]]], $message->template_params['components']);
    }

    // ----- renderer ------------------------------------------------------------------------------------

    public function test_renderer_fails_on_unmapped_parameter_and_previews_sample_payload(): void
    {
        $renderer = new TemplateRenderer;
        $sample = TemplateRenderer::sampleEnvelope('invoice.paid');

        try {
            $renderer->render($this->paid, ['client.first_name'], $sample);
            $this->fail('Expected MissingParameterException');
        } catch (MissingParameterException $e) {
            $this->assertSame('body', $e->component);
            $this->assertSame('2', $e->key);
        }

        $this->assertSame('Hi Jane, we received your payment for invoice #INV-1042 ($25.00). Thank you!',
            $renderer->preview($this->paid, self::PAID_MAP, $sample));
        $this->assertSame('Hi Jane, we received your payment for invoice #[missing 2] ([missing 3]). Thank you!',
            $renderer->preview($this->paid, ['client.first_name'], $sample));
        $this->assertFalse(TemplateRenderer::mapIsComplete($this->paid, ['client.first_name']));
        $this->assertTrue(TemplateRenderer::mapIsComplete($this->paid, self::PAID_MAP));
        $this->assertSame('Multi line   text', TemplateRenderer::resolvePath(['client' => ['first_name' => "Multi\nline        text"]], 'client.first_name'));
        $this->assertSame('2500', TemplateRenderer::resolvePath($sample, 'invoice.total.minor'));
        $this->assertNull(TemplateRenderer::resolvePath($sample, 'invoice.nope'));
    }

    // ----- event processor -----------------------------------------------------------------------------

    public function test_processor_marks_events_and_retries_then_dead_letters_failures(): void
    {
        $this->enabledRule('invoice.paid');
        $this->number->forceFill(['status' => 'disabled'])->save(); // nothing can send: a retryable failure
        $event = $this->ingest('invoice.paid', ['whatsapp_consent' => 'granted']);
        $processor = app(EventProcessor::class);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $stats = $processor->processBatch();
            $row = WhmcsEvent::query()->findOrFail($event->id);
            $this->assertSame($attempt, $row->attempts);
            $this->assertSame($attempt < 5 ? 'failed' : 'dead', $row->status);
            $this->assertNull($row->claim_token);
            $this->assertStringContainsString('No active WhatsApp number', (string) $row->last_error);
            $this->assertTrue($row->next_attempt_at->isFuture());
            DB::table('whmcs_events')->where('id', $event->id)->update(['next_attempt_at' => now()->subSecond()]);
        }
        $this->assertSame(1, $stats['dead']);
        $this->assertSame(0, $processor->processBatch()['claimed']); // dead is final

        $this->number->forceFill(['status' => 'active'])->save();
        $ok = $this->ingest('invoice.paid', ['whatsapp_consent' => 'granted'], key: 'invoice.paid:4000');
        $stats = $processor->processBatch();
        $this->assertSame(['claimed' => 1, 'processed' => 1], array_intersect_key($stats, ['claimed' => 0, 'processed' => 0]));
        $this->assertSame('processed', $ok->fresh()->status);
        $this->assertNull($ok->fresh()->last_error);
        $this->assertSame(1, Message::query()->where('status', 'queued')->count());
    }

    public function test_processor_masks_phone_numbers_in_the_stored_error(): void
    {
        $this->enabledRule('invoice.paid');
        $event = $this->ingest('invoice.paid', ['whatsapp_consent' => 'granted']);
        $planner = new class extends NotificationPlanner
        {
            public function plan(WhmcsEvent $event, bool $resend = false): array
            {
                throw new \RuntimeException('SQL: insert into messages values (\'+263771234567\', \'jane@example.test\')');
            }
        };

        (new EventProcessor($planner))->processBatch();

        $error = (string) $event->fresh()->last_error;
        $this->assertStringContainsString('RuntimeException', $error);
        $this->assertStringNotContainsString('263771234567', $error);
        $this->assertStringNotContainsString('jane@example.test', $error);
    }

    public function test_sample_preview_money_is_formatted_without_floats(): void
    {
        $sample = TemplateRenderer::sampleEnvelope('invoice.paid');

        $this->assertSame(2500, $sample['subject']['invoice']['total']['minor']);
        $this->assertSame('$25.00', $sample['subject']['invoice']['total']['formatted']);
    }

    public function test_processor_hands_events_back_when_the_budget_is_spent(): void
    {
        $this->enabledRule('invoice.paid');
        $event = $this->ingest('invoice.paid', ['whatsapp_consent' => 'granted']);

        $stats = app(EventProcessor::class)->processBatch(deadline: microtime(true) - 1);

        $this->assertSame(1, $stats['deferred']);
        $row = $event->fresh();
        $this->assertSame('received', $row->status);
        $this->assertSame(0, $row->attempts);
        $this->assertNull($row->claim_token);
        $this->assertSame(0, Message::query()->count());
    }

    // ----- settings UI ---------------------------------------------------------------------------------

    public function test_rules_page_is_super_admin_only_seeds_rules_and_previews_the_sample_payload(): void
    {
        $this->get('/settings/rules')->assertRedirect('/login');
        $this->actingAs($this->admin('agent'))->get('/settings/rules')->assertForbidden();

        $rule = $this->enabledRule('invoice.paid');
        $this->actingAs($this->admin())->get('/settings/rules?installation='.$this->inst->id)
            ->assertOk()
            ->assertSee('invoice.paid')
            ->assertSee('domain.expiry_reminder')
            ->assertSee('Hi Jane, we received your payment for invoice #INV-1042 ($25.00). Thank you!')
            ->assertDontSee('<script>', false)
            ->assertDontSee('style="', false);

        $this->assertSame(14, NotificationRule::query()->where('installation_id', $this->inst->id)->count());
        $this->assertTrue($rule->refresh()->enabled);
    }

    public function test_rule_can_only_be_enabled_with_an_approved_fully_mapped_template(): void
    {
        NotificationRule::seedDefaults($this->inst);
        $rule = NotificationRule::query()->where('installation_id', $this->inst->id)->where('event_type', 'invoice.paid')->firstOrFail();
        $admin = $this->admin();
        $form = ['enabled' => 1, 'template_id' => $this->paid->id, 'recipient_policy' => 'whatsapp_field_then_phone',
            'consent_required' => 1, 'priority' => 2];

        // Not mapped yet.
        $this->actingAs($admin)->post("/settings/rules/{$rule->id}", $form)->assertSessionHasErrors('enabled');
        $this->assertFalse($rule->refresh()->enabled);

        // Not approved.
        $this->paid->forceFill(['meta_status' => 'PENDING'])->save();
        $this->actingAs($admin)->post("/settings/rules/{$rule->id}", $form + ['param_map' => self::PAID_MAP])->assertSessionHasErrors('enabled');
        $this->paid->forceFill(['meta_status' => 'APPROVED'])->save();

        // Consent cannot be dropped while Q-3 is open.
        $this->actingAs($admin)->post("/settings/rules/{$rule->id}", ['consent_required' => 0] + $form + ['param_map' => self::PAID_MAP])
            ->assertSessionHasErrors('consent_required');

        // Save template first (disabled), then map + enable.
        $this->actingAs($admin)->post("/settings/rules/{$rule->id}", ['enabled' => 0] + $form)->assertSessionHasNoErrors();
        $this->actingAs($admin)->post("/settings/rules/{$rule->id}", $form + ['param_map' => self::PAID_MAP])
            ->assertRedirect(route('settings.rules', ['installation' => $this->inst->id]))
            ->assertSessionHasNoErrors();

        $rule->refresh();
        $this->assertTrue($rule->enabled);
        $this->assertSame($this->paid->id, (int) $rule->template_id);
        $this->assertSame(self::PAID_MAP, $rule->param_map);
        $this->assertSame(2, $rule->priority);
        $this->assertSame($admin->id, (int) $rule->updated_by);
        $this->assertTrue(AuditLog::query()->where('action', 'rule_changed')->where('subject_id', $rule->id)->exists());

        // Agents cannot change rules.
        $this->actingAs($this->admin('agent'))->post("/settings/rules/{$rule->id}", ['enabled' => 0] + $form)->assertForbidden();
        $this->assertTrue($rule->refresh()->enabled);
    }

    public function test_bad_param_map_path_is_rejected(): void
    {
        $rule = $this->enabledRule('invoice.paid');
        $this->actingAs($this->admin())->post("/settings/rules/{$rule->id}", [
            'enabled' => 1, 'template_id' => $this->paid->id, 'recipient_policy' => 'phone_only',
            'consent_required' => 1, 'priority' => 1, 'param_map' => ['client.first_name', 'Invoice Number!', 'invoice.total', 'invoice.id'],
        ])->assertSessionHasErrors('param_map');

        $this->assertSame(self::PAID_MAP, $rule->refresh()->param_map);
        $this->assertSame('whatsapp_field_then_phone', $rule->recipient_policy);
    }

    // ----- helpers -------------------------------------------------------------------------------------

    private const PAID_MAP = ['client.first_name', 'invoice.number', 'invoice.total', 'invoice.id'];

    private function positionalTemplate(): MessageTemplate
    {
        return MessageTemplate::create([
            'waba_id' => $this->number->waba_id, 'meta_template_id' => '111', 'name' => 'invoice_paid', 'language' => 'en_US',
            'category' => 'UTILITY', 'meta_status' => 'APPROVED', 'param_style' => 'positional',
            'components_json' => [
                ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Payment received'],
                ['type' => 'BODY', 'text' => 'Hi {{1}}, we received your payment for invoice #{{2}} ({{3}}). Thank you!'],
                ['type' => 'FOOTER', 'text' => 'Reply STOP to opt out'],
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'View', 'url' => 'https://billing.example.test/viewinvoice.php?id={{1}}']]],
            ],
            'synced_at' => now(),
        ]);
    }

    /** @param array<int|string, string>|null $map */
    private function enabledRule(string $eventType, ?MessageTemplate $template = null, ?array $map = null): NotificationRule
    {
        return NotificationRule::create([
            'installation_id' => $this->inst->id, 'event_type' => $eventType, 'enabled' => true,
            'template_id' => ($template ?? $this->paid)->id, 'param_map' => $map ?? self::PAID_MAP,
            'recipient_policy' => 'whatsapp_field_then_phone', 'consent_required' => true,
            'priority' => NotificationRule::DEFAULT_PRIORITIES[$eventType] ?? 5,
        ]);
    }

    private static function money(int $minor): array
    {
        return ['minor' => $minor, 'currency' => 'USD', 'formatted' => '$'.number_format($minor / 100, 2)];
    }

    /**
     * Ingest an envelope through the real EventIngestor (so the directory is upserted) and return the row.
     *
     * @param  array<string, mixed>  $client
     * @param  array<string, mixed>|null  $invoice
     */
    private function ingest(string $type, array $client = [], ?string $key = null, ?array $invoice = null,
        ?Installation $installation = null, string $occurredAt = '2026-12-16T10:00:00Z'): WhmcsEvent
    {
        $subject = match (strtok($type, '.')) {
            'invoice' => ['invoice' => $invoice ?? ['id' => 1042, 'number' => 'INV-1042', 'total' => self::money(2500)]],
            'service' => ['service' => ['id' => 77, 'product_name' => 'Starter Hosting']],
            default => [],
        };
        $envelope = [
            'event_key' => $key ?? $type.':1042',
            'event_type' => $type,
            'schema_version' => 1,
            'occurred_at' => $occurredAt,
            'client' => $client + [
                'id' => 1, 'first_name' => 'Jane', 'last_name' => 'Doe', 'company' => null, 'email' => 'jane@example.test',
                'country' => 'ZW', 'phone_raw' => self::PHONE, 'whatsapp_raw' => self::WHATSAPP,
                'whatsapp_consent' => 'unknown', 'status' => 'Active',
            ],
            'subject' => $subject,
        ];
        $installation ??= $this->inst;
        $result = app(EventIngestor::class)->ingestOne($installation, $envelope);
        $this->assertSame('accepted', $result['result'], json_encode($result));

        return WhmcsEvent::query()->where('installation_id', $installation->id)->where('event_key', $envelope['event_key'])->firstOrFail();
    }

    private function admin(string $role = 'super_admin'): Admin
    {
        return Admin::create(['email' => $role.'-'.uniqid().'@example.test', 'name' => ucfirst($role), 'role' => $role, 'status' => 'active']);
    }
}
