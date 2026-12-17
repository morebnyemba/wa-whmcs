<?php

namespace App\Domain\Events;

use DateTimeImmutable;
use DateTimeZone;
use UnexpectedValueException;

/**
 * The wagw.event.v1 envelope (ARCHITECTURE.md §8.2) with one schema per event_type (T-09).
 *
 * Hand-written validator: no JSON Schema library is installed and the schema is small. validate() returns
 * either a rejection reason (permanent; the addon marks the event rejected and never retries it) or the
 * normalised envelope that is stored as whmcs_events.payload.
 *
 * Rules, all from §8.2:
 *  - envelope and client reject unknown keys (additionalProperties: false);
 *  - subject only allows the sections its event_type uses, and each section must be present when the
 *    type needs it (the "one JSON Schema per event_type" part);
 *  - fields inside a subject section that are not in the allowlist are dropped, not rejected, so a newer
 *    addon adding a harmless field does not lose a notification, while nothing outside the allowlist is
 *    ever stored (defence in depth for "never passwords, card data, API keys or ticket bodies");
 *  - money is {minor:int, currency:^[A-Z]{3}$, formatted:string};
 *  - schema_version: the central app accepts N and N-1 (SUPPORTED_SCHEMA_VERSIONS; today only 1 exists);
 *  - event_key must start with "{event_type}:" as every key in the §8.2 catalogue does.
 */
final class EventSchema
{
    public const CURRENT_SCHEMA_VERSION = 1;

    /** N and N-1 (§8.2 versioning). Version 0 never existed, so only 1 is accepted today. */
    public const SUPPORTED_SCHEMA_VERSIONS = [1];

    public const EVENT_KEY_MAX = 191;

    /** Longest accepted rejection reason (it is also logged). */
    public const REASON_MAX = 255;

    /**
     * Per event_type: which subject sections are required and which are allowed.
     *
     * @var array<string, array{required: list<string>, allowed: list<string>}>
     */
    public const TYPES = [
        'client.created' => ['required' => [], 'allowed' => []],
        'client.upserted' => ['required' => [], 'allowed' => []],
        'invoice.created' => ['required' => ['invoice'], 'allowed' => ['invoice']],
        'invoice.reminder' => ['required' => ['invoice'], 'allowed' => ['invoice']],
        'invoice.overdue' => ['required' => ['invoice'], 'allowed' => ['invoice']],
        'invoice.paid' => ['required' => ['invoice'], 'allowed' => ['invoice', 'payment']],
        'payment.failed' => ['required' => ['payment'], 'allowed' => ['payment', 'invoice']],
        'service.activated' => ['required' => ['service'], 'allowed' => ['service']],
        'service.suspended' => ['required' => ['service'], 'allowed' => ['service']],
        'service.unsuspended' => ['required' => ['service'], 'allowed' => ['service']],
        'service.terminated' => ['required' => ['service'], 'allowed' => ['service']],
        'domain.registered' => ['required' => ['domain'], 'allowed' => ['domain']],
        'domain.renewed' => ['required' => ['domain'], 'allowed' => ['domain']],
        'domain.expiry_reminder' => ['required' => ['domain'], 'allowed' => ['domain']],
        'ticket.replied' => ['required' => ['ticket'], 'allowed' => ['ticket']],
    ];

    private const ENVELOPE_KEYS = ['event_key', 'event_type', 'schema_version', 'occurred_at', 'client', 'subject'];

    /** field => type spec. "?" prefix = nullable. "!" suffix = required. */
    private const CLIENT_FIELDS = [
        'id' => 'id!',
        'first_name' => 'string!',
        'last_name' => 'string!',
        'company' => '?string',
        'email' => 'string!',
        'country' => '?country',
        'phone_raw' => '?string',
        'whatsapp_raw' => '?string',
        'whatsapp_consent' => 'consent',
        'status' => 'string!',
    ];

    /** Subject sections; the identifying field of each section is required. */
    private const SECTION_FIELDS = [
        'invoice' => [
            'id' => 'id!', 'number' => 'string', 'total' => 'money', 'balance' => 'money',
            'due_date' => 'date', 'reminder_type' => 'string',
        ],
        'service' => [
            'id' => 'id!', 'product_name' => 'string', 'domain' => '?string', 'next_due_date' => '?string',
        ],
        'domain' => [
            'id' => 'id!', 'name' => 'string', 'expiry_date' => '?string',
        ],
        'ticket' => [
            'id' => 'id!', 'tid' => 'string', 'subject' => 'string', 'department' => 'string',
        ],
        'payment' => [
            'invoice_id' => 'id!', 'reference' => '?string', 'amount' => 'money',
        ],
    ];

