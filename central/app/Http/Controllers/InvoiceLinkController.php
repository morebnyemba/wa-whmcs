<?php

namespace App\Http\Controllers;

use App\Domain\Documents\InvoiceLink;
use App\Domain\Integrations\Installation;
use Illuminate\Http\RedirectResponse;

/**
 * GET /i/{token} (ADR-015): the "View invoice" button of invoice notifications. A valid signed token
 * redirects to the installation's own WHMCS invoice page (the customer signs in there); anything else is
 * a plain 404. No session, no cookies, nothing logged but the outcome.
 */
class InvoiceLinkController extends Controller
{
    public function __invoke(string $token): RedirectResponse
    {
        $parsed = InvoiceLink::parse($token);
        abort_if($parsed === null, 404);

        $installation = Installation::query()->find($parsed['installation_id']);
        abort_if($installation === null || ! $installation->isActive(), 404);

        $url = InvoiceLink::whmcsInvoiceUrl($installation, $parsed['invoice_id']);
        abort_if($url === null, 404);

        return redirect()->away($url, 302)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
