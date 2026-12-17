<?php

declare(strict_types=1);

namespace WHMCS\Module\Addon\Wagw\Capture;

use WHMCS\Database\Capsule;
use WHMCS\Module\Addon\Wagw\Config;

/**
 * The allowlisted client block of the wagw.event.v1 envelope (ARCHITECTURE.md §8.2, §3.4, ADR-008, ADR-012).
 *
 * Reads only identity and contact columns from tblclients plus the two configured custom fields
 * (WhatsApp number, WhatsApp consent) from tblcustomfieldsvalues. Never passwords, card data, notes,
 * addresses or anything else. Hook parameters are ignored on purpose: the database row is the single
 * source, so a hook passing extra keys (ClientAdd passes 'password') cannot leak them.
 */
final class ClientSnapshot
{
    /** Exactly the keys of the envelope's client object, in a fixed order (the hash depends on it). */
    public const FIELDS = [
        'id', 'first_name', 'last_name', 'company', 'email', 'country',
        'phone_raw', 'whatsapp_raw', 'whatsapp_consent', 'status',
    ];

    /**
     * Custom field values meaning "yes, I want WhatsApp messages" (tickbox stores 'on'; dropdowns vary).
     * Comparison is case-insensitive and trimmed.
     */
    public const CONSENT_GRANTED_VALUES = ['on', 'yes', 'y', '1', 'true', 'granted', 'opt-in', 'opted in', 'allow'];

    public const CONSENT_DENIED_VALUES = ['off', 'no', 'n', '0', 'false', 'denied', 'opt-out', 'opted out', 'deny'];

    public function __construct(private readonly Config $config)
    {
    }

    /**
     * The client block for a WHMCS client ID, or null when the client does not exist.
     *
     * @return array{id:int, first_name:string, last_name:string, company:?string, email:string, country:?string, phone_raw:?string, whatsapp_raw:?string, whatsapp_consent:string, status:string}|null
     */
    public function forClient(int $userId): ?array
    {
        if ($userId < 1) {
            return null;
        }

        $row = Capsule::table('tblclients')
            ->where('id', $userId)
            ->first(['id', 'firstname', 'lastname', 'companyname', 'email', 'country', 'phonenumber', 'status']);
        if ($row === null) {
            return null;
        }

        $country = strtoupper(trim((string) ($row->country ?? '')));

        return [
            'id' => (int) $row->id,
            'first_name' => trim((string) ($row->firstname ?? '')),
            'last_name' => trim((string) ($row->lastname ?? '')),
            'company' => self::nullIfEmpty($row->companyname ?? null),
            'email' => trim((string) ($row->email ?? '')),
            'country' => preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : null,
            'phone_raw' => self::nullIfEmpty($row->phonenumber ?? null),
            'whatsapp_raw' => self::nullIfEmpty($this->customFieldValue($this->config->whatsappNumberFieldId(), $userId)),
            'whatsapp_consent' => self::consent($this->config->whatsappConsentFieldId() === null
                ? null
                : $this->customFieldValue($this->config->whatsappConsentFieldId(), $userId)),
            'status' => trim((string) ($row->status ?? '')),
        ];
    }

    /**
     * sha1 of the canonical JSON of a client block (event_key of client.upserted, §8.2).
     *
     * @param array<string, mixed> $client
     */
    public static function hash(array $client): string
    {
        $canonical = [];
        foreach (self::FIELDS as $field) {
            $canonical[$field] = $client[$field] ?? null;
        }

        return sha1((string) json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Map a consent custom field value to granted | denied | unknown.
     * No field configured, an empty value or an unrecognised value is 'unknown' (which central treats as no consent).
     */
    public static function consent(?string $value): string
    {
        if ($value === null) {
            return 'unknown';
        }
        $v = strtolower(trim($value));
        if ($v === '') {
            return 'unknown';
        }
        if (in_array($v, self::CONSENT_GRANTED_VALUES, true)) {
            return 'granted';
        }
        if (in_array($v, self::CONSENT_DENIED_VALUES, true)) {
            return 'denied';
        }

        return 'unknown';
    }

    private function customFieldValue(?int $fieldId, int $userId): ?string
    {
        if ($fieldId === null) {
            return null;
        }
        $value = Capsule::table('tblcustomfieldsvalues')
            ->where('fieldid', $fieldId)
            ->where('relid', $userId)
            ->value('value');

        return $value === null ? null : (string) $value;
    }

    private static function nullIfEmpty(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $s = trim((string) $value);

        return $s === '' ? null : $s;
    }
}
