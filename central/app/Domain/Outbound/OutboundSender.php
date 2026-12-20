<?php

namespace App\Domain\Outbound;

use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\Media;
use App\Domain\Conversations\Message;
use App\Domain\Conversations\MessageStatusMachine;
use App\Domain\Documents\DocumentPending;
use App\Domain\Documents\InvoiceDocuments;
use App\Domain\Monitoring\SystemStatus;
use App\Domain\Notifications\MessagingLimitGuard;
use App\Domain\WhatsApp\ErrorClassifier;
use App\Domain\WhatsApp\GatewayException;
use App\Domain\WhatsApp\MetaError;
use App\Domain\WhatsApp\SendResult;
use App\Domain\WhatsApp\WhatsAppGateway;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Outbound sender (ARCHITECTURE.md §7.2, §8.4, §9.2, ADR-003, ADR-006).
 *
 * drain() claims queued/deferred messages with a lease (priority 1 first, then id), runs the messaging-limit
 * guard, sends through WhatsAppGateway with biz_opaque_callback_data = message.uuid and applies the classified
 * result through MessageStatusMachine. No DB transaction is open during a send: the claim is committed first,
 * the result is written after (§9.2).
 *
 *   accepted         -> accepted (wamid stored; NOT delivered)
 *   retryable        -> deferred with 1, 2, 4 ... 128 min backoff plus jitter; failed after 8 attempts
 *   messaging_limit  -> deferred for an hour, attempt not counted
 *   auth             -> deferred, attempt not counted; the whole sender pauses for 15 min (meta.token_error)
 *   terminal         -> failed with code and title
 *   unknown_outcome  -> unknown; sweep(): no callback within 15 min -> queued ONCE, the second time -> failed
 *
 * An expired 'sending' lease is never reclaimed (Lease docblock): sweep() turns it into 'unknown', because the
 * request may have reached Meta before the process died.
 */
class OutboundSender
{
    public const BATCH_SIZE = 4;          // BATCH_SIZE x 25 s worst-case send stays inside the lease

    public const LEASE_SECONDS = 120;

    /** A claimed row whose lease ends sooner than this is handed back instead of sent. */
    public const LEASE_SAFETY_SECONDS = 30;

    public const MAX_ATTEMPTS = 8;

    /** attempt number => minutes before the next try (§7.2). */
    public const BACKOFF_MINUTES = [1 => 1, 2 => 2, 3 => 4, 4 => 8, 5 => 16, 6 => 32, 7 => 64, 8 => 128];

    /** Up to +20 % random jitter on each backoff step. */
    public const JITTER = 0.2;

    public const UNKNOWN_WAIT_MINUTES = 15;

    public const AUTH_PAUSE_MINUTES = 15;

    public const LIMIT_ERROR_DEFER_MINUTES = 60;

    public const WINDOW_HOURS = 24;

    public const PAUSE_KEY = 'outbound.paused_until';

    public const TOKEN_ERROR_KEY = 'meta.token_error';

    public const RESULT_ACCEPTED = 'accepted';

    public const RESULT_DEFERRED = 'deferred';

    public const RESULT_FAILED = 'failed';

    public const RESULT_UNKNOWN = 'unknown';

    public const RESULT_LIMITED = 'limited';      // held back by MessagingLimitGuard or Meta's limit error

    public const RESULT_PAUSED = 'paused';        // auth error: sender paused

    public const RESULT_RELEASED = 'released';    // handed back unsent (budget, pause, lease about to expire)

    private const CLAIMABLE = ['queued', 'deferred'];

    public function __construct(
        private readonly WhatsAppGateway $gateway,
        private readonly MessagingLimitGuard $guard,
        private readonly InvoiceDocuments $documents,
    ) {}

    /**
     * Sends due messages until none are left, $max messages were claimed or the deadline (unix time) passed.
     *
     * @return array{claimed: int, accepted: int, deferred: int, failed: int, unknown: int, limited: int, paused: int, released: int}
     */
    public function drain(?float $deadline = null, ?int $max = null): array
    {
        $stats = ['claimed' => 0, 'accepted' => 0, 'deferred' => 0, 'failed' => 0, 'unknown' => 0,
            'limited' => 0, 'paused' => 0, 'released' => 0];

        if ($this->isPaused()) {
            return $stats;
        }

        $this->guard->refresh();
        $accepted = false;

        while (! $this->pastDeadline($deadline) && ! $this->isPaused()) {
            $take = $max === null ? self::BATCH_SIZE : min(self::BATCH_SIZE, $max - $stats['claimed']);
            if ($take <= 0) {
                break;
            }

            $claim = $this->claim($take);
            if ($claim['ids'] === []) {
                break;
            }
            $stats['claimed'] += count($claim['ids']);

            $messages = Message::query()->whereIn('id', $claim['ids'])->orderBy('priority')->orderBy('id')->get();
            foreach ($messages as $message) {
                if ($this->pastDeadline($deadline) || $this->isPaused()) {
                    $this->handBack($message, $this->pausedUntil());
                    $stats['released']++;

                    continue;
                }
                $outcome = $this->process($message);
                $stats[$outcome]++;
                $accepted = $accepted || $outcome === self::RESULT_ACCEPTED;
            }
        }

        $this->guard->publish();
        if ($accepted) {
            SystemStatus::put('meta.last_ok', ['at' => now()->toIso8601String()]);
        }

        return $stats;
    }

