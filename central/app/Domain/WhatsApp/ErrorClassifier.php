<?php

namespace App\Domain\WhatsApp;

use GuzzleHttp\Exception\ConnectException;
use Throwable;

/**
 * Maps Meta error payloads and transport failures to the five classes of ARCHITECTURE.md §8.4.
 *
 * Code lists come from the Meta error-code reference read 2026-12-16. Codes marked [VERIFY] are
 * not confirmed by the docs cited in §8.3; check them before relying on the exact class.
 *
 * Transport rule (ADR-006): a failure while connecting (DNS, TCP, TLS, connect timeout) means the
 * request was never written, so it is safe to retry. Any other transport failure on a send
 * (operation timeout, connection reset, empty reply) may have reached Meta: that is "unknown_outcome".
 */
class ErrorClassifier
{
    public const CLASS_RETRYABLE = 'retryable';

    public const CLASS_MESSAGING_LIMIT = 'messaging_limit';

    public const CLASS_UNKNOWN_OUTCOME = 'unknown_outcome';

    public const CLASS_AUTH = 'auth';

    public const CLASS_TERMINAL = 'terminal';

    public const TRANSPORT_BEFORE_WRITE = 'before_write';

    public const TRANSPORT_AFTER_WRITE = 'after_write';

    /** Transient on Meta's side or throughput: defer with backoff. */
    public const RETRYABLE_CODES = [
        1,       // API unknown [VERIFY]
        2,       // API service temporarily unavailable
        4,       // API too many calls (app-level rate limit)
        80007,   // rate limit issues (WABA) [VERIFY]
        130429,  // rate limit hit (throughput)
        131000,  // something went wrong (generic) [VERIFY]
        131016,  // service unavailable [VERIFY]
        131056,  // pair rate limit: too many messages to the same user [VERIFY]
        131057,  // account in maintenance mode / throughput upgrade in progress
        133004,  // server temporarily unavailable [VERIFY]
    ];

    /** Business-initiated messaging limit reached: defer until the rolling 24 h window frees, alert. */
    public const MESSAGING_LIMIT_CODES = [
        131048,  // spam rate limit hit / business-initiated limit [VERIFY code]
    ];

    /** Token, permission or account problems: stop the sender for 15 min, alert, keep queued. */
    public const AUTH_CODES = [
        0,       // AuthException [VERIFY]
        3,       // API method capability missing [VERIFY]
        10,      // permission denied [VERIFY]
        190,     // access token expired or invalid [VERIFY]
        368,     // temporarily blocked for policy violations [VERIFY]
        131031,  // business account locked [VERIFY]
        131042,  // business eligibility / payment issue [VERIFY]
    ];

    /** Permanent for this message: mark failed with code and title. */
    public const TERMINAL_CODES = [
        100,     // invalid parameter
        131008,  // required parameter missing
        131009,  // parameter value not valid
        131021,  // recipient cannot be sender
        131026,  // message undeliverable (invalid recipient, not on WhatsApp)
        131047,  // re-engagement message: more than 24 h since the customer last replied
        131049,  // not delivered to maintain healthy ecosystem engagement [VERIFY]
        131051,  // unsupported message type
        131053,  // media upload error
        132000,  // template parameter count mismatch
        132001,  // template does not exist (name/language)
        132005,  // translated text too long
        132007,  // template format character policy violated
        132012,  // template parameter format mismatch
        132015,  // template is paused
        132016,  // template is disabled
        133010,  // phone number not registered
    ];

    public function classifyCode(?int $code, ?int $httpStatus = null): string
    {
        if ($code !== null) {
            if ($code >= 200 && $code <= 299) {
                return self::CLASS_AUTH; // 200-299: permission errors
            }
            foreach ([
                self::CLASS_AUTH => self::AUTH_CODES,
                self::CLASS_MESSAGING_LIMIT => self::MESSAGING_LIMIT_CODES,
                self::CLASS_RETRYABLE => self::RETRYABLE_CODES,
                self::CLASS_TERMINAL => self::TERMINAL_CODES,
            ] as $class => $codes) {
                if (in_array($code, $codes, true)) {
                    return $class;
                }
            }
        }

        if ($httpStatus === 401 || $httpStatus === 403) {
            return self::CLASS_AUTH;
        }
        if ($httpStatus === 429 || ($httpStatus !== null && $httpStatus >= 500)) {
            return self::CLASS_RETRYABLE;
        }

        // An unlisted code on a 4xx (or a status webhook error with no HTTP status) is permanent:
        // retrying an unknown rejection only repeats it. It stays visible in /notifications.
        return self::CLASS_TERMINAL;
    }

