<?php

namespace App\Domain\Admin;

use App\Domain\Integrations\Installation;
use RuntimeException;

/**
 * Raised by SsoVerifier when a WHMCS SSO token is refused (ADR-009). The reason is a short code for the
 * audit log; it is never shown in detail to the browser.
 */
class SsoRejected extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly ?Installation $installation = null,
        public readonly ?int $whmcsAdminId = null,
        public readonly ?Admin $admin = null,
    ) {
        parent::__construct('SSO token rejected: '.$reason);
    }
}