    /**
     * Claims and sends one specific message right away (synchronous reply path, T-16). Returns the outcome
     * (RESULT_*), or null if the message is not claimable now (already sending, sent, or not due).
     */
    public function sendNow(Message $message): ?string
    {
        if ($this->isPaused()) {
            return null;
        }

        $token = (string) Str::ulid();
        $now = now();
        $claimed = DB::table('messages')
            ->where('id', $message->getKey())
            ->where('direction', 'out')
            ->whereIn('status', self::CLAIMABLE)
            ->where(fn ($q) => $q->whereNull('claimed_until')->orWhere('claimed_until', '<', $now->format('Y-m-d H:i:s')))
            ->update($this->claimValues($token)) === 1;

        if (! $claimed) {
            return null;
        }

        $fresh = Message::query()->findOrFail($message->getKey());
        $outcome = $this->process($fresh);
        $message->setRawAttributes($fresh->getAttributes(), true);

        return $outcome;
    }

    /**
     * Unknown-outcome housekeeping (ADR-006), run by wagw:run after the drain.
     *
     * @return array{lost: int, requeued: int, failed: int}
     */
    public function sweep(): array
    {
        $stats = ['lost' => 0, 'requeued' => 0, 'failed' => 0];
        $now = now();

        // 1. A 'sending' lease that expired: the process died mid-send, so the request may have reached Meta.
        Message::query()
            ->where('status', 'sending')
            ->whereNotNull('claimed_until')
            ->where('claimed_until', '<', $now->format('Y-m-d H:i:s'))
            ->orderBy('id')
            ->each(function (Message $message) use (&$stats, $now): void {
                if (MessageStatusMachine::transition($message, 'unknown', [
                    'next_attempt_at' => $now->copy()->addMinutes(self::UNKNOWN_WAIT_MINUTES),
                    'claim_token' => null,
                    'claimed_until' => null,
                    'error_code' => null,
                    'error_title' => 'The runner stopped during the send; outcome unknown',
                ])) {
                    $stats['lost']++;
                    $this->log('warning', $message, 'lease_lost');
                }
            });

        // 2. Unknown for 15 min without a status callback: requeue once, then give up (needs a human).
        Message::query()
            ->where('status', 'unknown')
            ->whereNotNull('next_attempt_at')
            ->where('next_attempt_at', '<=', $now->format('Y-m-d H:i:s'))
            ->orderBy('id')
            ->each(function (Message $message) use (&$stats, $now): void {
                if ($message->getAttribute('unknown_requeued_at') === null) {
                    if (MessageStatusMachine::transition($message, 'queued', [
                        'unknown_requeued_at' => $now,
                        'next_attempt_at' => $now,
                    ])) {
                        $stats['requeued']++;
                        $this->log('warning', $message, 'unknown_requeued');
                    }

                    return;
                }

                if (MessageStatusMachine::transition($message, 'failed', [
                    'next_attempt_at' => null,
                    'error_code' => null,
                    'error_title' => 'Outcome unknown twice and no status callback; check with the customer before retrying',
                ])) {
                    $stats['failed']++;
                    $this->log('warning', $message, 'unknown_failed');
                }
            });

        return $stats;
    }

    /** Manual retry of a failed message (dashboard, T-19 decides eligibility): back to queued, attempts reset. */
    public function requeueFailed(Message $message): bool
    {
        return MessageStatusMachine::transition($message, 'queued', [
            'attempts' => 0,
            'next_attempt_at' => now(),
            'failed_at' => null,
            'error_code' => null,
            'error_title' => null,
        ]);
    }

    public function pausedUntil(): ?Carbon
    {
        $value = SystemStatus::query()->find(self::PAUSE_KEY)?->value;
        $until = isset($value['until']) ? Carbon::parse($value['until']) : null;

        return $until !== null && $until->isFuture() ? $until : null;
    }

