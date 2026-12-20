<?php

declare(strict_types=1);

namespace WHMCS\Module\Addon\Wagw\Dispatch;

use InvalidArgumentException;
use WHMCS\Module\Addon\Wagw\Config;

/**
 * Signed HTTP client for the central /api/v1 endpoints (ARCHITECTURE.md §8.1 wagwHmac, §9.1, §9.2, ADR-005).
 *
 * Canonical string (must match central App\Domain\Integrations\HmacSigner::canonical exactly):
 *   timestamp "\n" nonce "\n" UPPER(method) "\n" path "\n" hex(sha256(raw_body))
 * path is the request path from the central root (no query string), e.g. "/api/v1/status";
 * nonce is 32 lowercase hex; signature is lowercase hex HMAC-SHA256.
 *
 * cURL with 5 s connect / 15 s total timeouts, TLS peer and host verification on, HTTPS only,
 * no redirects. Never called from a WHMCS hook.
 */
final class Client
{
    public const HEADER_INSTALLATION = 'X-WAGW-Installation';

    public const HEADER_TIMESTAMP = 'X-WAGW-Timestamp';

    public const HEADER_NONCE = 'X-WAGW-Nonce';

    public const HEADER_SIGNATURE = 'X-WAGW-Signature';

    public const CONNECT_TIMEOUT_SECONDS = 5;

    public const TIMEOUT_SECONDS = 15;

    public const MAX_RESPONSE_BYTES = 1048576;

    public const PATH_STATUS = '/api/v1/status';

    public const PATH_STATS = '/api/v1/stats';

    public const PATH_HEARTBEAT = '/api/v1/heartbeat';

    public const PATH_EVENTS = '/api/v1/events';

    public const PATH_DOCUMENTS = '/api/v1/documents';

    /** @var callable(string, string, list<string>, string, int, int): array{status:int, body:string, headers?:array<string,string>, error?:?string} */
    private $transport;

    /** @var callable(): int */
    private $clock;

    /**
     * $transport is a test seam with the signature
     * (string $method, string $url, list<string> $headers, string $body, int $connectTimeout, int $timeout)
     * => array{status:int, body:string, headers?:array<string,string>, error?:?string}; defaults to cURL.
     * $clock returns unix seconds; defaults to time().
     */
    public function __construct(
        private string $centralUrl,
        private string $installationId,
        private string $secret,
        ?callable $transport = null,
        ?callable $clock = null,
    ) {
        $this->centralUrl = rtrim($centralUrl, '/');
        if (strtolower((string) parse_url($this->centralUrl, PHP_URL_SCHEME)) !== 'https') {
            throw new InvalidArgumentException('The central URL must use https.');
        }
        $this->transport = $transport ?? self::curlTransport(...);
        $this->clock = $clock ?? static fn (): int => time();
    }

    public static function fromConfig(Config $config, ?callable $transport = null, ?callable $clock = null): self
    {
        return new self($config->centralUrl(), $config->installationId(), $config->signingSecret(), $transport, $clock);
    }

    /** Connection test: installation name, server time and clock skew. */
    public function status(): Response
    {
        return $this->request('GET', self::PATH_STATUS);
    }

    /** Unread and unmatched counts plus inbox_url. */
    public function stats(): Response
    {
        return $this->request('GET', self::PATH_STATS);
    }

    public function heartbeat(string $addonVersion, int $outboxBacklog): Response
    {
        return $this->request('POST', self::PATH_HEARTBEAT, [
            'addon_version' => substr($addonVersion, 0, 20),
            'outbox_backlog' => max(0, $outboxBacklog),
        ]);
    }

    /**
     * @param list<array<string, mixed>> $events up to 50 envelopes (§8.2)
     */
    public function postEvents(array $events): Response
    {
        return $this->request('POST', self::PATH_EVENTS, ['events' => array_values($events)]);
    }

