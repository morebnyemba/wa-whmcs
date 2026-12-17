<?php

namespace App\Domain\Webhooks;

use RuntimeException;

/**
 * A status webhook arrived for a message whose send has not finished yet. Nothing was recorded; the webhook
 * delivery is retried with the normal backoff (WebhookProcessor), by which time the sender (or the
 * unknown-outcome sweep) has settled the message.
 */
class StatusNotReadyException extends RuntimeException {}
