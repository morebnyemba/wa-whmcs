<?php

namespace App\Http\Controllers\Settings;

use App\Domain\Admin\Admin;
use App\Domain\Audit\Audit;
use App\Domain\Integrations\Installation;
use App\Domain\Notifications\NotificationRule;
use App\Domain\Notifications\RuleAutoLinker;
use App\Domain\Templates\MessageTemplate;
use App\Domain\Templates\TemplateLibrary;
use App\Domain\Templates\TemplateRenderer;
use App\Domain\Templates\TemplateSync;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * /settings/rules: the rule grid per installation with a preview on a sample payload (super_admin,
 * §8.1, FR-4/FR-5). A rule can only be enabled with an APPROVED template whose parameters are all mapped.
 */
class RuleController extends Controller
{
    public function index(Request $request, TemplateRenderer $renderer, RuleAutoLinker $linker): View
    {
        NotificationRule::seedDefaultsForAll(); // idempotent: every installation has every rule, disabled by default
        // 0.2.8: link each rule to its APPROVED recommended template and fill unmapped parameters (never enables).
        $linked = $linker->run();

        $installations = Installation::query()->orderBy('name')->get(['id', 'name', 'status']);
        $selected = $installations->firstWhere('id', (int) $request->query('installation'))
            ?? $installations->first();

        $rules = $selected === null ? collect() : NotificationRule::query()->with('template')
            ->where('installation_id', $selected->id)->orderBy('priority')->orderBy('event_type')->get();

        $previews = [];
        foreach ($rules as $rule) {
            $previews[$rule->id] = $rule->template !== null
                ? $renderer->preview($rule->template, (array) $rule->param_map, TemplateRenderer::sampleEnvelope($rule->event_type))
                : null;
        }

        return view('settings.rules', [
            'installations' => $installations,
            'selected' => $selected,
            'rules' => $rules,
            'templates' => MessageTemplate::query()->orderBy('name')->orderBy('language')->get(),
            'previews' => $previews,
            'policies' => NotificationRule::POLICIES,
            'consentOverride' => (bool) config('wagw.notifications.allow_consent_not_required', false),
            'autoLinked' => $linked,
        ]);
    }

    /**
     * POST /settings/rules/enable-linked (0.2.12): switches on every rule of one installation that has an
     * APPROVED template with every parameter mapped. Consent stays required, so clients without consent are
     * still skipped. Each rule change is audited.
     */
    public function enableLinked(Request $request): RedirectResponse
    {
        $data = $request->validate(['installation_id' => ['required', 'integer', Rule::exists('installations', 'id')]]);
        $installationId = (int) $data['installation_id'];
        /** @var Admin|null $admin */
        $admin = $request->user() instanceof Admin ? $request->user() : null;

        $enabled = [];
        $rules = NotificationRule::query()->with('template')->where('installation_id', $installationId)->where('enabled', false)->get();
        foreach ($rules as $rule) {
            $template = $rule->template;
            if ($template === null || ! $template->isSendable() || ! TemplateRenderer::mapIsComplete($template, (array) $rule->param_map)) {
                continue;
            }
            $rule->forceFill(['enabled' => true, 'updated_by' => $admin?->getKey(), 'updated_at' => now()])->save();
            Audit::record('rule_changed', $rule, ['event_type' => $rule->event_type, 'fields' => ['enabled'], 'enabled' => true, 'bulk' => true], admin: $admin);
            $enabled[] = NotificationRule::labelFor($rule->event_type);
        }

        $back = redirect()->route('settings.rules', ['installation' => $installationId]);
        $left = $rules->count() - count($enabled);

        return $enabled === []
            ? $back->with('status', 'No rule could be switched on: every remaining rule still needs an approved template.')
            : $back->with('status', 'Switched on '.count($enabled).' '.(count($enabled) === 1 ? 'rule' : 'rules').': '.implode(', ', $enabled).'.'
                .($left > 0 ? " {$left} still need an approved template." : ''));
    }

