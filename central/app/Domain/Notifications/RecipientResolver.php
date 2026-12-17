<?php

namespace App\Domain\Notifications;

use App\Domain\Contacts\DirectoryUpserter;
use App\Domain\Contacts\PhoneNormalizer;
use App\Domain\Contacts\WaContact;
use App\Domain\Contacts\WhmcsClient;
use App\Domain\Conversations\Conversation;

/**
 * Recipient, consent and opt-out checks for a notification (FR-6, ADR-012).
 *
 * Sources, newest first: the directory row (whmcs_clients, kept current by DirectoryUpserter and never
 * overwritten by an older snapshot) and then the event's own client block. The directory therefore
 * wins for numbers and consent, so a consent withdrawal that arrived after the event is respected.
 * The event block is used when the directory has no row for the client yet, and to tell a missing
 * WhatsApp number from an invalid one (the directory keeps no whatsapp_raw).
 *
 * Policy order (rule.recipient_policy):
 *   whatsapp_field_then_phone: WhatsApp custom field, then the main phone;
 *   whatsapp_field_only / phone_only: that source only.
 * Nothing valid found: reason "invalid_number" when a candidate had a value that did not normalise,
 * otherwise "no_recipient".
 */
class RecipientResolver
{
    public const REASON_NO_RECIPIENT = 'no_recipient';

    public const REASON_INVALID_NUMBER = 'invalid_number';

    public function __construct(private readonly PhoneNormalizer $phones = new PhoneNormalizer) {}

    /**
     * Source is 'whatsapp' or 'phone'; reason is set when e164 is null.
     *
     * @param  array<string, mixed>  $client  the event's client block (§8.2)
     * @return array{e164: ?string, wa_id: ?string, source: ?string, reason: ?string, consent: string, client_ref_id: ?int}
     */
    public function resolve(int $installationId, array $client, string $policy): array
    {
        $row = isset($client['id']) && is_int($client['id'])
            ? WhmcsClient::query()->where('installation_id', $installationId)->where('whmcs_client_id', $client['id'])->first()
            : null;

        $country = $row?->country ?? (is_string($client['country'] ?? null) ? $client['country'] : null);

        $candidates = [
            'whatsapp' => function () use ($row, $client, $country): array {
                $raw = self::text($client['whatsapp_raw'] ?? null);
                $e164 = $row !== null ? $row->whatsapp_e164 : null;
                $e164 ??= $raw !== null ? $this->phones->toE164($raw, $country) : null;

                return [$e164, $raw !== null || ($row?->whatsapp_e164 !== null)];
            },
            'phone' => function () use ($row, $client, $country): array {
                if ($row !== null) {
                    return [$row->phone_e164, self::text($row->phone_raw) !== null];
                }
                $raw = self::text($client['phone_raw'] ?? null);

                return [$raw !== null ? $this->phones->toE164($raw, $country) : null, $raw !== null];
            },
        ];

        $order = match ($policy) {
            NotificationRule::POLICY_WHATSAPP_ONLY => ['whatsapp'],
            NotificationRule::POLICY_PHONE_ONLY => ['phone'],
            default => ['whatsapp', 'phone'],
        };

        $consent = $row !== null
            ? (string) $row->whatsapp_consent
            : DirectoryUpserter::mapConsent($client['whatsapp_consent'] ?? null);

        $result = ['e164' => null, 'wa_id' => null, 'source' => null, 'reason' => self::REASON_NO_RECIPIENT,
            'consent' => $consent, 'client_ref_id' => $row?->id !== null ? (int) $row->id : null];

        $hadValue = false;
        foreach ($order as $source) {
            [$e164, $present] = $candidates[$source]();
            $waId = is_string($e164) ? $this->phones->toWaId($e164) : null;
            if ($waId !== null) {
                return ['e164' => $e164, 'wa_id' => $waId, 'source' => $source, 'reason' => null] + $result;
            }
            $hadValue = $hadValue || $present;
        }

        $result['reason'] = $hadValue ? self::REASON_INVALID_NUMBER : self::REASON_NO_RECIPIENT;

        return $result;
    }

    /** True when consent allows sending: granted only (unknown and denied both block, ADR-012). */
    public static function consentAllows(string $consent): bool
    {
        return $consent === DirectoryUpserter::CONSENT_GRANTED;
    }

    /**
     * Opt-out is per WhatsApp number and contact (STOP on the shared number opts out of both
     * installations, ADR-007 rule 6).
     */
    public function isOptedOut(int $whatsappNumberId, string $waId): bool
    {
        $contactId = WaContact::query()->where('wa_id', $waId)->value('id');
        if ($contactId === null) {
            return false;
        }

        return Conversation::query()
            ->where('whatsapp_number_id', $whatsappNumberId)
            ->where('wa_contact_id', $contactId)
            ->whereNotNull('opted_out_at')
            ->exists();
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