    /** 0.2.12: "Send on WhatsApp" from the client page; the dashboard sends the event's notification now. */
    public function resendEvent(string $eventKey): Response
    {
        return $this->request('POST', self::PATH_EVENTS.'/resend', ['event_key' => $eventKey]);
    }

    /** ADR-015: one invoice PDF, base64 in a signed JSON body. */
    public function postInvoicePdf(int $invoiceId, ?string $invoiceNumber, string $pdf): Response
    {
        return $this->request('POST', self::PATH_DOCUMENTS, [
            'kind' => 'invoice_pdf',
            'invoice_id' => $invoiceId,
            'invoice_number' => $invoiceNumber,
            'content_base64' => base64_encode($pdf),
        ]);
    }

    /**
     * @param null|array<string, mixed> $json request body; null sends an empty body
     */
    public function request(string $method, string $path, ?array $json = null): Response
    {
        $method = strtoupper($method);
        $path = '/'.ltrim($path, '/');
        $body = $json === null ? '' : json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $headers = [];
        foreach ($this->signedHeaders($method, $path, $body) as $name => $value) {
            $headers[] = $name.': '.$value;
        }
        $headers[] = 'Accept: application/json';
        if ($body !== '') {
            $headers[] = 'Content-Type: application/json';
        }
        $headers[] = 'User-Agent: wagw-whmcs-addon/'.Config::ADDON_VERSION;

        $result = ($this->transport)($method, $this->centralUrl.$path, $headers, $body, self::CONNECT_TIMEOUT_SECONDS, self::TIMEOUT_SECONDS);

        return new Response(
            (int) ($result['status'] ?? 0),
            (string) ($result['body'] ?? ''),
            array_change_key_case($result['headers'] ?? [], CASE_LOWER),
            isset($result['error']) && $result['error'] !== '' ? (string) $result['error'] : null,
        );
    }

    /**
     * @return array<string, string> the four X-WAGW-* headers
     */
    public function signedHeaders(string $method, string $path, string $body, ?int $timestamp = null, ?string $nonce = null): array
    {
        $ts = (string) ($timestamp ?? ($this->clock)());
        $nonce ??= bin2hex(random_bytes(16));

        return [
            self::HEADER_INSTALLATION => $this->installationId,
            self::HEADER_TIMESTAMP => $ts,
            self::HEADER_NONCE => $nonce,
            self::HEADER_SIGNATURE => self::sign($this->secret, $ts, $nonce, $method, $path, $body),
        ];
    }

    public static function canonical(string $timestamp, string $nonce, string $method, string $path, string $body): string
    {
        $path = '/'.ltrim((string) parse_url($path, PHP_URL_PATH), '/');

        return implode("\n", [$timestamp, $nonce, strtoupper($method), $path, hash('sha256', $body)]);
    }

    public static function sign(string $secret, string $timestamp, string $nonce, string $method, string $path, string $body): string
    {
        return hash_hmac('sha256', self::canonical($timestamp, $nonce, $method, $path, $body), $secret);
    }

    /**
     * @param list<string> $headers
     *
     * @return array{status:int, body:string, headers:array<string,string>, error:?string}
     */
    private static function curlTransport(string $method, string $url, array $headers, string $body, int $connectTimeout, int $timeout): array
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'headers' => [], 'error' => 'The PHP cURL extension is not available.'];
        }

        $responseHeaders = [];
        $buffer = '';
        $ch = curl_init($url);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$buffer): int {
                if (strlen($buffer) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    return 0; // abort: response too large
                }
                $buffer .= $chunk;

                return strlen($chunk);
            },
        ];
        if ($method !== 'GET') {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $options);

        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = $ok === false ? (curl_error($ch) ?: 'cURL error '.curl_errno($ch)) : null;
        curl_close($ch);

        return ['status' => $error === null ? $status : 0, 'body' => $buffer, 'headers' => $responseHeaders, 'error' => $error];
    }
}
