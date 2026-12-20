<?php

namespace App\Domain\Webhooks;

use App\Domain\Monitoring\SystemStatus;
use App\Domain\Notifications\NotificationRule;
use App\Domain\Templates\MessageTemplate;
use App\Domain\Templates\TemplateSync;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Template webhooks (ARCHITECTURE.md §8.2, §9.3 "Template paused or disabled", R-4).
 *
 * - message_template_status_update: updates meta_status through TemplateSync::applyStatus(), which
 *   auto-disables (and audits) the enabled rules using a template that leaves APPROVED. Every change away
 *   from APPROVED is also logged and written to system_status 'templates.last_alert' for the alerting (T-21).
 * - message_template_quality_update: updates the quality score.
 * - template_category_update: updates the category (a utility template recategorised as marketing costs
 *   more, R-4) and raises the same alert.
 *
 * Templates not mirrored yet are matched by (WABA id = entry.id, name, language); otherwise the change is
 * ignored and the daily template sync picks the template up.
 */
class TemplateStatusHandler
{
    public const FIELDS = ['message_template_status_update', 'message_template_quality_update', 'template_category_update'];

    public const ALERT_KEY = 'templates.last_alert';

    private const CATEGORIES = ['UTILITY', 'MARKETING', 'AUTHENTICATION'];

    public function __construct(private readonly TemplateSync $sync) {}

    /**
     * @param  array<string, mixed>  $value
     * @return array{updated: int, unknown: int, rules_disabled: int}
     */
    public function handle(string $field, array $value, ?string $wabaId): array
    {
        $stats = ['updated' => 0, 'unknown' => 0, 'rules_disabled' => 0];
        $template = $this->find($value, $wabaId);
        if ($template === null) {
            $stats['unknown']++;
            Log::info('wagw.template.webhook_unknown_template', ['field' => $field, 'meta_template_id' => self::str($value['message_template_id'] ?? null)]);

            return $stats;
        }

        if ($field === 'message_template_status_update') {
            $status = strtoupper((string) self::str($value['event'] ?? null));
            if ($status === '') {
                return $stats;
            }
            $was = $template->meta_status;
            $enabledRules = NotificationRule::query()->where('template_id', $template->id)->where('enabled', true)->count();
            $this->sync->applyStatus((string) $template->meta_template_id, Str::limit($status, 32, ''));
            $template->refresh();
            $stats['updated']++;
            if ($was === 'APPROVED' && $status !== 'APPROVED') {
                // Rules on a PDF template fall back to its text template and stay on (ADR-015).
                $stats['rules_disabled'] = $enabledRules - $this->sync->lastFellBack();
            }
            if ($status !== 'APPROVED' && $was !== $status) {
                $this->alert($template, $status, self::str($value['reason'] ?? null), $stats['rules_disabled']);
            }
        } elseif ($field === 'message_template_quality_update') {
            $quality = self::str($value['new_quality_score'] ?? null);
            if ($quality !== null) {
                $template->forceFill(['quality' => Str::limit(strtoupper($quality), 32, ''), 'synced_at' => now()])->save();
                $stats['updated']++;
            }
        } elseif ($field === 'template_category_update') {
            $category = strtoupper((string) self::str($value['new_category'] ?? null));
            if (in_array($category, self::CATEGORIES, true) && $category !== $template->category) {
                $template->forceFill(['category' => $category, 'synced_at' => now()])->save();
                $stats['updated']++;
                $this->alert($template, 'CATEGORY_'.$category, null, 0);
            }
        }

        return $stats;
    }

    /** @param array<string, mixed> $value */
    private function find(array $value, ?string $wabaId): ?MessageTemplate
    {
        $id = self::str($value['message_template_id'] ?? null);
        if ($id !== null) {
            $template = MessageTemplate::query()->where('meta_template_id', $id)->first();
            if ($template !== null) {
                return $template;
            }
        }

        $name = self::str($value['message_template_name'] ?? null);
        $language = self::str($value['message_template_language'] ?? null);
        if ($wabaId === null || $name === null || $language === null) {
            return null;
        }
        $template = MessageTemplate::query()->where(['waba_id' => $wabaId, 'name' => $name, 'language' => $language])->first();

        return $template !== null && (string) $template->meta_template_id !== '' ? $template : null;
    }

    private function alert(MessageTemplate $template, string $status, ?string $reason, int $rulesDisabled): void
    {
        $facts = [
            'at' => now()->toIso8601String(),
            'template_id' => $template->id,
            'name' => $template->name,
            'language' => $template->language,
            'status' => $status,
            'reason' => $reason !== null ? Str::limit($reason, 100, '') : null,
            'rules_disabled' => $rulesDisabled,
        ];
        SystemStatus::put(self::ALERT_KEY, $facts);
        Log::warning('wagw.template.status_alert', $facts);
    }

    private static function str(mixed $v): ?string
    {
        return is_scalar($v) && trim((string) $v) !== '' ? trim((string) $v) : null;
    }
}
