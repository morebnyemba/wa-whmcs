<?php

namespace App\Domain\Templates;

use App\Domain\Admin\Admin;
use App\Domain\Audit\Audit;
use App\Domain\Monitoring\SystemStatus;
use App\Domain\Notifications\NotificationRule;
use App\Domain\Notifications\RuleAutoLinker;
use App\Domain\WhatsApp\GatewayException;
use App\Domain\WhatsApp\WhatsAppGateway;
use App\Domain\WhatsApp\WhatsappNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Templates module service (FR-5, ADR-006, R-4): mirrors Meta templates into message_templates and
 * manages parameter maps. Templates are never authored here.
 *
 * - run(): pulls every template of each WABA (config wagw.meta.waba_id plus whatsapp_numbers.waba_id)
 *   and upserts by (waba_id, name, language) with status, quality and components. Templates Meta no
 *   longer returns are kept (rules and messages reference them) with meta_status = DELETED.
 * - When a template leaves APPROVED, enabled rules using it are auto-disabled and audited (R-4).
 * - The network call happens outside any DB transaction (§14).
 */
class TemplateSync
{
    public const STATUS_DELETED = 'DELETED';

    private const CATEGORIES = ['UTILITY', 'MARKETING', 'AUTHENTICATION'];

    private int $lastFellBack = 0;

    public function __construct(private readonly WhatsAppGateway $gateway) {}

    /**
     * @return array{wabas: list<string>, created: int, updated: int, unchanged: int, deleted: int, skipped: int, rules_disabled: int, not_approved: list<string>, rules_linked: int}
     *
     * @throws GatewayException when Meta cannot be reached or rejects the token
     */
    public function run(?string $wabaId = null): array
    {
        $wabas = $wabaId !== null ? [$wabaId] : $this->wabaIds();
        $report = ['wabas' => $wabas, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'deleted' => 0,
            'skipped' => 0, 'rules_disabled' => 0, 'not_approved' => []];

        foreach ($wabas as $waba) {
            $remote = $this->gateway->listTemplates($waba); // network first, then short DB work
            $this->apply($waba, $remote, $report);
        }

        // 0.2.8: rules pick up their recommended templates once those are APPROVED (never enabled here).
        $report['rules_linked'] = (new RuleAutoLinker)->run()['linked'];

        if ($wabas !== []) {
            SystemStatus::put('meta.last_ok', ['at' => now()->toIso8601String(), 'source' => 'template_sync']);
        }
        SystemStatus::put('templates.last_sync', [
            'at' => now()->toIso8601String(),
            'created' => $report['created'],
            'updated' => $report['updated'],
            'deleted' => $report['deleted'],
            'rules_disabled' => $report['rules_disabled'],
            'not_approved' => $report['not_approved'],
        ]);

        return $report;
    }

    /**
     * Apply a single status change (e.g. from a message_template_status_update webhook, T-15).
     * Returns the template, or null when it is not mirrored yet (then call run()).
     */
    public function applyStatus(string $metaTemplateId, string $status): ?MessageTemplate
    {
        $template = MessageTemplate::query()->where('meta_template_id', $metaTemplateId)->first();
        if ($template === null) {
            return null;
        }
        $status = strtoupper($status);
        $was = $template->meta_status;
        $template->forceFill(['meta_status' => $status, 'synced_at' => now()])->save();
        if ($was === 'APPROVED' && $status !== 'APPROVED') {
            $this->disableRulesFor($template);
        }
        if ($was !== 'APPROVED' && $status === 'APPROVED') {
            (new RuleAutoLinker)->run();
        }

        return $template;
    }

    /**
     * Placeholders a template expects, in order: positional "1","2",... or named keys.
     * Covers HEADER (text), BODY and URL button parameters.
     *
     * @return list<array{component: string, key: string, index?: int}>
     */
    public static function parametersOf(MessageTemplate $template): array
    {
        $params = [];
        foreach ((array) $template->components_json as $component) {
            $type = strtoupper((string) ($component['type'] ?? ''));
            if (in_array($type, ['HEADER', 'BODY'], true)) {
                if ($type === 'HEADER' && strtoupper((string) ($component['format'] ?? 'TEXT')) !== 'TEXT') {
                    continue; // media headers take a media link, not a payload field
                }
                foreach (self::placeholders((string) ($component['text'] ?? '')) as $key) {
                    $params[] = ['component' => strtolower($type), 'key' => $key];
                }
            }
            if ($type === 'BUTTONS') {
                foreach ((array) ($component['buttons'] ?? []) as $i => $button) {
                    if (strtoupper((string) ($button['type'] ?? '')) === 'URL') {
                        foreach (self::placeholders((string) ($button['url'] ?? '')) as $key) {
                            $params[] = ['component' => 'button', 'key' => $key, 'index' => (int) $i];
                        }
                    }
                }
            }
        }

        return $params;
    }

