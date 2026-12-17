<?php

namespace App\Domain\Admin;

use App\Domain\Audit\Audit;
use App\Domain\Integrations\Installation;
use App\Domain\Integrations\InstallationRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Verifies the single-use SSO token minted by the WHMCS addon (§6.5, ADR-009) and maps it to a dashboard admin.
 *
 * Token format (the addon's lib/Sso/SsoToken.php builds the same bytes):
 *
 *   token     = "v1." . payload . "." . signature
 *   payload   = base64url(JSON {"iss": installation public_id, "adm": whmcs_admin_id (int), "iat": int,
 *               "exp": int (iat + 60), "jti": 32 lowercase hex})          (no padding)
 *   signature = hex(HMAC-SHA256(installation SSO secret, "v1." . payload))
 *
 * Checks, in order: shape, installation (known, active, SSO secret set), signature (constant time),
 * lifetime (exp - iat between 1 and 60 s; iat not in the future and exp not past, each with
 * CLOCK_LEEWAY_SECONDS), then the jti is consumed in `used_nonces` (scope "sso"), and only then the
 * explicit `admin_whmcs_identities` mapping and the admin's status are checked. A token is spent even
 * when its admin turns out to be unmapped. There is no auto-provisioning.
 *
 * Every outcome is audited: `sso_login` on success, `sso_failed` with a reason code otherwise.
 * The token itself is never logged or audited.
 */
class SsoVerifier
{
    public const VERSION = 'v1';

    public const TTL_SECONDS = 60;

    /**
     * Tolerated clock difference between the WHMCS server and central for iat/exp. 10 s (Q-12, decided
     * 2026-12-17): a token is accepted at most 70 s after issue. Both hosts should run NTP.
     */
    public const CLOCK_LEEWAY_SECONDS = 10;

    /** Longest accepted token; real tokens are about 200 bytes. */
    public const MAX_TOKEN_LENGTH = 1024;

    /** How long a consumed jti stays blocked: past exp + leeway on either clock. */
    public const NONCE_TTL_SECONDS = 300;

    public const NONCE_SCOPE = 'sso';

    public const JTI_PATTERN = '/^[0-9a-f]{32}$/';

    public function __construct(private readonly InstallationRegistry $registry) {}

    /**
     * @return array{admin: Admin, installation: Installation, whmcs_admin_id: int}
     *
     * @throws SsoRejected
     */
    public function verify(string $token): array
    {
        try {
            $result = $this->check($token);
        } catch (SsoRejected $e) {
            Audit::record('sso_failed', $e->admin, array_filter([
                'reason' => $e->reason,
                'whmcs_admin_id' => $e->whmcsAdminId,
            ], fn ($v) => $v !== null), $e->installation?->id, $e->admin);

            throw $e;
        }

        Audit::record('sso_login', $result['admin'], [
            'whmcs_admin_id' => $result['whmcs_admin_id'],
        ], $result['installation']->id, $result['admin']);

        return $result;
    }

    /** The signature the addon must send for a given encoded payload (reference for tests and the addon). */
    public static function sign(string $secret, string $payloadB64): string
    {
        return hash_hmac('sha256', self::VERSION.'.'.$payloadB64, $secret);
    }

    /**
     * Builds a token exactly as the addon does (tests and smoke checks only; the addon mints real tokens).
     *
     * @param  array{iss: string, adm: int, iat: int, exp: int, jti: string}  $claims
     */
    public static function encode(array $claims, string $secret): string
    {
        $payload = rtrim(strtr(base64_encode((string) json_encode($claims, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');

        return self::VERSION.'.'.$payload.'.'.self::sign($secret, $payload);
    }

    /**
     * @return array{admin: Admin, installation: Installation, whmcs_admin_id: int}
     */
    private function check(string $token): array
    {
        if ($token === '' || strlen($token) > self::MAX_TOKEN_LENGTH) {
            throw new SsoRejected('malformed');
        }
        $parts = explode('.', $token);
        if (count($parts) !== 3 || $parts[0] !== self::VERSION || ! preg_match('/^[A-Za-z0-9_-]+$/', $parts[1])
            || ! preg_match('/^[0-9a-f]{64}$/', $parts[2])) {
            throw new SsoRejected('malformed');
        }
        [, $payloadB64, $signature] = $parts;

        $json = base64_decode(strtr($payloadB64, '-_', '+/'), true);
        $claims = is_string($json) ? json_decode($json, true) : null;
        if (! is_array($claims)
            || ! is_string($claims['iss'] ?? null) || ! is_int($claims['adm'] ?? null) || $claims['adm'] < 1
            || ! is_int($claims['iat'] ?? null) || ! is_int($claims['exp'] ?? null)
            || ! is_string($claims['jti'] ?? null) || ! preg_match(self::JTI_PATTERN, $claims['jti'])) {
            throw new SsoRejected('malformed');
        }

        /** @var Installation|null $installation */
        $installation = Installation::query()->where('public_id', $claims['iss'])->first();
        if ($installation === null) {
            throw new SsoRejected('unknown_installation');
        }
        if (! $installation->isActive()) {
            throw new SsoRejected('installation_disabled', $installation);
        }
        $secret = (string) $installation->sso_secret_enc;
        if ($secret === '') {
            throw new SsoRejected('sso_not_configured', $installation);
        }
        if (! hash_equals(self::sign($secret, $payloadB64), $signature)) {
            // Claims are unauthenticated here: do not record the claimed WHMCS admin id.
            throw new SsoRejected('bad_signature', $installation);
        }

        $adm = $claims['adm'];
        $now = Carbon::now()->getTimestamp();
        $lifetime = $claims['exp'] - $claims['iat'];
        if ($lifetime < 1 || $lifetime > self::TTL_SECONDS) {
            throw new SsoRejected('bad_lifetime', $installation, $adm);
        }
        if ($claims['iat'] > $now + self::CLOCK_LEEWAY_SECONDS) {
            throw new SsoRejected('not_yet_valid', $installation, $adm);
        }
        if ($now > $claims['exp'] + self::CLOCK_LEEWAY_SECONDS) {
            throw new SsoRejected('expired', $installation, $adm);
        }

        if (! $this->registry->consumeNonce($installation, $claims['jti'], self::NONCE_SCOPE, self::NONCE_TTL_SECONDS)) {
            throw new SsoRejected('replayed', $installation, $adm);
        }

        $adminId = DB::table('admin_whmcs_identities')
            ->where('installation_id', $installation->id)
            ->where('whmcs_admin_id', $adm)
            ->value('admin_id');
        /** @var Admin|null $admin */
        $admin = $adminId === null ? null : Admin::query()->find($adminId);
        if ($admin === null) {
            throw new SsoRejected('unmapped', $installation, $adm);
        }
        if (! $admin->isActive()) {
            throw new SsoRejected('admin_disabled', $installation, $adm, $admin);
        }

        return ['admin' => $admin, 'installation' => $installation, 'whmcs_admin_id' => $adm];
    }
}
