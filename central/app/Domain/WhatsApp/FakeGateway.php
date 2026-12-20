<?php

namespace App\Domain\WhatsApp;

use PHPUnit\Framework\Assert;

/**
 * Deterministic in-memory gateway for tests, local development and staging dry-runs.
 *
 * By default every send is accepted with a predictable wamid. Failure injection (§15):
 *   $fake->failNextSend(ErrorClassifier::CLASS_TERMINAL, 132001)   // Meta error with code
 *   $fake->timeoutAfterWrite()                                   // unknown_outcome
 *   $fake->timeoutBeforeWrite()                                  // retryable, request never written
 *   $fake->failNextCall(...)                                     // next non-send call throws GatewayException
 * Queued outcomes are consumed in order, one per send.
 */
class FakeGateway implements WhatsAppGateway
{
    /** @var list<array<string, mixed>> every send attempt (accepted or not), in order */
    public array $sent = [];

    /** @var list<SendResult|MetaError> */
    private array $sendQueue = [];

    /** @var list<MetaError> */
    private array $callQueue = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $templates = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $phoneNumbers = [];

    /** @var array<string, array{url: string, mime_type: ?string, sha256: ?string, file_size: ?int, id: string, content: string}> */
    private array $media = [];

    private int $counter = 0;

    /** @var array<string, list<array<string, mixed>>> WABA id => subscribed apps */
    private array $subscribed = [];

    /** @var list<array<string, mixed>> templates submitted with createTemplate (tests only) */
    public array $created = [];

    /** @var array<string, string> template name => error title Meta answers when it is submitted (tests only) */
    public array $refuseTemplates = [];

    /** @var array<string, string> phone number id => PIN it was registered with (tests only) */
    public array $registered = [];

    public function __construct(private readonly ErrorClassifier $classifier = new ErrorClassifier) {}

    // ---- configuration -------------------------------------------------------------------

    public function failNextSend(string $class, ?int $code = null, string $title = 'Fake failure', ?int $httpStatus = null): static
    {
        $this->sendQueue[] = new MetaError($class, $code, $title, $httpStatus);

        return $this;
    }

    /** Queue a Meta error payload as CloudApiGateway would classify it. */
    public function failNextSendWithCode(int $code, int $httpStatus = 400, string $title = 'Fake Meta error'): static
    {
        $this->sendQueue[] = $this->classifier->classifyResponse($httpStatus, ['error' => ['code' => $code, 'message' => $title]]);

        return $this;
    }

    public function timeoutAfterWrite(): static
    {
        $this->sendQueue[] = new MetaError(ErrorClassifier::CLASS_UNKNOWN_OUTCOME, null, 'Fake operation timeout', transport: ErrorClassifier::TRANSPORT_AFTER_WRITE);

        return $this;
    }

    public function timeoutBeforeWrite(): static
    {
        $this->sendQueue[] = new MetaError(ErrorClassifier::CLASS_RETRYABLE, null, 'Fake connect timeout', transport: ErrorClassifier::TRANSPORT_BEFORE_WRITE);

        return $this;
    }

    public function queueResult(SendResult $result): static
    {
        $this->sendQueue[] = $result;

        return $this;
    }

    public function failNextCall(string $class, ?int $code = null, string $title = 'Fake failure'): static
    {
        $this->callQueue[] = new MetaError($class, $code, $title);

        return $this;
    }

    /** @param list<array<string, mixed>> $templates raw Graph template objects */
    public function setTemplates(string $wabaId, array $templates): static
    {
        $this->templates[$wabaId] = $templates;

        return $this;
    }

    /** @param list<array<string, mixed>> $numbers */
    public function setPhoneNumbers(string $wabaId, array $numbers): static
    {
        $this->phoneNumbers[$wabaId] = $numbers;

        return $this;
    }

    public function addMedia(string $mediaId, string $content, string $mimeType = 'image/jpeg'): static
    {
        $this->media[$mediaId] = [
            'url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid='.$mediaId,
            'mime_type' => $mimeType,
            'sha256' => hash('sha256', $content),
            'file_size' => strlen($content),
            'id' => $mediaId,
            'content' => $content,
        ];

        return $this;
    }

    // ---- gateway -------------------------------------------------------------------------

    public function sendTemplate(string $phoneNumberId, string $to, string $templateName, string $languageCode, array $components, string $callbackData): SendResult
    {
        return $this->record($phoneNumberId, $to, 'template', [
            'template' => ['name' => $templateName, 'language' => ['code' => $languageCode], 'components' => $components],
        ], $callbackData);
    }

    public function sendText(string $phoneNumberId, string $to, string $body, string $callbackData, bool $previewUrl = false): SendResult
    {
        return $this->record($phoneNumberId, $to, 'text', ['text' => ['preview_url' => $previewUrl, 'body' => $body]], $callbackData);
    }

    public function sendMedia(string $phoneNumberId, string $to, string $mediaType, string $mediaId, string $callbackData, ?string $caption = null, ?string $filename = null): SendResult
    {
        return $this->record($phoneNumberId, $to, $mediaType, [$mediaType => array_filter(['id' => $mediaId, 'caption' => $caption, 'filename' => $filename])], $callbackData);
    }

    public function uploadMedia(string $phoneNumberId, string $localPath, string $mimeType): string
    {
        $this->nextCall();
        $id = 'fake-media-'.(++$this->counter);
        $this->addMedia($id, (string) @file_get_contents($localPath), $mimeType);

        return $id;
    }

