<?php

namespace App\Domain\WhatsApp;

use RuntimeException;

/** Thrown by non-send gateway calls (templates, phone info, media). Carries the classified error. */
class GatewayException extends RuntimeException
{
    public function __construct(public readonly MetaError $error, ?\Throwable $previous = null)
    {
        parent::__construct(
            sprintf('Meta %s error%s: %s', $error->class, $error->code !== null ? ' '.$error->code : '', $error->title),
            0,
            $previous,
        );
    }
}