    public function isPaused(): bool
    {
        return $this->pausedUntil() !== null;
    }

    /** Seconds to wait after failed attempt number $attempt (1-based), with up to JITTER extra. */
    public static function backoffSeconds(int $attempt, ?float $jitter = null): int
    {
        $minutes = self::BACKOFF_MINUTES[max(1, min($attempt, self::MAX_ATTEMPTS))];
        $jitter ??= mt_rand(0, 1000) / 1000 * self::JITTER;

        return (int) round($minutes * 60 * (1 + max(0.0, min(self::JITTER, $jitter))));
    }

    // ---- one message -------------------------------------------------------------------------------------

    /** Sends one claimed ('sending') message and records the result. Returns RESULT_*. */
    private function process(Message $message): string
    {
        if ($message->claimed_until !== null && $message->claimed_until->lt(now()->addSeconds(self::LEASE_SAFETY_SECONDS))) {
            $this->handBack($message, null);

            return self::RESULT_RELEASED;
        }

        $conversation = Conversation::query()->with(['whatsappNumber', 'waContact'])->find($message->conversation_id);
        $phoneNumberId = $conversation?->whatsappNumber?->phone_number_id;
        $to = $conversation?->waContact?->wa_id;

        if ($conversation === null || $phoneNumberId === null || $to === null) {
            return $this->fail($message, null, 'No sender number or recipient for this conversation');
        }
        if ($conversation->opted_out_at !== null) {
            return $this->fail($message, null, 'The recipient opted out before the send');
        }
        if ($message->type !== 'template' && ! $this->windowOpen($conversation)) {
            // Free-form messages only inside the customer service window (§14), enforced here too.
            return $this->fail($message, null, 'window_closed: the customer service window is closed');
        }

        if ($this->guard->check($message, $conversation) === MessagingLimitGuard::DEFER) {
            $this->deferUncounted($message, $this->guard->deferUntil(), null, 'Held back by the messaging-limit guard');
            $this->log('info', $message, 'limit_guard_deferred', ['priority' => $message->priority] + $this->guard->usage());

            return self::RESULT_LIMITED;
        }

        try {
            $send = $this->buildSend($message, (string) $phoneNumberId, (string) $to);
        } catch (DocumentPending) {
            // ADR-015: the invoice PDF has not arrived from WHMCS yet; look again in a minute (attempt not counted).
            $this->deferUncounted($message, now()->addMinute(), null, 'Waiting for the invoice PDF from WHMCS');

            return self::RESULT_DEFERRED;
        } catch (InvalidArgumentException $e) {
            return $this->fail($message, null, $e->getMessage());
        }

        try {
            $result = $send();
        } catch (Throwable $e) {
            // Sends must not throw; if one does we cannot know whether Meta got the request.
            $result = SendResult::failed(new MetaError(ErrorClassifier::CLASS_UNKNOWN_OUTCOME, null,
                'Unexpected '.class_basename($e).' during the send'));
        }

        return $this->apply($message, $conversation, $result);
    }

    /** @return callable(): SendResult */
    private function buildSend(Message $message, string $phoneNumberId, string $to): callable
    {
        $uuid = (string) $message->uuid;

        if ($message->type === 'template') {
            $p = $message->template_params;
            if (! is_array($p) || ! is_string($p['name'] ?? null) || ! is_string($p['language'] ?? null)) {
                throw new InvalidArgumentException('Template parameters are missing on the message');
            }
            $components = is_array($p['components'] ?? null) ? $p['components'] : [];
            $name = $p['name'];
            $language = $p['language'];

            if (is_array($p['document'] ?? null)) {
                try {
                    [$name, $language, $components] = $this->withDocument($message, $p, $phoneNumberId);
                } catch (GatewayException $e) {
                    $error = $e->error;

                    return fn () => SendResult::failed($error); // upload failed: classified like a send failure
                }
            }

            return fn () => $this->gateway->sendTemplate($phoneNumberId, $to, $name, $language, $components, $uuid);
        }

        if ($message->type === 'text') {
            $body = (string) $message->body;
            if ($body === '') {
                throw new InvalidArgumentException('The message has no text');
            }

            return fn () => $this->gateway->sendText($phoneNumberId, $to, $body, $uuid);
        }

        if (in_array($message->type, ['image', 'document', 'audio', 'video', 'sticker'], true)) {
            $row = Media::query()->where('message_id', $message->getKey())->first(['meta_media_id', 'filename']);
            $mediaId = $row?->meta_media_id;
            $filename = $message->type === 'document' && is_string($row?->filename) && $row->filename !== '' ? $row->filename : null;
            if (! is_string($mediaId) || $mediaId === '') {
                throw new InvalidArgumentException('The media has not been uploaded');
            }
            $caption = in_array($message->type, ['image', 'document', 'video'], true) && $message->body !== null && $message->body !== ''
                ? (string) $message->body : null;

            return fn () => $this->gateway->sendMedia($phoneNumberId, $to, $message->type, $mediaId, $uuid, $caption, $filename);
        }

        throw new InvalidArgumentException("Messages of type '{$message->type}' cannot be sent");
    }

