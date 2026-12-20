<?php

declare(strict_types=1);

namespace WHMCS\Module\Addon\Wagw\Documents;

use Throwable;

/**
 * Invoice PDFs for WhatsApp invoice notifications (ADR-015). Generated with WHMCS's own invoice PDF
 * function, pdfInvoice($invoiceId) from includes/invoicefunctions.php [VERIFY on the WHMCS version in use],
 * only in the cron dispatcher (never inside a hook, never on a page request).
 *
 * generate() returns the PDF bytes, or null when the function is missing, fails, prints instead of
 * returning, or returns something that is not a PDF within MAX_BYTES. It never throws and never logs
 * anything from the invoice.
 */
final class InvoicePdf
{
    /** Central accepts up to 3 MB of PDF (config wagw.documents.max_bytes). */
    public const MAX_BYTES = 3145728;

    /** Event types whose notification can attach the invoice PDF. */
    public const EVENT_TYPES = ['invoice.created', 'invoice.reminder', 'invoice.overdue', 'invoice.paid', 'payment.failed'];

    /** @var null|callable(int): mixed test seam; defaults to WHMCS's pdfInvoice() */
    private $generator;

    public function __construct(?callable $generator = null)
    {
        $this->generator = $generator;
    }

    public function available(): bool
    {
        return $this->generator !== null || self::loadWhmcsFunction();
    }

    public function generate(int $invoiceId): ?string
    {
        if ($invoiceId < 1 || !$this->available()) {
            return null;
        }

        $level = ob_get_level();
        ob_start(); // some WHMCS versions echo warnings from the PDF template; keep them out of the cron output
        try {
            $pdf = $this->generator !== null ? ($this->generator)($invoiceId) : \pdfInvoice($invoiceId);
        } catch (Throwable) {
            $pdf = null;
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        if (!is_string($pdf) || strlen($pdf) > self::MAX_BYTES || !str_starts_with($pdf, '%PDF-')) {
            return null;
        }

        return $pdf;
    }

    /**
     * Invoice id named by an outbox envelope (subject.invoice.id, or subject.payment.invoice_id), or null.
     *
     * @param array<string, mixed> $payload
     */
    public static function invoiceIdOf(array $payload): ?int
    {
        $id = $payload['subject']['invoice']['id'] ?? $payload['subject']['payment']['invoice_id'] ?? null;

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    /** @param array<string, mixed> $payload */
    public static function invoiceNumberOf(array $payload): ?string
    {
        $n = $payload['subject']['invoice']['number'] ?? null;

        return is_scalar($n) && trim((string) $n) !== '' ? substr(trim((string) $n), 0, 64) : null;
    }

    private static function loadWhmcsFunction(): bool
    {
        if (function_exists('pdfInvoice')) {
            return true;
        }
        $root = defined('ROOTDIR') ? (string) constant('ROOTDIR') : dirname(__DIR__, 5);
        $file = $root.'/includes/invoicefunctions.php';
        if (is_file($file)) {
            try {
                require_once $file;
            } catch (Throwable) {
                return false;
            }
        }

        return function_exists('pdfInvoice');
    }
}
