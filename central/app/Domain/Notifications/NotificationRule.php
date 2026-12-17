<?php

namespace App\Domain\Notifications;

use App\Domain\Integrations\Installation;
use App\Domain\Templates\MessageTemplate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Per-installation rule mapping a WHMCS event type to a template (FR-4). Every rule ships disabled.
 *
 * One rule per (installation, event_type) (uq_rule). seedDefaults() creates the full disabled set for an
 * installation. It is idempotent and runs when /settings/rules opens and from NotificationRuleSeeder
 * (db:seed); it is not tied to installation creation so existing rows are never assumed.
 */
class NotificationRule extends Model
{
    public const CREATED_AT = null;

    public const POLICY_WHATSAPP_THEN_PHONE = 'whatsapp_field_then_phone';

    public const POLICY_WHATSAPP_ONLY = 'whatsapp_field_only';

    public const POLICY_PHONE_ONLY = 'phone_only';

    public const POLICIES = [self::POLICY_WHATSAPP_THEN_PHONE, self::POLICY_WHATSAPP_ONLY, self::POLICY_PHONE_ONLY];

    /**
     * Event types that can carry a notification, with the default priority (1 highest .. 9 lowest, §7.1).
     * client.upserted is not here: it never sends, it only feeds the directory (§8.2).
     */
    public const DEFAULT_PRIORITIES = [
        'invoice.paid' => 1,
        'payment.failed' => 2,
        'service.suspended' => 2,
        'invoice.overdue' => 3,
        'ticket.replied' => 3,
        'service.activated' => 4,
        'service.unsuspended' => 4,
        'service.terminated' => 4,
        'domain.registered' => 4,
        'domain.renewed' => 4,
        'invoice.created' => 5,
        'invoice.reminder' => 5,
        'domain.expiry_reminder' => 5,
        'client.created' => 7,
    ];

    /** Human-readable name and group of each event, for the dashboard. */
    public const EVENT_LABELS = [
        'invoice.created' => ['Invoice created', 'Billing'],
        'invoice.reminder' => ['Payment reminder', 'Billing'],
        'invoice.overdue' => ['Invoice overdue', 'Billing'],
        'invoice.paid' => ['Payment received', 'Billing'],
        'payment.failed' => ['Payment failed', 'Billing'],
        'service.activated' => ['Service activated', 'Services'],
        'service.suspended' => ['Service suspended', 'Services'],
        'service.unsuspended' => ['Service reactivated', 'Services'],
        'service.terminated' => ['Service terminated', 'Services'],
        'domain.registered' => ['Domain registered', 'Domains'],
        'domain.renewed' => ['Domain renewed', 'Domains'],
        'domain.expiry_reminder' => ['Domain expiry notice', 'Domains'],
        'ticket.replied' => ['Ticket reply', 'Support'],
        'client.created' => ['Account created', 'Account'],
    ];

    /** Icon (partials/icons) for each event group. */
    public const GROUP_ICONS = ['Billing' => 'receipt', 'Services' => 'box', 'Domains' => 'globe', 'Support' => 'life-buoy', 'Account' => 'user-plus'];

    public static function labelFor(string $eventType): string
    {
        return self::EVENT_LABELS[$eventType][0] ?? ucfirst(str_replace(['.', '_'], ' ', $eventType));
    }

    public static function groupFor(string $eventType): string
    {
        return self::EVENT_LABELS[$eventType][1] ?? 'Other';
    }

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'consent_required' => 'boolean', 'param_map' => 'array', 'priority' => 'integer'];
    }

    public function installation(): BelongsTo
    {
        return $this->belongsTo(Installation::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(MessageTemplate::class, 'template_id');
    }

    /** @return list<string> */
    public static function notifiableEventTypes(): array
    {
        return array_keys(self::DEFAULT_PRIORITIES);
    }

    /**
     * Create the missing default rules for an installation: disabled, no template, consent required.
     * Existing rules are never touched. Returns the number of rules created.
     */
    public static function seedDefaults(Installation|int $installation): int
    {
        $installationId = $installation instanceof Installation ? (int) $installation->getKey() : $installation;
        $now = now()->format('Y-m-d H:i:s');
        $rows = [];
        foreach (self::DEFAULT_PRIORITIES as $eventType => $priority) {
            $rows[] = [
                'installation_id' => $installationId,
                'event_type' => $eventType,
                'enabled' => false,
                'template_id' => null,
                'param_map' => '[]',
                'recipient_policy' => self::POLICY_WHATSAPP_THEN_PHONE,
                'consent_required' => true,
                'priority' => $priority,
                'updated_by' => null,
                'updated_at' => $now,
            ];
        }

        return (int) DB::table('notification_rules')->insertOrIgnore($rows);
    }

    /** seedDefaults() for every installation. Returns the number of rules created. */
    public static function seedDefaultsForAll(): int
    {
        $created = 0;
        foreach (Installation::query()->pluck('id') as $id) {
            $created += self::seedDefaults((int) $id);
        }

        return $created;
    }
}