    private const CONSENT_VALUES = ['granted', 'denied', 'unknown'];

    /** @return list<string> */
    public static function eventTypes(): array
    {
        return array_keys(self::TYPES);
    }

    /**
     * The event_key of an envelope if it has a usable one, else '' (used in the per-event result).
     */
    public static function eventKeyOf(mixed $envelope): string
    {
        if (is_array($envelope) && isset($envelope['event_key']) && is_string($envelope['event_key'])) {
            return mb_substr($envelope['event_key'], 0, self::EVENT_KEY_MAX);
        }

        return '';
    }

    /**
     * @return array{ok: true, envelope: array<string, mixed>, occurred_at: DateTimeImmutable}|array{ok: false, reason: string}
     */
    public static function validate(mixed $envelope): array
    {
        $reason = null;
        $normalised = null;
        $occurredAt = null;

        try {
            [$normalised, $occurredAt] = self::check($envelope);
        } catch (UnexpectedValueException $e) {
            $reason = $e->getMessage();
        }

        if ($reason !== null) {
            return ['ok' => false, 'reason' => mb_substr($reason, 0, self::REASON_MAX)];
        }

        return ['ok' => true, 'envelope' => $normalised, 'occurred_at' => $occurredAt];
    }

    /** @return array{0: array<string, mixed>, 1: DateTimeImmutable} */
    private static function check(mixed $envelope): array
    {
        if ($envelope instanceof \stdClass) {
            $envelope = (array) $envelope;
        }
        if (! is_array($envelope) || ($envelope !== [] && array_is_list($envelope))) {
            throw new UnexpectedValueException('envelope: must be an object');
        }
        foreach (array_keys($envelope) as $key) {
            if (! in_array($key, self::ENVELOPE_KEYS, true)) {
                throw new UnexpectedValueException("envelope: unknown property '".self::clip((string) $key)."'");
            }
        }
        foreach (self::ENVELOPE_KEYS as $key) {
            if (! array_key_exists($key, $envelope)) {
                throw new UnexpectedValueException("{$key}: required");
            }
        }

        $key = $envelope['event_key'];
        if (! is_string($key) || trim($key) === '') {
            throw new UnexpectedValueException('event_key: must be a non-empty string');
        }
        if (mb_strlen($key) > self::EVENT_KEY_MAX) {
            throw new UnexpectedValueException('event_key: longer than '.self::EVENT_KEY_MAX.' characters');
        }

        $type = $envelope['event_type'];
        if (! is_string($type) || ! isset(self::TYPES[$type])) {
            throw new UnexpectedValueException('event_type: unknown event type');
        }
        if (! str_starts_with($key, $type.':')) {
            throw new UnexpectedValueException("event_key: must start with '{$type}:'");
        }

        $version = $envelope['schema_version'];
        if (! is_int($version) || ! in_array($version, self::SUPPORTED_SCHEMA_VERSIONS, true)) {
            throw new UnexpectedValueException('schema_version: unsupported (accepted: '.implode(', ', self::SUPPORTED_SCHEMA_VERSIONS).')');
        }

        $occurredAt = self::dateTime($envelope['occurred_at'], 'occurred_at');

        $client = self::object($envelope['client'], 'client');
        foreach (array_keys($client) as $field) {
            if (! array_key_exists($field, self::CLIENT_FIELDS)) {
                throw new UnexpectedValueException("client: unknown property '".self::clip((string) $field)."'");
            }
        }
        $client = self::fields($client, self::CLIENT_FIELDS, 'client');

        $subject = self::object($envelope['subject'], 'subject');
        $spec = self::TYPES[$type];
        foreach (array_keys($subject) as $section) {
            if (! in_array($section, $spec['allowed'], true)) {
                throw new UnexpectedValueException("subject: property '".self::clip((string) $section)."' is not allowed for {$type}");
            }
        }
        foreach ($spec['required'] as $section) {
            if (! array_key_exists($section, $subject)) {
                throw new UnexpectedValueException("subject.{$section}: required for {$type}");
            }
        }
        $normalisedSubject = [];
        foreach ($subject as $section => $value) {
            $object = self::object($value, "subject.{$section}");
            // Allowlist: unknown fields inside a section are dropped, never stored.
            $object = array_intersect_key($object, self::SECTION_FIELDS[$section]);
            $normalisedSubject[$section] = self::fields($object, self::SECTION_FIELDS[$section], "subject.{$section}");
        }

        return [[
            'event_key' => $key,
            'event_type' => $type,
            'schema_version' => $version,
            'occurred_at' => $envelope['occurred_at'],
            'client' => $client,
            'subject' => (object) $normalisedSubject,
        ], $occurredAt];
    }

