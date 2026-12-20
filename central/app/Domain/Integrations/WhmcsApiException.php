<?php

namespace App\Domain\Integrations;

use RuntimeException;

/**
 * A WHMCS External API failure with a fixed, secret-free reason: not_configured, unreachable, http_NNN,
 * invalid_response, blocked, auth_failed, ip_not_allowed, permission_denied, api_error or request_failed. WHMCS's own error text is never kept.
 */
class WhmcsApiException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('WHMCS API: '.$reason);
    }
}
