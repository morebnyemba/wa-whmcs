<?php

namespace App\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Monolog processor enforcing the logging rules of ARCHITECTURE.md §3.4 / §9.3 / §14:
 * message bodies, tokens and secrets are dropped; phone numbers and emails are masked.
 */
class RedactSensitiveData implements ProcessorInterface
{
    /** Context/extra keys whose values are removed entirely (case-insensitive, any depth). */
    public const DROP_KEYS = [
        'body', 'text', 'caption', 'message_body', 'template_params',
        'token', 'access_token', 'verify_token', 'secret', 'app_secret', 'signing_secret', 'sso_secret',
        'password', 'passphrase', 'authorization', 'signature', 'x-hub-signature-256', 'x-wagw-signature',
        'api_secret', 'api_key', 'cookie', 'set-cookie', 'pin',
    ];

    public const REDACTED = '[redacted]';

    private const EMAIL = '/\b([A-Za-z0-9._%+\-])[A-Za-z0-9._%+\-]*@([A-Za-z0-9.\-]+\.[A-Za-z]{2,})\b/';

    /** International (+...) or bare 9–15 digit runs, allowing spaces/dashes/dots between digit groups. */
    private const PHONE = '/(?<![\w])(\+?\d(?:[\s.\-]?\d){8,14})(?![\w])/';

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: self::maskString($record->message),
            context: self::scrub($record->context),
            extra: self::scrub($record->extra),
        );
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public static function scrub(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::DROP_KEYS, true)) {
                $data[$key] = self::REDACTED;
            } elseif (is_array($value)) {
                $data[$key] = self::scrub($value);
            } elseif (is_string($value)) {
                $data[$key] = self::maskString($value);
            }
        }

        return $data;
    }

    public static function maskString(string $value): string
    {
        $value = preg_replace_callback(self::EMAIL, fn (array $m) => $m[1].'***@'.$m[2], $value) ?? $value;

        return preg_replace_callback(self::PHONE, function (array $m) {
            $digits = preg_replace('/\D/', '', $m[1]) ?? '';
            $plus = str_starts_with($m[1], '+') ? '+' : '';
            $keepHead = min(4, strlen($digits) - 3); // e.g. +2637****123 (country code + 1 digit)

            return $plus.substr($digits, 0, max(0, $keepHead)).'****'.substr($digits, -3);
        }, $value) ?? $value;
    }
}
