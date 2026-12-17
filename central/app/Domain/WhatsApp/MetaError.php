<?php

namespace App\Domain\WhatsApp;

/**
 * A classified Meta / transport failure (ARCHITECTURE.md §8.4). Built only by ErrorClassifier.
 * Never carries tokens or request bodies, so it is safe to log and to store on a message row.
 */
final class MetaError
{
    public function __construct(
        public readonly string $class,            // one of ErrorClassifier::CLASS_*
        public readonly ?int $code,               // Meta error code (null for transport errors)
        public readonly string $title,            // short human text, stored as messages.error_title
        public readonly ?int $httpStatus = null,
        public readonly ?int $subcode = null,
        public readonly ?string $details = null,  // error_data.details from Meta
        public readonly ?string $fbtraceId = null,
        public readonly ?int $retryAfterSeconds = null,
        public readonly ?string $transport = null, // null | before_write | after_write
    ) {}

    public function isRetryable(): bool
    {
        return $this->class === ErrorClassifier::CLASS_RETRYABLE;
    }

    public function isTerminal(): bool
    {
        return $this->class === ErrorClassifier::CLASS_TERMINAL;
    }

    public function isAuth(): bool
    {
        return $this->class === ErrorClassifier::CLASS_AUTH;
    }

    public function isUnknownOutcome(): bool
    {
        return $this->class === ErrorClassifier::CLASS_UNKNOWN_OUTCOME;
    }

    public function isMessagingLimit(): bool
    {
        return $this->class === ErrorClassifier::CLASS_MESSAGING_LIMIT;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'class' => $this->class,
            'code' => $this->code,
            'title' => $this->title,
            'http_status' => $this->httpStatus,
            'subcode' => $this->subcode,
            'details' => $this->details,
            'fbtrace_id' => $this->fbtraceId,
            'retry_after' => $this->retryAfterSeconds,
            'transport' => $this->transport,
        ], fn ($v) => $v !== null);
    }
}
