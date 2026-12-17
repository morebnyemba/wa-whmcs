<?php

namespace Tests\Feature;

use App\Domain\Audit\AuditLog;
use App\Domain\Monitoring\SystemStatus;
use App\Domain\Notifications\NotificationRule;
use App\Domain\Templates\MessageTemplate;
use App\Domain\Templates\TemplateSync;
use App\Domain\WhatsApp\ErrorClassifier;
use App\Domain\WhatsApp\FakeGateway;
use App\Domain\WhatsApp\GatewayException;
use App\Domain\WhatsApp\WhatsAppGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\Support\GatewayFixtures;
use Tests\Support\MetaFixtures;
use Tests\TestCase;

class TemplateSyncTest extends TestCase
{
    use GatewayFixtures, MetaFixtures, RefreshDatabase;

    private FakeGateway $fake;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['wagw.meta.waba_id' => '1234567890']);
        $this->fake = new FakeGateway;
        $this->fake->setTemplates('1234567890', [
            ...$this->metaFixture('templates_page1')['data'],
            ...$this->metaFixture('templates_page2')['data'],
        ]);
        $this->app->instance(WhatsAppGateway::class, $this->fake);
    }

    public function test_templates_are_upserted_with_status_quality_and_style(): void
    {
        $report = app(TemplateSync::class)->run();

        $this->assertSame(3, $report['created']);
        $this->assertSame(1, $report['skipped']); // SERVICE_LEGACY is not a category we store
        $paid = MessageTemplate::query()->where('name', 'invoice_paid')->firstOrFail();
        $this->assertSame('APPROVED', $paid->meta_status);
        $this->assertSame('GREEN', $paid->quality);
        $this->assertSame('positional', $paid->param_style);
        $this->assertSame('1111111111111111', $paid->meta_template_id);
        $this->assertSame('UTILITY', $paid->category);
        $this->assertSame('BODY', $paid->components_json[1]['type']);
        $this->assertNotNull($paid->synced_at);
        $suspended = MessageTemplate::query()->where('name', 'service_suspended')->firstOrFail();
        $this->assertSame('PAUSED', $suspended->meta_status);
        $this->assertSame('named', $suspended->param_style);
        $this->assertFalse($suspended->isSendable());
        $this->assertNotNull(SystemStatus::query()->find('templates.last_sync'));
    }

    public function test_second_run_updates_in_place_without_duplicates(): void
    {
        $sync = app(TemplateSync::class);
        $sync->run();
        $id = MessageTemplate::query()->where('name', 'invoice_paid')->value('id');

        $report = $sync->run();

        $this->assertSame(0, $report['created']);
        $this->assertSame(3, $report['unchanged']);
        $this->assertSame(3, MessageTemplate::query()->count());
        $this->assertSame($id, MessageTemplate::query()->where('name', 'invoice_paid')->value('id'));
    }

    public function test_status_change_away_from_approved_disables_rules_and_audits(): void
    {
        $sync = app(TemplateSync::class);
        $sync->run();
        $paid = MessageTemplate::query()->where('name', 'invoice_paid')->firstOrFail();
        $rule = $this->makeRule($paid, enabled: true);

        $data = $this->metaFixture('templates_page1')['data'];
        $data[0]['status'] = 'PAUSED';
        $this->fake->setTemplates('1234567890', $data);

        $report = $sync->run();

        $this->assertSame('PAUSED', $paid->refresh()->meta_status);
        $this->assertFalse($rule->refresh()->enabled);
        $this->assertSame(1, $report['rules_disabled']);
        $this->assertTrue(AuditLog::query()->where('action', 'rule_auto_disabled')->where('subject_id', $rule->id)->exists());
        // hello_world disappeared from Meta: kept, marked DELETED
        $this->assertSame(TemplateSync::STATUS_DELETED, MessageTemplate::query()->where('name', 'hello_world')->value('meta_status'));
    }

    public function test_apply_status_from_webhook(): void
    {
        $sync = app(TemplateSync::class);
        $sync->run();
        $paid = MessageTemplate::query()->where('name', 'invoice_paid')->firstOrFail();
        $rule = $this->makeRule($paid, enabled: true);

        $this->assertNull($sync->applyStatus('does-not-exist', 'DISABLED'));
        $sync->applyStatus('1111111111111111', 'disabled');

        $this->assertSame('DISABLED', $paid->refresh()->meta_status);
        $this->assertFalse($rule->refresh()->enabled);
    }

    public function test_sync_failure_changes_nothing(): void
    {
        $this->fake->failNextCall(ErrorClassifier::CLASS_AUTH, 190, 'token expired');

        try {
            app(TemplateSync::class)->run();
            $this->fail('Expected GatewayException');
        } catch (GatewayException $e) {
            $this->assertTrue($e->error->isAuth());
        }
        $this->assertSame(0, MessageTemplate::query()->count());
    }

    public function test_parameters_and_preview(): void
    {
        app(TemplateSync::class)->run();
        $paid = MessageTemplate::query()->where('name', 'invoice_paid')->firstOrFail();
        $named = MessageTemplate::query()->where('name', 'service_suspended')->firstOrFail();

        $this->assertSame([
            ['component' => 'body', 'key' => '1'],
            ['component' => 'body', 'key' => '2'],
            ['component' => 'button', 'key' => '1', 'index' => 0],
        ], TemplateSync::parametersOf($paid));
        $this->assertSame(
            'Hi [client.first_name], we received your payment for invoice #[missing 2]. Thank you!',
            TemplateSync::preview($paid, ['client.first_name']),
        );
        $this->assertSame(
            'Hello [client.first_name], your service [service.name] has been suspended.',
            TemplateSync::preview($named, ['first_name' => 'client.first_name', 'service_name' => 'service.name']),
        );
    }

    public function test_save_param_map_validates_and_stores(): void
    {
        $sync = app(TemplateSync::class);
        $sync->run();
        $paid = MessageTemplate::query()->where('name', 'invoice_paid')->firstOrFail();
        $rule = $this->makeRule($paid);

        $sync->saveParamMap($paid, $rule, ['client.first_name', 'invoice.number', 'invoice.id']);
        $this->assertSame(['client.first_name', 'invoice.number', 'invoice.id'], $rule->refresh()->param_map);
        $this->assertTrue(AuditLog::query()->where('action', 'template_param_map_saved')->exists());

        $this->expectException(InvalidArgumentException::class);
        $sync->saveParamMap($paid, $rule, ['client.first_name', 'DROP TABLE', 'x']);
    }

    public function test_save_param_map_rejects_missing_params_and_foreign_rules(): void
    {
        $sync = app(TemplateSync::class);
        $sync->run();
        $paid = MessageTemplate::query()->where('name', 'invoice_paid')->firstOrFail();
        $named = MessageTemplate::query()->where('name', 'service_suspended')->firstOrFail();
        $rule = $this->makeRule($paid);

        foreach ([fn () => $sync->saveParamMap($paid, $rule, ['client.first_name']),
            fn () => $sync->saveParamMap($named, $rule, ['first_name' => 'a', 'service_name' => 'b'])] as $call) {
            try {
                $call();
                $this->fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->assertSame([], $rule->refresh()->param_map);
            }
        }
    }

    private function makeRule(MessageTemplate $template, bool $enabled = false): NotificationRule
    {
        return NotificationRule::create([
            'installation_id' => $this->makeInstallation()->id,
            'event_type' => 'invoice.paid',
            'enabled' => $enabled,
            'template_id' => $template->id,
            'param_map' => [],
        ]);
    }
}