    public function update(Request $request, NotificationRule $rule, TemplateSync $sync): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'template_id' => ['nullable', 'integer', Rule::exists('message_templates', 'id')],
            'recipient_policy' => ['required', Rule::in(NotificationRule::POLICIES)],
            'consent_required' => ['required', 'boolean'],
            'priority' => ['required', 'integer', 'between:1,9'],
            'param_map' => ['sometimes', 'array'],
            'param_map.*' => ['nullable', 'string', 'max:120'],
        ]);
        $back = redirect()->route('settings.rules', ['installation' => $rule->installation_id]);

        $enabled = (bool) $data['enabled'];
        $consentRequired = (bool) $data['consent_required'];
        $templateId = isset($data['template_id']) ? (int) $data['template_id'] : null;
        $template = $templateId !== null ? MessageTemplate::query()->find($templateId) : null;

        if (! $consentRequired && ! config('wagw.notifications.allow_consent_not_required', false)) {
            return $back->withErrors(['consent_required' => 'Consent is required for every rule until the consent policy (Q-3) is decided and WAGW_ALLOW_CONSENT_NOT_REQUIRED is turned on.']);
        }

        $templateChanged = $templateId !== ($rule->template_id !== null ? (int) $rule->template_id : null);
        // The parameter fields on the form belong to the previous template, so a template change starts an
        // empty map (map it after saving). An all-blank submission leaves the stored map alone.
        $submitted = array_filter((array) ($data['param_map'] ?? []), fn ($v) => trim((string) $v) !== '');
        $paramMap = match (true) {
            $templateChanged => [],
            $submitted !== [] => $data['param_map'],
            default => (array) $rule->param_map,
        };
        // 0.2.8: a recommended template's parameters link themselves; only slots left blank are filled.
        if ($template !== null && ! TemplateRenderer::mapIsComplete($template, $paramMap)) {
            $paramMap = RuleAutoLinker::fillBlanks($paramMap, TemplateLibrary::suggestedMap($template));
        }

        if ($enabled) {
            if ($template === null || ! $template->isSendable()) {
                return $back->withErrors(['enabled' => "{$rule->event_type}: choose an APPROVED template before enabling the rule."]);
            }
            if (! TemplateRenderer::mapIsComplete($template, $paramMap)) {
                return $back->withErrors(['enabled' => "{$rule->event_type}: this template's parameters could not be linked automatically (it is not one of the recommended templates, or it was changed in WhatsApp Manager). Open the rule, fill in a payload field for each parameter, then enable it."]);
            }
        }

        /** @var Admin|null $admin */
        $admin = $request->user() instanceof Admin ? $request->user() : null;
        $before = $rule->only(['enabled', 'template_id', 'recipient_policy', 'consent_required', 'priority']);

        try {
            DB::transaction(function () use ($rule, $enabled, $templateId, $data, $consentRequired, $paramMap, $templateChanged, $template, $sync, $admin) {
                $rule->forceFill([
                    'enabled' => $enabled,
                    'template_id' => $templateId,
                    'recipient_policy' => $data['recipient_policy'],
                    'consent_required' => $consentRequired,
                    'priority' => (int) $data['priority'],
                    'param_map' => $templateChanged || $template === null ? [] : (array) $rule->param_map,
                    'updated_by' => $admin?->getKey(),
                    'updated_at' => now(),
                ])->save();

                if ($template !== null && $paramMap !== [] && $paramMap !== (array) $rule->param_map) {
                    $sync->saveParamMap($template, $rule, $paramMap, $admin); // validates paths, audits
                }
            });
        } catch (InvalidArgumentException $e) {
            return $back->withErrors(['param_map' => $e->getMessage()])->withInput();
        }

        $after = $rule->refresh()->only(['enabled', 'template_id', 'recipient_policy', 'consent_required', 'priority']);
        $changed = array_keys(array_filter($after, fn ($v, $k) => $before[$k] != $v, ARRAY_FILTER_USE_BOTH));
        Audit::record('rule_changed', $rule, ['event_type' => $rule->event_type, 'fields' => $changed, 'enabled' => $rule->enabled], admin: $admin);

        return $back->with('status', "Saved the {$rule->event_type} rule.");
    }
}
