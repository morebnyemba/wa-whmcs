<?php

namespace App\Domain\Webhooks;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Opportunistic inline processing after the 200 has been flushed (ADR-003, option 2).
 *
 * Symfony's Response::send() calls fastcgi_finish_request() (PHP-FPM) or litespeed_finish_request()
 * (LiteSpeed) before Laravel runs its terminating callbacks, so work scheduled here runs after Meta has its
 * answer. Without either function the client would wait for it, so nothing is scheduled and the cron runner
 * (wagw:run) picks the row up instead.
 *
 * The processor is App\Domain\Webhooks\WebhookProcessor (T-15), resolved from the container and called with
 * process(WebhookEvent); until that class exists, rows simply wait for the runner. Failures are logged and
 * swallowed: the row stays claimable and the runner retries it.
 */
class InlineAfterAck
{
    public const PROCESSOR = 'App\\Domain\\Webhooks\\WebhookProcessor';

    public function __construct(private readonly Application $app) {}

    public function available(): bool
    {
        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    }

    /** Schedules processing of the stored row after the response; returns whether it was scheduled. */
    public function schedule(int $webhookEventId): bool
    {
        if (! $this->available()) {
            return false;
        }

        $this->app->terminating(fn () => $this->run($webhookEventId));

        return true;
    }

    public function run(int $webhookEventId): void
    {
        try {
            $processor = $this->processor();
            $event = WebhookEvent::query()->find($webhookEventId);
            if ($processor === null || $event === null || $event->status !== 'received') {
                return;
            }
            $processor->process($event);
        } catch (Throwable $e) {
            // Only the exception class and origin: messages (e.g. SQL errors) can carry message bodies (§14).
            Log::warning('Inline webhook processing failed; the runner will retry.', [
                'webhook_event_id' => $webhookEventId,
                'exception' => $e::class,
                'at' => basename($e->getFile()).':'.$e->getLine(),
            ]);
        }
    }

    protected function processor(): ?object
    {
        return class_exists(self::PROCESSOR) ? $this->app->make(self::PROCESSOR) : null;
    }
}