    /** @var list<string> sample files uploaded for template headers */
    public array $sampleHandles = [];

    public function uploadSampleHandle(string $appId, string $localPath, string $mimeType): string
    {
        $this->nextCall();
        $handle = '4::fake-handle-'.(count($this->sampleHandles) + 1);
        $this->sampleHandles[] = basename($localPath);

        return $handle;
    }

    public function getMedia(string $mediaId): array
    {
        $this->nextCall();
        if (! isset($this->media[$mediaId])) {
            throw new GatewayException(new MetaError(ErrorClassifier::CLASS_TERMINAL, 100, 'Unknown media id', 400));
        }
        $m = $this->media[$mediaId];
        unset($m['content']);

        return $m;
    }

    public function downloadMedia(string $url, string $destinationPath, int $maxBytes): int
    {
        $this->nextCall();
        foreach ($this->media as $m) {
            if ($m['url'] === $url) {
                if (strlen($m['content']) > $maxBytes) {
                    throw new GatewayException(new MetaError(ErrorClassifier::CLASS_TERMINAL, null, 'Media exceeds the size limit'));
                }
                file_put_contents($destinationPath, $m['content']);

                return strlen($m['content']);
            }
        }
        throw new GatewayException(new MetaError(ErrorClassifier::CLASS_TERMINAL, null, 'Unknown media url', 404));
    }

    public function listTemplates(string $wabaId): array
    {
        $this->nextCall();

        return $this->templates[$wabaId] ?? [];
    }

    public function createTemplate(string $wabaId, array $template): array
    {
        $this->nextCall();
        if (isset($this->refuseTemplates[$template['name'] ?? ''])) {
            throw new GatewayException(new MetaError(ErrorClassifier::CLASS_TERMINAL, 100, $this->refuseTemplates[$template['name']], 400));
        }
        $id = (string) (990000000000000 + count($this->created) + 1);
        $this->created[] = ['waba_id' => $wabaId] + $template;
        $this->templates[$wabaId][] = ['id' => $id, 'status' => 'PENDING', 'quality_score' => null] + $template;

        return ['id' => $id, 'status' => 'PENDING', 'category' => $template['category'] ?? null];
    }

    public function phoneInfo(string $phoneNumberId): array
    {
        $this->nextCall();
        foreach ($this->phoneNumbers as $numbers) {
            foreach ($numbers as $n) {
                if ((string) ($n['id'] ?? '') === $phoneNumberId) {
                    return $n;
                }
            }
        }
        throw new GatewayException(new MetaError(ErrorClassifier::CLASS_TERMINAL, 100, 'Unknown phone number id', 400));
    }

    public function listPhoneNumbers(string $wabaId): array
    {
        $this->nextCall();

        return $this->phoneNumbers[$wabaId] ?? [];
    }

    public function subscribedApps(string $wabaId): array
    {
        $this->nextCall();

        return $this->subscribed[$wabaId] ?? [];
    }

    public function subscribeApp(string $wabaId): bool
    {
        $this->nextCall();
        $this->subscribed[$wabaId] = [['whatsapp_business_api_data' => ['id' => '900000000000001', 'name' => 'WhatsApp Gateway']]];

        return true;
    }

    public function registerNumber(string $phoneNumberId, string $pin): bool
    {
        $this->nextCall();
        $this->phoneInfo($phoneNumberId); // unknown ids fail like Meta does
        $this->registered[$phoneNumberId] = $pin;

        return true;
    }

    // ---- assertions ----------------------------------------------------------------------

    public function assertSentCount(int $expected): void
    {
        Assert::assertCount($expected, $this->sent, 'Unexpected number of WhatsApp sends.');
    }

    public function assertSentTo(string $to, ?string $type = null): void
    {
        $to = ltrim($to, '+');
        $match = array_filter($this->sent, fn ($s) => $s['to'] === $to && ($type === null || $s['type'] === $type));
        Assert::assertNotEmpty($match, "No WhatsApp send to {$to}".($type ? " of type {$type}" : '').'.');
    }

    public function assertNothingSent(): void
    {
        Assert::assertSame([], $this->sent, 'Unexpected WhatsApp sends.');
    }

    // ---- internals -----------------------------------------------------------------------

    /** @param array<string, mixed> $typed */
    private function record(string $phoneNumberId, string $to, string $type, array $typed, string $callbackData): SendResult
    {
        $n = ++$this->counter;
        $next = array_shift($this->sendQueue);
        $result = match (true) {
            $next instanceof SendResult => $next,
            $next instanceof MetaError => SendResult::failed($next),
            default => SendResult::accepted(self::wamidFor($callbackData, $n)),
        };

        $this->sent[] = [
            'phone_number_id' => $phoneNumberId,
            'to' => ltrim($to, '+'),
            'type' => $type,
            'payload' => $typed,
            'biz_opaque_callback_data' => $callbackData,
            'result' => $result,
        ];

        return $result;
    }

    /** Deterministic wamid: same callback data and attempt number give the same id. */
    public static function wamidFor(string $callbackData, int $attempt): string
    {
        return 'wamid.FAKE'.strtoupper(substr(hash('sha256', $callbackData.'#'.$attempt), 0, 32));
    }

    private function nextCall(): void
    {
        $error = array_shift($this->callQueue);
        if ($error !== null) {
            throw new GatewayException($error);
        }
    }
}
