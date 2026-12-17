<?php

namespace App\Logging;

use Illuminate\Log\Logger;

/**
 * Attaches RedactSensitiveData to every handler of a channel. Registered as `tap` in config/logging.php.
 */
class RedactingTap
{
    public function __invoke(Logger $logger): void
    {
        $logger->getLogger()->pushProcessor(new RedactSensitiveData);
    }
}