    /** Format of the template's HEADER (TEXT, DOCUMENT, IMAGE, ...), or null without a header. */
    public static function headerFormat(MessageTemplate $template): ?string
    {
        foreach ((array) $template->components_json as $component) {
            if (strtoupper((string) ($component['type'] ?? '')) === 'HEADER') {
                return strtoupper((string) ($component['format'] ?? 'TEXT'));
            }
        }

        return null;
    }

    /** Body text of a template, for previews. */
    public static function bodyText(MessageTemplate $template): string
    {
        foreach ((array) $template->components_json as $component) {
            if (strtoupper((string) ($component['type'] ?? '')) === 'BODY') {
                return (string) ($component['text'] ?? '');
            }
        }

        return '';
    }

    /**
     * Preview: the body with each placeholder replaced by its mapped payload path, e.g. "Hi [client.first_name]".
     *
     * @param  array<int|string, string>  $paramMap  list (positional) or name => path (named)
     */
    public static function preview(MessageTemplate $template, array $paramMap): string
    {
        $positional = $template->param_style !== 'named';
        $params = self::parametersOf($template);
        $values = array_values($paramMap);

        return (string) preg_replace_callback('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', function ($m) use ($paramMap, $positional, $params, $values) {
            $key = $m[1];
            if ($positional) {
                $idx = null;
                foreach ($params as $i => $p) {
                    if ($p['component'] === 'body' && $p['key'] === $key) {
                        $idx = $i;
                        break;
                    }
                }
                $path = $idx === null ? null : ($values[$idx] ?? null);
            } else {
                $path = $paramMap[$key] ?? null;
            }

            return $path === null || $path === '' ? '[missing '.$key.']' : '['.$path.']';
        }, self::bodyText($template));
    }

    /**
     * Save a rule's parameter map for this template (POST /settings/templates/{id}).
     * Validates that it covers exactly the template's placeholders and that each value is a payload path.
     *
     * @param  array<int|string, string|null>  $paramMap
     *
     * @throws InvalidArgumentException with a human message on a bad map
     */
    public function saveParamMap(MessageTemplate $template, NotificationRule $rule, array $paramMap, ?Admin $admin = null): NotificationRule
    {
        if ((int) $rule->template_id !== (int) $template->id) {
            throw new InvalidArgumentException('That rule does not use this template.');
        }

        $keys = array_column(self::parametersOf($template), 'key');
        $map = [];
        if ($template->param_style === 'named') {
            foreach ($keys as $key) {
                $map[$key] = trim((string) ($paramMap[$key] ?? ''));
            }
        } else {
            foreach (array_keys($keys) as $i) {
                $map[] = trim((string) (array_values($paramMap)[$i] ?? ''));
            }
        }

        foreach ($map as $key => $path) {
            if ($path === '') {
                throw new InvalidArgumentException('Parameter '.(is_int($key) ? $key + 1 : $key).' needs a payload field.');
            }
            if (! preg_match('/^[a-z][a-z0-9_]*(\.[a-z0-9_]+){0,5}$/', $path)) {
                throw new InvalidArgumentException("\"{$path}\" is not a payload field path (e.g. client.first_name).");
            }
        }

        $rule->forceFill(['param_map' => $map, 'updated_by' => $admin?->getKey(), 'updated_at' => now()])->save();

        Audit::record('template_param_map_saved', $rule, ['template_id' => $template->id, 'params' => count($map)], admin: $admin);

        return $rule;
    }

    /** @return list<string> */
    private function wabaIds(): array
    {
        $ids = WhatsappNumber::query()->where('status', 'active')->distinct()->pluck('waba_id')->all();
        $configured = config('wagw.meta.waba_id');
        if (is_string($configured) && $configured !== '') {
            array_unshift($ids, $configured);
        }

        return array_values(array_unique(array_filter(array_map('strval', $ids))));
    }

