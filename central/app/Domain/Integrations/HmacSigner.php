<?php

namespace App\Domain\Integrations;

use Illuminate\Support\Carbon;

/**
 * Addon-to-central request signing (ARCHITECTURE.md §8.1 wagwHmac, §9.1, ADR-005).
 *
 * signature = hex(HMAC-SHA256(secret, timestamp . "\n" . nonce . "\n" . METHOD . "\n" . path . "\n" . hex(SHA256(raw_body))))
 *
 * - timestamp: unix seconds as sent in X-WAGW-Timestamp (the exact header string is signed).
 * - nonce: 32 lowercase hex characters (X-WAGW-Nonce), single use for NONCE_TTL_SECONDS.
 * - METHOD: upper case HTTP method.
 * - path: the request path from the application root with a leading slash and no query string,
 *   e.g. "/api/v1/events". The addon signs the path it calls, so a central URL with a sub-path is not supported.
 * - raw_body: the exact request bytes ("" for GET).
 *
 * The addon (whmcs-addon/.../Dispatch/Client.php, PHP 8.2) must build the same string.
 */
class HmacSigner
{
    public const HEADER_INSTALLATION = 'X-WAGW-Installation';

    public const HEADER_TIMESTAMP = 'X-WAGW-Timestamp';

    public const HEADER_NONCE = 'X-WAGW-Nonce';

    public const HEADER_SIGNATURE = 'X-WAGW-Signature';

    /** Allowed clock difference between addon and central, either direction. */
    public const MAX_SKEW_SECONDS = 300;

    /** How long a nonce stays used; longer than the full ±300 s window. */
    public const NONCE_TTL_SECONDS = 600;

    public const NONCE_PATTERN = '/^[0-9a-f]{32}$/';

    public static function canonical(string $timestamp, string $nonce, string $method, string $path, string $body): string
    {
        return implode("\n", [
            $timestamp,
            $nonce,
            strtoupper($method),
            self::normalisePath($path),
            hash('sha256', $body),
        ]);
    }

    public static function sign(string $secret, string $timestamp, string $nonce, string $method, string $path, string $body): string
    {
        return hash_hmac('sha256', self::canonical($timestamp, $nonce, $method, $path, $body), $secret);
    }

    /** Constant-time check of $signature against $secret. */
    public static function verify(string $secret, string $signature, string $timestamp, string $nonce, string $method, string $path, string $body): bool
    {
        if ($secret === '' || $signature === '') {
            return false;
        }

        return hash_equals(self::sign($secret, $timestamp, $nonce, $method, $path, $body), strtolower($signature));
    }

    /**
     * Headers for a signed request (used by tests, deploy smoke checks and as the reference for the addon).
     *
     * @return array<string, string>
     */
    public static function headers(string $publicId, string $secret, string $method, string $path, string $body = '', ?int $timestamp = null, ?string $nonce = null): array
    {
        $ts = (string) ($timestamp ?? Carbon::now()->getTimestamp());
        $nonce ??= bin2hex(random_bytes(16));

        return [
            self::HEADER_INSTALLATION => $publicId,
            self::HEADER_TIMESTAMP => $ts,
            self::HEADER_NONCE => $nonce,
            self::HEADER_SIGNATURE => self::sign($secret, $ts, $nonce, $method, $path, $body),
        ];
    }

    public static function normalisePath(string $path): string
    {
        $path = (string) parse_url($path, PHP_URL_PATH);

        return '/'.ltrim($path, '/');
    }
}