    private function apply(Message $message, Conversation $conversation, SendResult $result): string
    {
        if ($result->isAccepted()) {
            MessageStatusMachine::transition($message, 'accepted', [
                'wamid' => $result->wamid,
                'next_attempt_at' => null,
                'claim_token' => null,
                'claimed_until' => null,
                'error_code' => null,
                'error_title' => null,
            ]);
            $this->guard->record($message, $conversation);
            $this->log('info', $message, 'accepted');

            return self::RESULT_ACCEPTED;
        }

        $error = $result->error ?? new MetaError(ErrorClassifier::CLASS_TERMINAL, null, 'Send failed');

        switch ($error->class) {
            case ErrorClassifier::CLASS_UNKNOWN_OUTCOME:
                MessageStatusMachine::transition($message, 'unknown', [
                    'next_attempt_at' => now()->addMinutes(self::UNKNOWN_WAIT_MINUTES),
                    'claim_token' => null,
                    'claimed_until' => null,
                    'error_code' => $error->code,
                    'error_title' => $error->title,
                ]);
                $this->guard->record($message, $conversation); // it may have gone out
                $this->log('warning', $message, 'unknown_outcome', $error->toArray());

                return self::RESULT_UNKNOWN;

            case ErrorClassifier::CLASS_AUTH:
                $until = now()->addMinutes(self::AUTH_PAUSE_MINUTES);
                $this->deferUncounted($message, $until, $error->code, $error->title);
                $this->pause($until, $error);

                return self::RESULT_PAUSED;

            case ErrorClassifier::CLASS_MESSAGING_LIMIT:
                $this->deferUncounted($message, now()->addMinutes(self::LIMIT_ERROR_DEFER_MINUTES), $error->code, $error->title);
                SystemStatus::put('meta.messaging_limit_hit', ['at' => now()->toIso8601String(), 'code' => $error->code]);
                $this->log('warning', $message, 'messaging_limit_error', $error->toArray());

                return self::RESULT_LIMITED;

            case ErrorClassifier::CLASS_RETRYABLE:
                $attempts = (int) $message->attempts;
                if ($attempts >= self::MAX_ATTEMPTS) {
                    return $this->fail($message, $error->code, $error->title, $error);
                }
                $delay = max(self::backoffSeconds($attempts), (int) $error->retryAfterSeconds);
                MessageStatusMachine::transition($message, 'deferred', [
                    'next_attempt_at' => now()->addSeconds($delay),
                    'claim_token' => null,
                    'claimed_until' => null,
                    'error_code' => $error->code,
                    'error_title' => $error->title,
                ]);
                $this->log('info', $message, 'deferred', $error->toArray() + ['attempts' => $attempts, 'delay_s' => $delay]);

                return self::RESULT_DEFERRED;

            default:
                return $this->fail($message, $error->code, $error->title, $error);
        }
    }

    // ---- helpers -------------------------------------------------------------------------------------------

    /**
     * ADR-015: puts the invoice PDF in the template's DOCUMENT header. The PDF comes from the addon; while it
     * is missing the message waits (DocumentPending) up to wagw.documents.wait_minutes after it was planned,
     * then switches to the rendered text fallback, or fails when there is none.
     *
     * @param  array<string, mixed>  $p  template_params
     * @return array{0: string, 1: string, 2: list<array<string, mixed>>}
     *
     * @throws DocumentPending|GatewayException|InvalidArgumentException
     */
    private function withDocument(Message $message, array $p, string $phoneNumberId): array
    {
        $d = $p['document'];
        $doc = $this->documents->latest((int) ($d['installation_id'] ?? 0), (int) ($d['invoice_id'] ?? 0));
        $mediaId = $doc !== null ? $this->documents->mediaIdFor($doc, $phoneNumberId) : null;

        if ($mediaId === null) {
            $waitUntil = Carbon::parse($message->created_at)->addMinutes(max(0, (int) config('wagw.documents.wait_minutes', 10)));
            if (now()->lt($waitUntil)) {
                throw new DocumentPending;
            }
            $f = $p['fallback'] ?? null;
            if (! is_array($f) || ! is_string($f['name'] ?? null) || ! is_string($f['language'] ?? null)) {
                throw new InvalidArgumentException('The invoice PDF did not arrive from WHMCS and there is no approved text template to send instead');
            }
            $message->forceFill(['template_id' => $f['template_id'] ?? $message->template_id])->save();
            $this->log('info', $message, 'document_fallback', ['template' => $f['name']]);

            return [$f['name'], $f['language'], is_array($f['components'] ?? null) ? $f['components'] : []];
        }

        // Shape per Meta's send-template reference [VERIFY]: header parameter of type document with id + filename.
        $header = ['type' => 'header', 'parameters' => [['type' => 'document', 'document' => [
            'id' => $mediaId, 'filename' => (string) ($d['filename'] ?? 'Invoice.pdf'),
        ]]]];
        $components = array_values(array_filter((array) ($p['components'] ?? []), fn ($c) => ($c['type'] ?? null) !== 'header'));

        return [(string) $p['name'], (string) $p['language'], array_merge([$header], $components)];
    }

