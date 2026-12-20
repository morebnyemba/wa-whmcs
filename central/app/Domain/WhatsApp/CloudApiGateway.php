<?php

namespace App\Domain\WhatsApp;

use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException as HttpRequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Meta WhatsApp Cloud API adapter (ADR-006, §8.3, §9.2).
 *
 * - Graph version pinned from WAGW_META_GRAPH_VERSION; it is part of every URL.
 * - Every call has an explicit connect timeout and a total timeout (5 s / 20 s, media 60 s).
 * - No automatic retries here: a send is not idempotent, so retry policy belongs to the sender.
 * - Sends carry biz_opaque_callback_data for the unknown-outcome protocol.
 */
class CloudApiGateway implements WhatsAppGateway
{
    private const MAX_TEMPLATE_PAGES = 50;

    private const TEMPLATE_FIELDS = 'id,name,language,status,category,components,parameter_format,quality_score';

    /** Inbound media is served from Meta CDN hosts only; anything else is refused (SSRF guard). */
    private const MEDIA_HOST_SUFFIXES = ['.fbsbx.com', '.facebook.com', '.fbcdn.net', '.whatsapp.net'];

    public function __construct(
        private readonly ErrorClassifier $classifier,
        private readonly ?string $accessToken,
        private readonly string $graphVersion,
        private readonly string $baseUrl = 'https://graph.facebook.com',
        private readonly int $connectTimeout = 5,
        private readonly int $sendTimeout = 20,
        private readonly int $mediaTimeout = 60,
    ) {
        if (! preg_match('/^v\d+\.\d+$/', $graphVersion)) {
            throw new InvalidArgumentException('WAGW_META_GRAPH_VERSION must look like v27.0');
        }
        if ($connectTimeout <= 0 || $sendTimeout <= 0 || $mediaTimeout <= 0) {
            throw new InvalidArgumentException('Meta timeouts must be positive');
        }
    }

    /** Built from config/wagw.php (meta.*). */
    public static function fromConfig(ErrorClassifier $classifier): self
    {
        $meta = (array) config('wagw.meta');

        return new self(
            $classifier,
            $meta['access_token'] ?? null,
            (string) ($meta['graph_version'] ?? 'v27.0'),
            rtrim((string) ($meta['graph_base_url'] ?? 'https://graph.facebook.com'), '/'),
            (int) ($meta['timeouts']['connect'] ?? 5),
            (int) ($meta['timeouts']['send'] ?? 20),
            (int) ($meta['timeouts']['media'] ?? 60),
        );
    }

    public function graphVersion(): string
    {
        return $this->graphVersion;
    }

    public function sendTemplate(string $phoneNumberId, string $to, string $templateName, string $languageCode, array $components, string $callbackData): SendResult
    {
        $template = ['name' => $templateName, 'language' => ['code' => $languageCode]];
        if ($components !== []) {
            $template['components'] = array_values($components);
        }

        return $this->send($phoneNumberId, $to, 'template', ['template' => $template], $callbackData);
    }

    public function sendText(string $phoneNumberId, string $to, string $body, string $callbackData, bool $previewUrl = false): SendResult
    {
        return $this->send($phoneNumberId, $to, 'text', ['text' => ['preview_url' => $previewUrl, 'body' => $body]], $callbackData);
    }

    public function sendMedia(string $phoneNumberId, string $to, string $mediaType, string $mediaId, string $callbackData, ?string $caption = null, ?string $filename = null): SendResult
    {
        if (! in_array($mediaType, ['image', 'document', 'audio', 'video', 'sticker'], true)) {
            throw new InvalidArgumentException("Unsupported media type {$mediaType}");
        }
        $media = ['id' => $mediaId];
        if ($caption !== null && in_array($mediaType, ['image', 'document', 'video'], true)) {
            $media['caption'] = $caption;
        }
        if ($filename !== null && $mediaType === 'document') {
            $media['filename'] = $filename;
        }

        return $this->send($phoneNumberId, $to, $mediaType, [$mediaType => $media], $callbackData);
    }