    /**
     * Classify a non-2xx Graph response.
     *
     * @param  array<string, mixed>|null  $body  decoded JSON body, if any
     */
    public function classifyResponse(int $httpStatus, ?array $body, ?string $retryAfterHeader = null): MetaError
    {
        $error = is_array($body['error'] ?? null) ? $body['error'] : [];
        $code = isset($error['code']) && is_numeric($error['code']) ? (int) $error['code'] : null;
        $subcode = isset($error['error_subcode']) && is_numeric($error['error_subcode']) ? (int) $error['error_subcode'] : null;
        $details = $error['error_data']['details'] ?? null;
        $title = $error['error_user_title'] ?? $error['title'] ?? $error['message'] ?? ('HTTP '.$httpStatus);

        return new MetaError(
            class: $this->classifyCode($code, $httpStatus),
            code: $code,
            title: mb_substr((string) $title, 0, 255),
            httpStatus: $httpStatus,
            subcode: $subcode,
            details: is_string($details) ? mb_substr($details, 0, 500) : null,
            fbtraceId: isset($error['fbtrace_id']) ? (string) $error['fbtrace_id'] : null,
            retryAfterSeconds: $this->parseRetryAfter($retryAfterHeader),
        );
    }

    /**
     * Classify a failure that produced no HTTP response.
     *
     * @param  bool  $isSend  true for non-idempotent sends; for reads every transport failure is retryable
     */
    public function classifyTransport(Throwable $e, bool $isSend): MetaError
    {
        $beforeWrite = $this->failedBeforeWrite($e);
        $transport = $beforeWrite ? self::TRANSPORT_BEFORE_WRITE : self::TRANSPORT_AFTER_WRITE;
        $errno = $this->curlErrno($e);

        if ($beforeWrite || ! $isSend) {
            return new MetaError(
                class: self::CLASS_RETRYABLE,
                code: null,
                title: $beforeWrite
                    ? 'Network error before the request was sent'.($errno ? " (cURL {$errno})" : '')
                    : 'Network error'.($errno ? " (cURL {$errno})" : ''),
                transport: $transport,
            );
        }

        return new MetaError(
            class: self::CLASS_UNKNOWN_OUTCOME,
            code: null,
            title: 'Timed out or disconnected after the request was sent'.($errno ? " (cURL {$errno})" : ''),
            transport: $transport,
        );
    }

    /**
     * True when the request certainly never reached Meta: DNS, TCP connect, TLS handshake or a
     * connect timeout (CURLOPT_CONNECTTIMEOUT). Guzzle reports those as ConnectException
     * (incl. ConnectTimeoutException); an operation timeout (CURLOPT_TIMEOUT) is a
     * NetworkTimeoutException / ResponseTimeoutException instead.
     */
    public function failedBeforeWrite(Throwable $e): bool
    {
        for ($t = $e; $t !== null; $t = $t->getPrevious()) {
            if ($t instanceof ConnectException) {
                return true;
            }
        }

        // Fallback on the cURL message for other handlers (Guzzle formats "cURL error N: ...").
        $errno = $this->curlErrno($e);
        if (in_array($errno, [5, 6, 7, 35, 60], true)) {
            return true;
        }
        if ($errno === 28) {
            $message = $this->fullMessage($e);

            return (bool) preg_match('/Connection timed out|Connection timeout|Resolving timed out|name lookup timed out|SSL connection timeout/i', $message);
        }

        return false;
    }

    private function curlErrno(Throwable $e): ?int
    {
        return preg_match('/cURL error (\d+)/', $this->fullMessage($e), $m) ? (int) $m[1] : null;
    }

    private function fullMessage(Throwable $e): string
    {
        $parts = [];
        for ($t = $e; $t !== null; $t = $t->getPrevious()) {
            $parts[] = $t->getMessage();
        }

        return implode(' | ', $parts);
    }

    private function parseRetryAfter(?string $header): ?int
    {
        if ($header === null || $header === '') {
            return null;
        }
        if (ctype_digit($header)) {
            return (int) $header;
        }
        $ts = strtotime($header);

        return $ts === false ? null : max(0, $ts - time());
    }
}
