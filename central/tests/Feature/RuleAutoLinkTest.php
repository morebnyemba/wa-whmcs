<?php

namespace Tests\Feature;

use App\Domain\Admin\Admin;
use App\Domain\Notifications\NotificationRule;
use App\Domain\Notifications\RuleAutoLinker;
use App\Domain\Templates\MessageTemplate;
use App\Domain\Templates\TemplateLibrary;
use App\Domain\Templates\TemplateSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\GatewayFixtures;
use Tests\TestCase;

/** 0.2.8: rules link themselves to their APPROVED recommended templates, parameters mapped; never enabled. */
class RuleAutoLinkTest extends TestCase
{
    use GatewayFixtures, RefreshDatabase;

    public function test_opening_rules_links_approved_library_templates_with_their_map_but_never_enables(): void
    {
        $inst = $this->makeInstallation();
        $tpl = $this->libraryTemplate('service.suspended');
        $this->libraryTemplate('invoice.paid', 'PENDING');

        $this->actingAs($this->superAdmin())->get('/settings/rules')->assertOk()->assertSee('Linked 1 rule');

        $rule = $this->rule($inst->id, 'service.suspended');
        $this->assertSame($tpl->id, (int) $rule->template_id);
        $this->assertSame(['client.first_name', 'service.product_name'], array_values((array) $rule->param_map));
        $this->assertFalse($rule->enabled);
        $this->assertNull($this->rule($inst->id, 'invoice.paid')->template_id, 'a template not yet approved is not linked');

        // Idempotent: nothing more to link the second time.
        $this->assertSame(['linked' => 0, 'mapped' => 0], app(RuleAutoLinker::class)->run());
    }

    public function test_enabling_with_a_library_template_fills_the_map_itself(): void
    {
        $inst = $this->makeInstallation();
        NotificationRule::seedDefaults($inst);
        $tpl = $this->libraryTemplate('service.suspended');
        $rule = $this->rule($inst->id, 'service.suspended');

        // Template chosen and enabled in one save, no parameter fields sent: this used to be refused.
        $this->actingAs($this->superAdmin())->post('/settings/rules/'.$rule->id, [
            'enabled' => 1, 'template_id' => $tpl->id, 'recipient_policy' => NotificationRule::POLICY_WHATSAPP_THEN_PHONE,
            'consent_required' => 1, 'priority' => 2,
        ])->assertSessionHasNoErrors();

        $rule->refresh();
        $this->assertTrue($rule->enabled);
        $this->assertSame(['client.first_name', 'service.product_name'], array_values((array) $rule->param_map));
    }

    public function test_admin_mappings_are_kept_and_only_blanks_are_filled(): void
    {
        $inst = $this->makeInstallation();
        NotificationRule::seedDefaults($inst);
        $tpl = $this->libraryTemplate('service.suspended');
        $rule = $this->rule($inst->id, 'service.suspended');
        $rule->forceFill(['template_id' => $tpl->id, 'param_map' => ['client.company', '']])->save();

        $this->assertSame(['linked' => 0, 'mapped' => 1], app(RuleAutoLinker::class)->run());
        $this->assertSame(['client.company', 'service.product_name'], array_values((array) $rule->refresh()->param_map));
    }

    public function test_a_template_edited_in_meta_is_not_linked_and_enabling_explains_why(): void
    {
        $inst = $this->makeInstallation();
        NotificationRule::seedDefaults($inst);
        $edited = MessageTemplate::create([
            'waba_id' => '1', 'meta_template_id' => '777', 'name' => 'service_suspended_notice', 'language' => 'en_US',
            'category' => 'UTILITY', 'meta_status' => 'APPROVED', 'param_style' => 'positional',
            'components_json' => [['type' => 'BODY', 'text' => 'Hi {{1}}, {{2}} is off, see {{3}}.']], 'synced_at' => now(),
        ]);
        app(RuleAutoLinker::class)->run();
        $rule = $this->rule($inst->id, 'service.suspended');
        $this->assertNull($rule->template_id);

        $this->actingAs($this->superAdmin())->post('/settings/rules/'.$rule->id, [
            'enabled' => 1, 'template_id' => $edited->id, 'recipient_policy' => NotificationRule::POLICY_WHATSAPP_THEN_PHONE,
            'consent_required' => 1, 'priority' => 2,
        ])->assertSessionHasErrors('enabled');
        $this->assertFalse($rule->refresh()->enabled);
    }

    public function test_approval_by_webhook_links_rules(): void
    {
        $inst = $this->makeInstallation();
        NotificationRule::seedDefaults($inst);
        $tpl = $this->libraryTemplate('service.suspended', 'PENDING');

        app(TemplateSync::class)->applyStatus((string) $tpl->meta_template_id, 'APPROVED');

        $this->assertSame($tpl->id, (int) $this->rule($inst->id, 'service.suspended')->template_id);
    }

    private function libraryTemplate(string $eventType, string $status = 'APPROVED'): MessageTemplate
    {
        $t = TemplateLibrary::forEvent($eventType);

        return MessageTemplate::create([
            'waba_id' => '100000000000001', 'meta_template_id' => (string) random_int(10000, 99999), 'name' => $t['name'],
            'language' => $t['language'], 'category' => 'UTILITY', 'meta_status' => $status, 'param_style' => 'positional',
            'components_json' => [['type' => 'HEADER', 'format' => 'TEXT', 'text' => $t['header']],
                ['type' => 'BODY', 'text' => $t['body']], ['type' => 'FOOTER', 'text' => $t['footer']]],
            'synced_at' => now(),
        ]);
    }

    private function rule(int $installationId, string $eventType): NotificationRule
    {
        return NotificationRule::query()->where('installation_id', $installationId)->where('event_type', $eventType)->sole();
    }

    private function superAdmin(): Admin
    {
        return Admin::create(['email' => 'owner'.Str::random(5).'@example.test', 'name' => 'Owner', 'role' => 'super_admin', 'status' => 'active']);
    }
}
