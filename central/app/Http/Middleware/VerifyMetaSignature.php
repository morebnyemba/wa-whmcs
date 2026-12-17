<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates Meta webhook POSTs (ARCHITECTURE.md §8.3, §9.1 threat model, T-14).
 *
 * The X-Hub-Signature-256 header ("sha256=" + hex HMAC-SHA256 of the raw body, keyed with the App Secret)
 * is checked on the raw request bytes BEFORE anything parses the JSON. Bodies over 1 MB are refused with 413
 * without hashing them. A missing App Secret fails closed (401), so nothing is ever stored unauthenticated.
 */
class VerifyMetaSignature
{
    public const MAX_BYTES = 1048576;

    public const HEADER = 'X-Hub-Signature-256';

    public function handle(Request $request, Closure $next): Response
    {
        $declared = $request->headers->get('Content-Length');
        if ($declared !== null && ctype_digit($declared) && (int) $declared > self::MAX_BYTES) {
            return $this->reject(413, 'payload_too_large');
        }

        $raw = $request->getContent();
        if (strlen($raw) > self::MAX_BYTES) {
            return $this->reject(413, 'payload_too_large');
        }

        $secret = (string) config('wagw.meta.app_secret');
        if ($secret === '') {
            Log::error('Meta webhook rejected: WAGW_META_APP_SECRET is not configured.');

            return $this->reject(401, 'invalid_signature');
        }

        $header = (string) $request->headers->get(self::HEADER, '');
        if (! str_starts_with($header, 'sha256=')) {
            return $this->reject(401, 'invalid_signature');
        }

        $expected = hash_hmac('sha256', $raw, $secret);
        if (! hash_equals($expected, strtolower(substr($header, 7)))) {
            Log::warning('Meta webhook rejected: signature mismatch.', ['ip' => $request->ip()]);

            return $this->reject(401, 'invalid_signature');
        }

        return $next($request);
    }

    private function reject(int $status, string $error): Response
    {
        return response()->json(['error' => $error], $status);
    }
}
