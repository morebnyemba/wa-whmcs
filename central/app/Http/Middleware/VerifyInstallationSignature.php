<?php

namespace App\Http\Middleware;

use App\Domain\Integrations\HmacSigner;
use App\Domain\Integrations\Installation;
use App\Domain\Integrations\InstallationRegistry;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates every /api/v1 request from a WHMCS addon (§8.1 wagwHmac, §9.1, ADR-005, T-05).
 *
 * Order: body size -> headers present -> installation known (unknown_installation) -> timestamp within
 * ±300 s (stale_timestamp) -> signature against the current or, for 24 h after a rotation, the previous
 * secret (invalid_signature) -> installation active (installation_disabled, 403; only revealed to a signed
 * request) -> nonce unused (nonce_reused) ->
 * 600/min per installation (throttled). The nonce is consumed only after the signature passed, so forged
 * requests cannot burn nonces. Nothing reads the JSON body before this middleware passes.
 *
 * Errors use the §8.3 shape {"error":{"code","message","request_id"}}; stale_timestamp also carries
 * server_time so the addon can show the clock skew. Controllers get the installation via ::installation().
 */
class VerifyInstallationSignature
{
    public const ATTRIBUTE = 'wagw.installation';

    public const MAX_BYTES = 1048576;

    /** POST /api/v1/documents carries a base64 PDF (ADR-015): up to 3 MB of PDF, about 4.2 MB of body. */
    public const MAX_DOCUMENT_BYTES = 4456448;

    public const PER_MINUTE = 600;

    /** One request in this many prunes expired nonces. */
    public const PRUNE_LOTTERY = 100;

    public function __construct(private readonly InstallationRegistry $registry) {}

    public function handle(Request $request, Closure $next): Response
    {
        $max = $request->is('api/v1/documents') ? self::MAX_DOCUMENT_BYTES : self::MAX_BYTES;
        $tooLarge = 'The request body is larger than '.round($max / 1048576, 1).' MB.';
        $declared = $request->headers->get('Content-Length');
        if ($declared !== null && ctype_digit($declared) && (int) $declared > $max) {
            return self::error(413, 'payload_too_large', $tooLarge);
        }
        $body = $request->getContent();
        if (strlen($body) > $max) {
            return self::error(413, 'payload_too_large', $tooLarge);
        }

        $publicId = (string) $request->headers->get(HmacSigner::HEADER_INSTALLATION, '');
        $timestamp = (string) $request->headers->get(HmacSigner::HEADER_TIMESTAMP, '');
        $nonce = (string) $request->headers->get(HmacSigner::HEADER_NONCE, '');
        $signature = (string) $request->headers->get(HmacSigner::HEADER_SIGNATURE, '');

        if ($publicId === '' || $timestamp === '' || $nonce === '' || $signature === '') {
            return self::error(401, 'invalid_signature', 'Missing X-WAGW-* authentication headers.');
        }

        $installation = $this->registry->findByPublicId($publicId);
        if ($installation === null) {
            Log::warning('API request rejected: unknown installation.', ['ip' => $request->ip()]);

            return self::error(401, 'unknown_installation', 'Unknown installation.');
        }

        $now = Carbon::now()->getTimestamp();
        if (! preg_match('/^\d{1,12}$/', $timestamp) || abs($now - (int) $timestamp) > HmacSigner::MAX_SKEW_SECONDS) {
            return self::error(401, 'stale_timestamp', 'X-WAGW-Timestamp is more than 300 s away from server time.', [
                'server_time' => $now,
            ]);
        }

        if (! preg_match(HmacSigner::NONCE_PATTERN, $nonce) || ! $this->signatureMatches($installation, $request, $signature, $timestamp, $nonce, $body)) {
            Log::warning('API request rejected: bad signature.', ['installation_id' => $installation->id, 'ip' => $request->ip()]);

            return self::error(401, 'invalid_signature', 'The request signature is not valid.');
        }

        if (! $installation->isActive()) {
            return self::error(403, 'installation_disabled', 'This installation is disabled.');
        }

        if (! $this->registry->consumeNonce($installation, $nonce)) {
            Log::warning('API request rejected: nonce reused.', ['installation_id' => $installation->id, 'ip' => $request->ip()]);

            return self::error(401, 'nonce_reused', 'This nonce was already used.');
        }
        if (random_int(1, self::PRUNE_LOTTERY) === 1) {
            $this->registry->pruneExpiredNonces();
        }

        $limiterKey = 'wagw-api:'.$installation->id;
        if (RateLimiter::tooManyAttempts($limiterKey, self::PER_MINUTE)) {
            $retry = RateLimiter::availableIn($limiterKey);

            return self::error(429, 'throttled', 'Too many requests for this installation.')
                ->header('Retry-After', (string) max(1, $retry));
        }
        RateLimiter::hit($limiterKey, 60);

        $request->attributes->set(self::ATTRIBUTE, $installation);

        return $next($request);
    }

    /** The authenticated installation of the current API request. */
    public static function installation(Request $request): Installation
    {
        $installation = $request->attributes->get(self::ATTRIBUTE);
        if (! $installation instanceof Installation) {
            throw new \LogicException('VerifyInstallationSignature did not run for this route.');
        }

        return $installation;
    }

    /**
     * @param  array<string, mixed>  $extra  extra fields inside the error object
     */
    public static function error(int $status, string $code, string $message, array $extra = []): JsonResponse
    {
        return response()->json(['error' => [
            'code' => $code,
            'message' => $message,
            'request_id' => (string) Str::ulid(),
        ] + $extra], $status);
    }

    private function signatureMatches(Installation $installation, Request $request, string $signature, string $timestamp, string $nonce, string $body): bool
    {
        $matched = false;
        foreach ($this->registry->validSecrets($installation) as $secret) {
            // Check every secret so timing does not reveal which one matched.
            $matched = HmacSigner::verify($secret, $signature, $timestamp, $nonce, $request->getMethod(), $request->getPathInfo(), $body) || $matched;
        }

        return $matched;
    }
}
