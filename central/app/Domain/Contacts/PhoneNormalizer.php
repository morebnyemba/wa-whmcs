<?php

namespace App\Domain\Contacts;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * Phone numbers to E.164 and back to the WhatsApp wa_id form (§5.7, ADR-012, FR-6, T-10).
 *
 * - Parsing uses libphonenumber with the client's ISO 3166-1 alpha-2 country as the default region, so a
 *   national number ("077 123 4123" for ZW) and an international one ("+263 77 123 4123", WHMCS's
 *   "+263.771234123", "00263...") all give the same E.164.
 * - Only numbers libphonenumber considers VALID are returned; anything else gives null (the caller keeps
 *   the raw value and stores a NULL e164).
 * - Stateless; container-resolved or `new PhoneNormalizer`.
 */
class PhoneNormalizer
{
    /** Longest raw input we try to parse (libphonenumber caps at 250; WHMCS phones are far shorter). */
    public const MAX_RAW_LENGTH = 64;

    private PhoneNumberUtil $util;

    public function __construct()
    {
        $this->util = PhoneNumberUtil::getInstance();
    }

    /**
     * @param  string|null  $raw  the phone as typed in WHMCS
     * @param  string|null  $country  ISO alpha-2 country of the client (any case); null/invalid = international form only
     * @return string|null E.164 ("+263771234123") or null when empty, unparsable or not a valid number
     */
    public function toE164(?string $raw, ?string $country = null): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '' || mb_strlen($raw) > self::MAX_RAW_LENGTH) {
            return null;
        }

        try {
            $number = $this->util->parse($raw, $this->region($country));
        } catch (NumberParseException) {
            return null;
        }

        if (! $this->util->isValidNumber($number)) {
            return null;
        }

        return $this->util->format($number, PhoneNumberFormat::E164);
    }

    /** E.164 to the digits-only wa_id form Meta uses ("+263771234123" -> "263771234123"); null when not E.164. */
    public function toWaId(?string $e164): ?string
    {
        if ($e164 === null || ! self::isE164($e164)) {
            return null;
        }

        return substr($e164, 1);
    }

    /** A webhook wa_id (digits) to E.164 when it is a valid number; null otherwise. */
    public function fromWaId(?string $waId): ?string
    {
        $waId = trim((string) $waId);
        if (! preg_match('/^[1-9]\d{6,14}$/', $waId)) {
            return null;
        }

        return $this->toE164('+'.$waId);
    }

    /** Shape check only: "+" then 7..15 digits, no leading zero. */
    public static function isE164(string $value): bool
    {
        return (bool) preg_match('/^\+[1-9]\d{6,14}$/', $value);
    }

    private function region(?string $country): string
    {
        $country = strtoupper(trim((string) $country));
        if (preg_match('/^[A-Z]{2}$/', $country) && in_array($country, $this->util->getSupportedRegions(), true)) {
            return $country;
        }

        // Unknown region: only numbers written in international form with a leading "+" parse.
        return 'ZZ';
    }
}
