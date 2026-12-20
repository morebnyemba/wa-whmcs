<?php

namespace App\Domain\Documents;

use App\Domain\Integrations\Installation;

/**
 * "View invoice" links (ADR-015). One WhatsApp template serves every installation, so the button's fixed
 * URL points at this dashboard: {APP_URL}/i/{token}. The token carries the installation id and the WHMCS
 * invoice id, signed with an HMAC derived from APP_KEY, so it cannot be forged or edited into a redirect
 * anywhere else. /i/{token} redirects only to that installation's own WHMCS viewinvoice.php, where WHMCS
 * asks the customer to sign in. The token holds no personal data.
 *
 * Format: base64url(pack('nN', installation_id, invoice_id)) . base64url(first 12 bytes of HMAC-SHA256),
 * 8 + 16 = 24 URL-safe characters.
 */
class InvoiceLink
{
    public const PATH = '/i/';

    public static function token(int $installationId, int $invoiceId): string
    {
        $payload = pack('nN', $installationId, $invoiceId);

        return self::b64($payload).self::b64(substr(hash_hmac('sha256', $payload, self::key(), true), 0, 12));
    }

    /** @return array{installation_id: int, invoice_id: int}|null */
    public static function parse(string $token): ?array
    {
        if (! preg_match('/^[A-Za-z0-9_-]{24}$/', $token)) {
            return null;
        }
        $payload = self::unb64(substr($token, 0, 8));
        $mac = self::unb64(substr($token, 8));
        if ($payload === null || $mac === null || strlen($payload) !== 6) {
            return null;
        }
        if (! hash_equals(substr(hash_hmac('sha256', $payload, self::key(), true), 0, 12), $mac)) {
            return null;
        }
        $parts = unpack('ninst/Ninv', $payload);

        return $parts['inv'] < 1 ? null : ['installation_id' => (int) $parts['inst'], 'invoice_id' => (int) $parts['inv']];
    }

    public static function url(string $token): string
    {
        return rtrim((string) config('app.url'), '/').self::PATH.$token;
    }

    /** WHMCS client-area invoice page, or null when the installation has no usable https URL. */
    public static function whmcsInvoiceUrl(Installation $installation, int $invoiceId): ?string
    {
        $base = rtrim((string) $installation->whmcs_base_url, '/');
        if (! preg_match('#^https://[^/\s?\#]+(/[^\s?\#]*)?$#i', $base)) {
            return null;
        }

        return $base.'/viewinvoice.php?id='.$invoiceId;
    }

    private static function key(): string
    {
        return hash_hmac('sha256', 'wagw-invoice-link-v1', (string) config('app.key'), true);
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function unb64(string $text): ?string
    {
        $raw = base64_decode(strtr($text, '-_', '+/'), true);

        return $raw === false ? null : $raw;
    }
}