    /** @return array{token: string, ids: list<int>} */
    private function claim(int $limit): array
    {
        return Lease::claim('messages', self::CLAIMABLE, 'sending', $limit, self::LEASE_SECONDS,
            ['priority' => 'asc', 'id' => 'asc'],
            ['status_rank' => MessageStatusMachine::RANK['sending'], 'attempts' => DB::raw('attempts + 1'),
                'updated_at' => now()->format('Y-m-d H:i:s')]);
    }

    /** @return array<string, mixed> */
    private function claimValues(string $token): array
    {
        return [
            'claim_token' => $token,
            'claimed_until' => now()->addSeconds(self::LEASE_SECONDS)->format('Y-m-d H:i:s'),
            'status' => 'sending',
            'status_rank' => MessageStatusMachine::RANK['sending'],
            'attempts' => DB::raw('attempts + 1'),
            'updated_at' => now()->format('Y-m-d H:i:s'),
        ];
    }

    /** Back to the queue unsent: the claim's attempt is not counted. */
    private function handBack(Message $message, ?Carbon $until): void
    {
        MessageStatusMachine::transition($message, 'deferred', [
            'attempts' => max(0, (int) $message->attempts - 1),
            'next_attempt_at' => $until ?? now(),
            'claim_token' => null,
            'claimed_until' => null,
        ]);
    }

    private function deferUncounted(Message $message, Carbon $until, ?int $code, string $title): void
    {
        MessageStatusMachine::transition($message, 'deferred', [
            'attempts' => max(0, (int) $message->attempts - 1),
            'next_attempt_at' => $until,
            'claim_token' => null,
            'claimed_until' => null,
            'error_code' => $code,
            'error_title' => Str::limit($title, 250),
        ]);
    }

    private function fail(Message $message, ?int $code, string $title, ?MetaError $error = null): string
    {
        MessageStatusMachine::transition($message, 'failed', [
            'next_attempt_at' => null,
            'claim_token' => null,
            'claimed_until' => null,
            'error_code' => $code,
            'error_title' => Str::limit($title, 250),
        ]);
        $this->log('warning', $message, 'failed', $error?->toArray() ?? ['title' => Str::limit($title, 120)]);

        return self::RESULT_FAILED;
    }

    private function pause(Carbon $until, MetaError $error): void
    {
        SystemStatus::put(self::PAUSE_KEY, ['until' => $until->toIso8601String(), 'code' => $error->code, 'title' => $error->title]);
        SystemStatus::put(self::TOKEN_ERROR_KEY, ['at' => now()->toIso8601String(), 'code' => $error->code,
            'title' => $error->title, 'http_status' => $error->httpStatus]);
        // "Meta auth failure" alert (§9.3): T-21's AlertEvaluator reads meta.token_error; log it loudly now.
        Log::critical('wagw.outbound.paused', ['until' => $until->toIso8601String()] + $error->toArray());
    }

    private function windowOpen(Conversation $conversation): bool
    {
        $last = $conversation->last_inbound_at;

        return $last !== null && $last->gt(now()->subHours(self::WINDOW_HOURS));
    }

    private function pastDeadline(?float $deadline): bool
    {
        return $deadline !== null && microtime(true) >= $deadline;
    }

    /** Ids, uuid and classified errors only: never bodies, numbers or tokens (§14). */
    private function log(string $level, Message $message, string $event, array $context = []): void
    {
        Log::log($level, 'wagw.outbound.'.$event, ['message_id' => $message->getKey(), 'uuid' => $message->uuid,
            'attempts' => (int) $message->attempts] + $context);
    }
}