    /**
     * @param  array<string, mixed>  $object
     * @param  array<string, string>  $spec
     * @return array<string, mixed>
     */
    private static function fields(array $object, array $spec, string $path): array
    {
        foreach ($spec as $field => $rule) {
            $nullable = str_starts_with($rule, '?');
            $required = str_ends_with($rule, '!');
            $kind = trim($rule, '?!');

            if (! array_key_exists($field, $object)) {
                if ($required) {
                    throw new UnexpectedValueException("{$path}.{$field}: required");
                }

                continue;
            }
            $value = $object[$field];
            if ($value === null) {
                if (! $nullable) {
                    throw new UnexpectedValueException("{$path}.{$field}: must not be null");
                }

                continue;
            }
            $object[$field] = self::typed($value, $kind, "{$path}.{$field}");
        }

        return $object;
    }

    private static function typed(mixed $value, string $kind, string $path): mixed
    {
        switch ($kind) {
            case 'string':
                if (! is_string($value)) {
                    throw new UnexpectedValueException("{$path}: must be a string");
                }

                return $value;
            case 'id':
                if (! is_int($value) || $value < 1) {
                    throw new UnexpectedValueException("{$path}: must be a positive integer");
                }

                return $value;
            case 'country':
                if (! is_string($value) || mb_strlen($value) > 2) {
                    throw new UnexpectedValueException("{$path}: must be a string of at most 2 characters");
                }

                return $value;
            case 'consent':
                if (! is_string($value) || ! in_array($value, self::CONSENT_VALUES, true)) {
                    throw new UnexpectedValueException("{$path}: must be one of granted, denied, unknown");
                }

                return $value;
            case 'date':
                if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)
                    || ! checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
                    throw new UnexpectedValueException("{$path}: must be a date (YYYY-MM-DD)");
                }

                return $value;
            case 'money':
                $money = self::object($value, $path);
                foreach (['minor', 'currency', 'formatted'] as $part) {
                    if (! array_key_exists($part, $money)) {
                        throw new UnexpectedValueException("{$path}.{$part}: required");
                    }
                }
                if (! is_int($money['minor'])) {
                    throw new UnexpectedValueException("{$path}.minor: must be an integer");
                }
                if (! is_string($money['currency']) || ! preg_match('/^[A-Z]{3}$/', $money['currency'])) {
                    throw new UnexpectedValueException("{$path}.currency: must be an ISO 4217 code");
                }
                if (! is_string($money['formatted'])) {
                    throw new UnexpectedValueException("{$path}.formatted: must be a string");
                }

                return ['minor' => $money['minor'], 'currency' => $money['currency'], 'formatted' => $money['formatted']];
        }

        throw new UnexpectedValueException("{$path}: unknown type");
    }

    /** @return array<string, mixed> */
    private static function object(mixed $value, string $path): array
    {
        // json_decode(..., true) turns {} into [] and [] into []: both count as an empty object.
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new UnexpectedValueException("{$path}: must be an object");
        }

        return $value;
    }

    /** RFC 3339 date-time with an explicit offset (JSON Schema "date-time"). */
    private static function dateTime(mixed $value, string $path): DateTimeImmutable
    {
        if (! is_string($value)
            || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})[Tt](\d{2}):(\d{2}):(\d{2})(\.\d+)?([Zz]|[+-]\d{2}:\d{2})$/', $value, $m)
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 60) {
            throw new UnexpectedValueException("{$path}: must be an RFC 3339 date-time with an offset");
        }

        try {
            $parsed = new DateTimeImmutable(strtoupper($value));
        } catch (\Exception) {
            throw new UnexpectedValueException("{$path}: must be an RFC 3339 date-time with an offset");
        }

        $utc = $parsed->setTimezone(new DateTimeZone('UTC'));
        // Keep the UTC value inside what a MySQL DATETIME column stores faithfully: with INSERT IGNORE an
        // out-of-range value (e.g. year 10000 after converting 9999-12-31T23:00:00-05:00) would silently
        // become a zero date instead of failing.
        $year = (int) $utc->format('Y');
        if ($year < 1970 || $year > 9998) {
            throw new UnexpectedValueException("{$path}: out of range (1970-9998)");
        }

        return $utc;
    }

    private static function clip(string $value): string
    {
        return mb_substr($value, 0, 40);
    }
}
