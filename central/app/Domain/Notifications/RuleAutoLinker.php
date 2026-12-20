<?php

namespace App\Domain\Notifications;

use App\Domain\Audit\Audit;
use App\Domain\Templates\MessageTemplate;
use App\Domain\Templates\TemplateLibrary;
use App\Domain\Templates\TemplateRenderer;
use App\Domain\Templates\TemplateSync;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Links rules to the recommended templates automatically (0.2.8, ADR-014 addendum; PDF upgrade 0.2.9, ADR-015).
 *
 * For each rule, the library names the template for its event (resources/templates/whatsapp-library.json).
 * When that template is APPROVED on Meta:
 * - a rule with no template gets it, with the library's parameter map;
 * - a rule that uses a library template but has unmapped parameters gets the missing slots filled.
 * A slot an admin already mapped is never changed, a rule with another template is left alone, and no rule
 * is ever enabled here: turning a rule on (and so sending) stays an admin decision.
 * Idempotent; runs when Settings > Rules opens and after a template sync or approval.
 */
class RuleAutoLinker
{
    /**
     * @return array{linked: int, mapped: int}
     */
    public function run(?int $installationId = null): array
    {
        $approved = MessageTemplate::query()->where('meta_status', 'APPROVED')->get()
            ->groupBy(fn (MessageTemplate $t) => $t->name);
        $stats = ['linked' => 0, 'mapped' => 0];
        if ($approved->isEmpty()) {
            return $stats;
        }

        $rules = NotificationRule::query()->with('template')
            ->when($installationId !== null, fn ($q) => $q->where('installation_id', $installationId))->get();

        foreach ($rules as $rule) {
            $template = $rule->template;
            $map = (array) $rule->param_map;

            if ($template === null) {
                $template = self::libraryTemplateFor($rule->event_type, $approved);
                if ($template === null) {
                    continue;
                }
                $suggested = TemplateLibrary::suggestedMap($template);
                if ($suggested === [] && TemplateSync::parametersOf($template) !== []) {
                    continue; // edited in Meta so its placeholders no longer match the library: an admin maps it
                }
                DB::transaction(function () use ($rule, $template, $suggested) {
                    $rule->forceFill(['template_id' => $template->id, 'param_map' => $suggested, 'updated_at' => now()])->save();
                });
                Audit::record('rule_auto_linked', $rule, ['event_type' => $rule->event_type, 'template_id' => $template->id], admin: null);
                $stats['linked']++;

                continue;
            }

            // ADR-015: a rule on a text invoice template moves to its approved PDF version (same WABA), but only
            // while its map is still the library's, so a customised rule is left alone. Enabled stays as it was.
            $upgrade = self::pdfUpgradeFor($template, $approved);
            if ($upgrade !== null && array_values($map) === array_values(TemplateLibrary::suggestedMap($template))) {
                $upgradeMap = TemplateLibrary::suggestedMap($upgrade);
                if ($upgradeMap !== []) {
                    $rule->forceFill(['template_id' => $upgrade->id, 'param_map' => $upgradeMap, 'updated_at' => now()])->save();
                    Audit::record('rule_auto_linked', $rule, ['event_type' => $rule->event_type, 'template_id' => $upgrade->id, 'upgraded_from' => $template->id], admin: null);
                    $stats['linked']++;

                    continue;
                }
            }

            if (TemplateRenderer::mapIsComplete($template, $map)) {
                continue;
            }
            $filled = self::fillBlanks($map, TemplateLibrary::suggestedMap($template));
            if ($filled !== $map && TemplateRenderer::mapIsComplete($template, $filled)) {
                $rule->forceFill(['param_map' => $filled, 'updated_at' => now()])->save();
                Audit::record('rule_auto_mapped', $rule, ['event_type' => $rule->event_type, 'template_id' => $template->id], admin: null);
                $stats['mapped']++;
            }
        }

        return $stats;
    }

    /**
     * Keeps every slot already mapped; fills only the empty ones from the suggestion.
     *
     * @param  array<int|string, mixed>  $map
     * @param  array<int|string, string>  $suggested
     * @return array<int|string, mixed>
     */
    public static function fillBlanks(array $map, array $suggested): array
    {
        foreach ($suggested as $slot => $path) {
            if (trim((string) ($map[$slot] ?? '')) === '') {
                $map[$slot] = $path;
            }
        }
        if ($map !== [] && count(array_filter(array_keys($map), 'is_int')) === count($map)) {
            ksort($map);
        }

        return $map;
    }

    /**
     * The APPROVED PDF-header library template whose fallback is $template, on the same WABA, or null.
     *
     * @param  Collection<string, Collection<int, MessageTemplate>>  $approved
     */
    private static function pdfUpgradeFor(MessageTemplate $template, $approved): ?MessageTemplate
    {
        foreach (TemplateLibrary::all() as $entry) {
            if (! TemplateLibrary::hasDocumentHeader($entry) || ($entry['fallback'] ?? null) !== $template->name
                || $entry['language'] !== $template->language) {
                continue;
            }

            return $approved->get((string) $entry['name'])?->first(fn (MessageTemplate $t) => $t->language === $template->language
                && $t->waba_id === $template->waba_id);
        }

        return null;
    }

    /**
     * The APPROVED copy of the library template for an event: the library's language first, else any.
     *
     * @param  Collection<string, Collection<int, MessageTemplate>>  $approved
     */
    private static function libraryTemplateFor(string $eventType, $approved): ?MessageTemplate
    {
        foreach (TemplateLibrary::all() as $entry) {
            if (($entry['event_type'] ?? null) !== $eventType) {
                continue;
            }
            $candidates = $approved->get((string) $entry['name']);
            if ($candidates === null) {
                continue;
            }

            return $candidates->firstWhere('language', (string) $entry['language']) ?? $candidates->first();
        }

        return null;
    }
}
