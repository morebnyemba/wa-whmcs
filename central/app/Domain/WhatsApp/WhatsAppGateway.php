<?php

namespace App\Domain\WhatsApp;

/**
 * The only seam to the Meta WhatsApp Cloud API (ADR-006). Implementations: CloudApiGateway, FakeGateway.
 *
 * - Send methods never throw for Meta or network errors; they return a SendResult with a classified
 *   MetaError. $callbackData is sent as biz_opaque_callback_data (use message.uuid) so status
 *   webhooks can resolve an "unknown_outcome" send.
 * - All other methods throw GatewayException on failure.
 * - $to is an E.164 number; a leading "+" is optional.
 */
interface WhatsAppGateway
{
    /**
     * @param  array<int, array<string, mixed>>  $components  Meta "components" array (built by TemplateRenderer, T-12)
     */
    public function sendTemplate(string $phoneNumberId, string $to, string $templateName, string $languageCode, array $components, string $callbackData): SendResult;

    public function sendText(string $phoneNumberId, string $to, string $body, string $callbackData, bool $previewUrl = false): SendResult;

    /**
     * @param  string  $mediaType  image | document | audio | video | sticker
     * @param  string  $mediaId  id returned by uploadMedia()
     */
    public function sendMedia(string $phoneNumberId, string $to, string $mediaType, string $mediaId, string $callbackData, ?string $caption = null, ?string $filename = null): SendResult;

    /** Upload a local file; returns the Meta media id. */
    public function uploadMedia(string $phoneNumberId, string $localPath, string $mimeType): string;

    /**
     * Resumable Upload API (ADR-015): uploads a sample file for a template's media header and returns its
     * handle (the "h" value) for example.header_handle. POST /{app-id}/uploads, then POST /upload:{id}.
     */
    public function uploadSampleHandle(string $appId, string $localPath, string $mimeType): string;

    /**
     * Media metadata for an inbound media id.
     *
     * @return array{url: string, mime_type: ?string, sha256: ?string, file_size: ?int, id: string}
     */
    public function getMedia(string $mediaId): array;

    /** Stream a media URL (from getMedia) to $destinationPath; returns bytes written. Enforces $maxBytes. */
    public function downloadMedia(string $url, string $destinationPath, int $maxBytes): int;

    /**
     * Every message template of a WABA (all pages).
     *
     * @return list<array<string, mixed>> raw Graph template objects (id, name, language, status, category, components, parameter_format, quality_score)
     */
    public function listTemplates(string $wabaId): array;

    /**
     * Submits a new message template for Meta's review: POST /{waba-id}/message_templates (ADR-014).
     *
     * @param  array<string, mixed>  $template  name, language, category, parameter_format, components
     * @return array<string, mixed> id, status (e.g. PENDING, APPROVED, REJECTED), category
     */
    public function createTemplate(string $wabaId, array $template): array;

    /**
     * @return array<string, mixed> id, display_phone_number, verified_name, quality_rating, ...
     */
    public function phoneInfo(string $phoneNumberId): array;

    /**
     * Phone numbers registered on a WABA. Also proves that the token works (used by wagw:doctor).
     *
     * @return list<array<string, mixed>>
     */
    public function listPhoneNumbers(string $wabaId): array;

    /**
     * Apps subscribed to the WABA's webhooks (GET /{waba-id}/subscribed_apps). Without this app in the list,
     * Meta sends no message webhooks for the account even when the callback URL is verified.
     *
     * @return list<array<string, mixed>>
     */
    public function subscribedApps(string $wabaId): array;

    /** Subscribes this app (the token's app) to the WABA's webhooks: POST /{waba-id}/subscribed_apps. */
    public function subscribeApp(string $wabaId): bool;

    /**
     * Registers a phone number with the Cloud API: POST /{phone-number-id}/register with the 6-digit two-step
     * verification PIN (the existing one, or a new one if none is set). Meta allows 10 attempts per 72 h.
     */
    public function registerNumber(string $phoneNumberId, string $pin): bool;
}
