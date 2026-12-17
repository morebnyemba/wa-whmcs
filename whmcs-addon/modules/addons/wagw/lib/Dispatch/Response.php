<?php

declare(strict_types=1);

namespace WHMCS\Module\Addon\Wagw\Dispatch;

/**
 * Result of one Client call. status 0 means the request never got an HTTP response (network/TLS error).
 * Central errors use {"error":{"code","message","request_id",...}} (ARCHITECTURE.md §8.4).
 */
final class Response
{
    /** @var null|array<string, mixed> */
    private ?array $json;

    /**
     * @param array<string, string> $headers lower-cased header names
     */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = [],
        public readonly ?string $transportError = null,
    ) {
        $decoded = $body === '' ? null : json_decode($body, true);
        $this->json = is_array($decoded) ? $decoded : null;
    }

    /** @return null|array<string, mixed> */
    public function json(): ?array
    {
        return $this->json;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->json;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }

        return $value;
    }

    public function ok(): bool
    {
        return $this->transportError === null && $this->status >= 200 && $this->status < 300 && $this->json !== null;
    }

    /** network_error | <central error code> | http_<status> | invalid_response; null when ok(). */
    public function errorCode(): ?string
    {
        if ($this->ok()) {
            return null;
        }
        if ($this->transportError !== null || $this->status === 0) {
            return 'network_error';
        }
        $code = $this->get('error.code');
        if (is_string($code) && $code !== '') {
            return $code;
        }

        return $this->status >= 200 && $this->status < 300 ? 'invalid_response' : 'http_'.$this->status;
    }

    public function errorMessage(): ?string
    {
        if ($this->ok()) {
            return null;
        }
        if ($this->transportError !== null) {
            return $this->transportError;
        }
        $message = $this->get('error.message');
        if (is_string($message) && $message !== '') {
            return $message;
        }
        $page = $this->interceptedBy();
        if ($page !== null) {
            return 'HTTP '.$this->status.': a web page'.($page !== '' ? ' ("'.$page.'")' : '').' answered instead of the central app'
                .' (hosting bot protection?). Ask the dashboard host to exclude /api/v1/ from browser-verification challenges.';
        }

        return 'HTTP '.$this->status;
    }

    /**
     * A web page answered instead of the central app: typically the dashboard host's bot protection
     * ("One moment, please...") intercepting server-to-server API calls. Returns the page title, or '' if none.
     */
    public function interceptedBy(): ?string
    {
        if ($this->json !== null || (stripos($this->body, '<html') === false && stripos($this->body, '<!doctype') === false)) {
            return null;
        }

        return preg_match('/<title>(.*?)<\/title>/is', $this->body, $m) ? trim(strip_tags($m[1])) : '';
    }

    public function requestId(): ?string
    {
        $id = $this->get('error.request_id');

        return is_string($id) ? $id : null;
    }

    /** Network errors, 5xx and 429 are worth retrying later; 4xx other than 429 need an admin fix. */
    public function isRetryable(): bool
    {
        return !$this->ok() && ($this->status === 0 || $this->status === 429 || $this->status >= 500);
    }

    public function retryAfterSeconds(): ?int
    {
        $v = $this->headers['retry-after'] ?? null;

        return $v !== null && ctype_digit($v) ? (int) $v : null;
    }
}
