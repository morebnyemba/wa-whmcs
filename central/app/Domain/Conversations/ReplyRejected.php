<?php

namespace App\Domain\Conversations;

use RuntimeException;

/**
 * An admin reply the server refuses (§8.1 POST /conversations/{id}/messages). $errorCode is the stable
 * machine code (window_closed, opted_out, template_not_approved, template_not_supported, missing_param,
 * media_disabled, media_upload_failed, send_failed); $status is the HTTP status the controller returns.
 */
class ReplyRejected extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details  extra JSON fields (e.g. templates offered, the failed message row)
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }
}
