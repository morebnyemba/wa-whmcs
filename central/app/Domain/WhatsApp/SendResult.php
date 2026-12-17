<?php

namespace App\Domain\WhatsApp;

/**
 * Outcome of one send call. Sends never throw for Meta or network errors: the sender (T-13)
 * branches on accepted() / error->class. "accepted" means Meta returned a wamid, NOT delivered (§14).
 */
final class SendResult
{
    private function __construct(
        public readonly ?string $wamid,
        public readonly ?MetaError $error,
        public readonly ?string $messageStatus = null, // messages[0].message_status (accepted, held_for_quality_assessment, ...)
    ) {}

    public static function accepted(string $wamid, ?string $messageStatus = 'accepted'): self
    {
        return new self($wamid, null, $messageStatus);
    }

    public static function failed(MetaError $error): self
    {
        return new self(null, $error);
    }

    public function isAccepted(): bool
    {
        return $this->wamid !== null && $this->error === null;
    }

    /** ErrorClassifier::CLASS_* or "accepted". */
    public function outcome(): string
    {
        return $this->error?->class ?? 'accepted';
    }
}