    /**
     * @param  list<array<string, mixed>>  $remote
     * @param  array<string, mixed>  $report
     */
    private function apply(string $waba, array $remote, array &$report): void
    {
        $now = now();
        $seen = [];

        DB::transaction(function () use ($waba, $remote, &$report, $now, &$seen) {
            foreach ($remote as $tpl) {
                $name = (string) ($tpl['name'] ?? '');
                $language = (string) ($tpl['language'] ?? '');
                $category = strtoupper((string) ($tpl['category'] ?? ''));
                if ($name === '' || $language === '' || ! in_array($category, self::CATEGORIES, true)) {
                    $report['skipped']++;
                    Log::warning('wagw.template_sync.skipped', ['waba_id' => $waba, 'name' => $name, 'category' => $category]);

                    continue;
                }

                $attributes = [
                    'meta_template_id' => (string) ($tpl['id'] ?? ''),
                    'category' => $category,
                    'meta_status' => strtoupper((string) ($tpl['status'] ?? 'UNKNOWN')),
                    'quality' => isset($tpl['quality_score']['score']) ? (string) $tpl['quality_score']['score'] : null,
                    'param_style' => strtoupper((string) ($tpl['parameter_format'] ?? 'POSITIONAL')) === 'NAMED' ? 'named' : 'positional',
                    'components_json' => array_values((array) ($tpl['components'] ?? [])),
                ];

                $existing = MessageTemplate::query()
                    ->where(['waba_id' => $waba, 'name' => $name, 'language' => $language])->first();

                if ($existing === null) {
                    $template = MessageTemplate::create(['waba_id' => $waba, 'name' => $name, 'language' => $language]
                        + $attributes + ['synced_at' => $now]);
                    $report['created']++;
                } else {
                    $template = $existing;
                    $wasApproved = $existing->meta_status === 'APPROVED';
                    $existing->fill($attributes);
                    $dirty = $existing->isDirty();
                    $existing->synced_at = $now;
                    $existing->save();
                    $report[$dirty ? 'updated' : 'unchanged']++;
                    if ($wasApproved && $template->meta_status !== 'APPROVED') {
                        $report['rules_disabled'] += $this->disableRulesFor($template);
                    }
                }

                if ($template->meta_status !== 'APPROVED') {
                    $report['not_approved'][] = $name.' ('.$language.'): '.$template->meta_status;
                }
                $seen[] = $template->id;
            }

            // Gone from Meta: keep the row (FKs), mark it DELETED, stop rules using it.
            $gone = MessageTemplate::query()->where('waba_id', $waba)
                ->whereNotIn('id', $seen ?: [0])->where('meta_status', '!=', self::STATUS_DELETED)->get();
            foreach ($gone as $template) {
                $template->forceFill(['meta_status' => self::STATUS_DELETED, 'synced_at' => $now])->save();
                $report['deleted']++;
                $report['rules_disabled'] += $this->disableRulesFor($template);
            }
        });
    }

    /**
     * A template stopped being APPROVED: every enabled rule on it is switched off, except that a rule on an
     * ADR-015 PDF template moves back to its text fallback (when that is APPROVED on the same WABA) and stays
     * on, so invoice notices keep going. Once the PDF template is approved again, RuleAutoLinker moves the
     * rule back. Returns the number of rules switched off; lastFellBack() gives the number that fell back.
     */
    private function disableRulesFor(MessageTemplate $template): int
    {
        $this->lastFellBack = 0;
        $fallback = self::approvedFallbackFor($template);
        $fallbackMap = $fallback !== null ? TemplateLibrary::suggestedMap($fallback) : [];
        if ($fallback !== null && $fallbackMap === [] && self::parametersOf($fallback) !== []) {
            $fallback = null; // the text template was edited in Meta: its fields cannot be mapped automatically
        }

        $rules = NotificationRule::query()->where('template_id', $template->id)->where('enabled', true)->get();
        $disabled = 0;
        foreach ($rules as $rule) {
            if ($fallback !== null) {
                $rule->forceFill(['template_id' => $fallback->id, 'param_map' => $fallbackMap, 'updated_at' => now()])->save();
                Audit::record('rule_fell_back', $rule, ['template_id' => $template->id, 'template_status' => $template->meta_status,
                    'fallback_template_id' => $fallback->id]);
                $this->lastFellBack++;

                continue;
            }
            $rule->forceFill(['enabled' => false, 'updated_at' => now()])->save();
            Audit::record('rule_auto_disabled', $rule, ['template_id' => $template->id, 'template_status' => $template->meta_status]);
            $disabled++;
        }
        if ($rules->isNotEmpty()) {
            Log::warning('wagw.template_not_approved', ['template_id' => $template->id, 'status' => $template->meta_status,
                'rules_disabled' => $disabled, 'rules_fell_back' => $this->lastFellBack]);
        }

        return $disabled;
    }

    /** Rules moved to their text fallback by the last status change (instead of being switched off). */
    public function lastFellBack(): int
    {
        return $this->lastFellBack;
    }

    /** The APPROVED text fallback (same WABA and language) of an ADR-015 PDF library template, or null. */
    private static function approvedFallbackFor(MessageTemplate $template): ?MessageTemplate
    {
        $entry = TemplateLibrary::find((string) $template->name, (string) $template->language);
        $fallback = $entry !== null ? TemplateLibrary::fallbackOf($entry) : null;
        if ($fallback === null) {
            return null;
        }

        return MessageTemplate::query()->where('waba_id', $template->waba_id)->where('name', $fallback['name'])
            ->where('language', $fallback['language'])->where('meta_status', 'APPROVED')->first();
    }

    /** @return list<string> */
    private static function placeholders(string $text): array
    {
        preg_match_all('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', $text, $m);

        return array_values(array_unique($m[1]));
    }
}