    public function uploadMedia(string $phoneNumberId, string $localPath, string $mimeType): string
    {
        $stream = @fopen($localPath, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Cannot read media file for upload');
        }

        try {
            $json = $this->call(fn () => $this->http($this->mediaTimeout)
                ->attach('file', $stream, basename($localPath), ['Content-Type' => $mimeType])
                ->post($this->path($phoneNumberId, 'media'), ['messaging_product' => 'whatsapp', 'type' => $mimeType]));
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if (! is_string($json['id'] ?? null)) {
            throw new GatewayException(new MetaError(ErrorClassifier::CLASS_RETRYABLE, null, 'Media upload returned no id'));
        }

        return $json['id'];
    }

    public function uploadSampleHandle(string $appId, string $localPath, string $mimeType): string
    {
        $bytes = @file_get_contents($localPath);
        if ($bytes === false || $bytes === '') {
            throw new RuntimeException('Cannot read the sample file');
        }
        // Per developers.facebook.com/docs/graph-api/guides/upload (read 2026-12-20).
        $session = $this->call(fn () => $this->http($this->mediaTimeout)->post($this->path($appId, 'uploads').'?'.http_build_query([
            'file_name' => basename($localPath), 'file_length' => strlen($bytes), 'file_type' => $mimeType,
        ])));
        $sessionId = $session['id'] ?? null;
        if (! is_string($sessionId) || ! preg_match('/^upload:[A-Za-z0-9_.=?&\-]+$/', $sessionId)) {
            throw new GatewayException(new MetaError(ErrorClassifier::CLASS_RETRYABLE, null, 'Upload session returned no id'));
        }
        $json = $this->call(fn () => Http::withHeaders(['Authorization' => 'OAuth '.$this->accessToken, 'file_offset' => '0'])
            ->acceptJson()->withUserAgent('wagw-central')
            ->connectTimeout($this->connectTimeout)->timeout($this->mediaTimeout)
            ->withBody($bytes, $mimeType)
            ->post($this->baseUrl.'/'.$this->graphVersion.'/'.$sessionId));
        if (! is_string($json['h'] ?? null) || $json['h'] === '') {
            throw new GatewayException(new MetaError(ErrorClassifier::CLASS_RETRYABLE, null, 'Upload returned no file handle'));
        }

        return $json['h'];
    }

    public function getMedia(string $mediaId): array
    {
        $json = $this->call(fn () => $this->http($this->sendTimeout)->get($this->path($mediaId)));

        if (! is_string($json['url'] ?? null)) {
            throw new GatewayException(new MetaError(ErrorClassifier::CLASS_TERMINAL, null, 'Media metadata has no url'));
        }

        return [
            'url' => $json['url'],
            'mime_type' => $json['mime_type'] ?? null,
            'sha256' => $json['sha256'] ?? null,
            'file_size' => isset($json['file_size']) ? (int) $json['file_size'] : null,
            'id' => (string) ($json['id'] ?? $mediaId),
        ];
    }

    public function downloadMedia(string $url, string $destinationPath, int $maxBytes): int
    {
        $this->assertMediaUrl($url);

        $tooLarge = false;
        $guard = function ($downloadTotal, $downloaded) use ($maxBytes, &$tooLarge): void {
            if ($downloaded > $maxBytes || $downloadTotal > $maxBytes) {
                $tooLarge = true;
                throw new RuntimeException('Media exceeds the size limit');
            }
        };

        try {
            $response = $this->authorized($this->mediaTimeout)
                ->withOptions(['sink' => $destinationPath, 'progress' => $guard])
                ->get($url);
        } catch (ConnectionException|TransferException|HttpRequestException $e) {
            @unlink($destinationPath);
            if ($tooLarge) {
                // Aborted by the size guard: retrying would only download the same oversized file.
                throw new GatewayException(new MetaError(ErrorClassifier::CLASS_TERMINAL, null, 'Media exceeds the size limit'), $e);
            }
            if ($e instanceof HttpRequestException) {
                throw new GatewayException($this->classifyHttpException($e), $e);
            }
            throw new GatewayException($this->classifier->classifyTransport($e, false), $e);
        }

        if (! $response->successful()) {
            @unlink($destinationPath);
            throw new GatewayException($this->classifier->classifyResponse($response->status(), $this->decode($response), $response->header('Retry-After')));
        }

        clearstatcache(true, $destinationPath);
        $bytes = is_file($destinationPath) ? (int) filesize($destinationPath) : 0;
        if ($bytes > $maxBytes) {
            @unlink($destinationPath);
            throw new GatewayException(new MetaError(ErrorClassifier::CLASS_TERMINAL, null, 'Media exceeds the size limit'));
        }

        return $bytes;
    }

    public function listTemplates(string $wabaId): array
    {
        $query = ['fields' => self::TEMPLATE_FIELDS, 'limit' => 100];
        $all = [];

        for ($page = 0; $page < self::MAX_TEMPLATE_PAGES; $page++) {
            $json = $this->call(fn () => $this->http($this->sendTimeout)->get($this->path($wabaId, 'message_templates'), $query));

            foreach ((array) ($json['data'] ?? []) as $template) {
                if (is_array($template)) {
                    $all[] = $template;
                }
            }

            $after = $json['paging']['cursors']['after'] ?? null;
            if (empty($json['paging']['next']) || ! is_string($after) || $after === '') {
                break;
            }
            $query['after'] = $after;
        }

        return $all;
    }

    public function createTemplate(string $wabaId, array $template): array
    {
        return $this->call(fn () => $this->http($this->sendTimeout)->post($this->path($wabaId, 'message_templates'), $template));
    }

    public function phoneInfo(string $phoneNumberId): array
    {
        return $this->call(fn () => $this->http($this->sendTimeout)->get($this->path($phoneNumberId), [
            'fields' => 'id,display_phone_number,verified_name,quality_rating,code_verification_status,name_status,platform_type,throughput',
        ]));
    }

    public function listPhoneNumbers(string $wabaId): array
    {
        $json = $this->call(fn () => $this->http($this->sendTimeout)->get($this->path($wabaId, 'phone_numbers'), [
            'fields' => 'id,display_phone_number,verified_name,quality_rating',
        ]));

        return array_values(array_filter((array) ($json['data'] ?? []), 'is_array'));
    }

    public function subscribedApps(string $wabaId): array
    {
        $json = $this->call(fn () => $this->http($this->sendTimeout)->get($this->path($wabaId, 'subscribed_apps')));

        return array_values(array_filter((array) ($json['data'] ?? []), 'is_array'));
    }

    public function subscribeApp(string $wabaId): bool
    {
        $json = $this->call(fn () => $this->http($this->sendTimeout)->post($this->path($wabaId, 'subscribed_apps')));

        return (bool) ($json['success'] ?? true);
    }

    public function registerNumber(string $phoneNumberId, string $pin): bool
    {
        $json = $this->call(fn () => $this->http($this->sendTimeout)->post($this->path($phoneNumberId, 'register'), [
            'messaging_product' => 'whatsapp',
            'pin' => $pin,
        ]));

        // Meta documents no success body for register; an error response raises GatewayException in call().
        return (bool) ($json['success'] ?? true);
    }

    /**
     * @param  array<string, mixed>  $typed  the type-specific part of the payload
     */
    private function send(string $phoneNumberId, string $to, string $type, array $typed, string $callbackData): SendResult
    {
        if ($this->accessToken === null || $this->accessToken === '') {
            return SendResult::failed(new MetaError(ErrorClassifier::CLASS_AUTH, null, 'WAGW_META_ACCESS_TOKEN is not set'));
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => ltrim($to, '+'),
            'type' => $type,
            ...$typed,
            'biz_opaque_callback_data' => $callbackData,
        ];

        try {
            $response = $this->http($this->sendTimeout)->post($this->path($phoneNumberId, 'messages'), $payload);
        } catch (ConnectionException|TransferException $e) {
            return SendResult::failed($this->classifier->classifyTransport($e, true));
        } catch (HttpRequestException $e) {
            // Transport failed after Meta already answered with an error status (e.g. a 5xx whose body
            // timed out): Laravel throws instead of returning the response. Sends must never throw.
            return SendResult::failed($this->classifyHttpException($e));
        }

        if ($response->successful()) {
            $wamid = $response->json('messages.0.id');
            if (is_string($wamid) && $wamid !== '') {
                return SendResult::accepted($wamid, $response->json('messages.0.message_status') ?? 'accepted');
            }

            // 2xx without a wamid: Meta may or may not have queued it. Let the status webhook decide.
            return SendResult::failed(new MetaError(ErrorClassifier::CLASS_UNKNOWN_OUTCOME, null, 'Meta returned no message id', $response->status(), transport: ErrorClassifier::TRANSPORT_AFTER_WRITE));
        }

        return SendResult::failed($this->classifier->classifyResponse($response->status(), $this->decode($response), $response->header('Retry-After')));
    }

    /**
     * Run a non-send call and return its decoded JSON, or throw GatewayException.
     *
     * @param  callable(): Response  $request
     * @return array<string, mixed>
     */
    private function call(callable $request): array
    {
        if ($this->accessToken === null || $this->accessToken === '') {
            throw new GatewayException(new MetaError(ErrorClassifier::CLASS_AUTH, null, 'WAGW_META_ACCESS_TOKEN is not set'));
        }

        try {
            $response = $request();
        } catch (ConnectionException|TransferException $e) {
            throw new GatewayException($this->classifier->classifyTransport($e, false), $e);
        } catch (HttpRequestException $e) {
            throw new GatewayException($this->classifyHttpException($e), $e);
        }

        $json = $this->decode($response);
        if (! $response->successful()) {
            throw new GatewayException($this->classifier->classifyResponse($response->status(), $json, $response->header('Retry-After')));
        }

        return $json ?? [];
    }

    /** An error response that Laravel raised as an exception because the transfer failed mid-body. */
    private function classifyHttpException(HttpRequestException $e): MetaError
    {
        $response = $e->response;

        return $this->classifier->classifyResponse($response->status(), $this->decode($response), $response->header('Retry-After') ?: null);
    }

    private function http(int $timeout): PendingRequest
    {
        return $this->authorized($timeout)->baseUrl($this->baseUrl.'/'.$this->graphVersion);
    }

    private function authorized(int $timeout): PendingRequest
    {
        return Http::withToken((string) $this->accessToken)
            ->acceptJson()
            ->withUserAgent('wagw-central')
            ->connectTimeout($this->connectTimeout)
            ->timeout($timeout);
    }

    private function path(string $id, string $edge = ''): string
    {
        if (! preg_match('/^[A-Za-z0-9_.\-]+$/', $id)) {
            throw new InvalidArgumentException('Invalid Graph object id');
        }

        return $edge === '' ? $id : $id.'/'.$edge;
    }

    /** @return array<string, mixed>|null */
    private function decode(Response $response): ?array
    {
        try {
            $json = $response->json();
        } catch (Throwable) {
            return null;
        }

        return is_array($json) ? $json : null;
    }

    private function assertMediaUrl(string $url): void
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $ok = ($parts['scheme'] ?? '') === 'https' && $host !== '';
        if ($ok) {
            $ok = false;
            foreach (self::MEDIA_HOST_SUFFIXES as $suffix) {
                if (str_ends_with('.'.$host, $suffix)) {
                    $ok = true;
                    break;
                }
            }
        }
        if (! $ok) {
            throw new GatewayException(new MetaError(ErrorClassifier::CLASS_TERMINAL, null, 'Media URL is not a Meta host'));
        }
    }
}
