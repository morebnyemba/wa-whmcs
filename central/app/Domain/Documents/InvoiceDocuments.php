<?php

namespace App\Domain\Documents;

use App\Domain\Conversations\ConversationService;
use App\Domain\WhatsApp\GatewayException;
use App\Domain\WhatsApp\WhatsAppGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Invoice PDFs for invoice notifications (ADR-015).
 *
 * - store(): the addon pushes a PDF (POST /api/v1/documents). Checked to be a PDF and within the size cap,
 *   written under {media root}/docs/YYYY/MM/ with a generated name, deduped by sha256 per invoice.
 * - latest(): the newest PDF of an invoice, which a notification attaches.
 * - mediaIdFor(): Meta's media id for that PDF, uploading it first when it has none or the id is near its
 *   30-day expiry. A network call: callers never hold a DB transaction around it.
 * - prune(): files and rows older than wagw.documents.keep_days (default 35); the PDFs hold personal data.
 * Never logs file content, invoice numbers or anything from the PDF.
 */
class InvoiceDocuments
{
    /** Meta media ids expire after 30 days; re-upload a little before that. */
    public const MEDIA_ID_DAYS = 25;

    public function __construct(private readonly WhatsAppGateway $gateway) {}

    public static function maxBytes(): int
    {
        return max(1024, (int) config('wagw.documents.max_bytes', 3145728));
    }

    /**
     * @return array{document: InvoiceDocument, duplicate: bool}
     *
     * @throws InvalidArgumentException when the content is not an acceptable PDF
     */
    public function store(int $installationId, int $invoiceId, ?string $invoiceNumber, string $pdf): array
    {
        if ($invoiceId < 1 || $invoiceId > 4294967295) {
            throw new InvalidArgumentException('invoice_id must be a positive integer.');
        }
        if (strlen($pdf) < 64 || ! str_starts_with($pdf, '%PDF-')) {
            throw new InvalidArgumentException('The document is not a PDF.');
        }
        if (strlen($pdf) > self::maxBytes()) {
            throw new InvalidArgumentException('The PDF is larger than '.intdiv(self::maxBytes(), 1048576).' MB.');
        }

        $sha = hash('sha256', $pdf);
        $existing = InvoiceDocument::query()->where('installation_id', $installationId)
            ->where('whmcs_invoice_id', $invoiceId)->where('sha256', $sha)->first();
        if ($existing !== null) {
            return ['document' => $existing, 'duplicate' => true];
        }

        $relative = 'docs/'.now()->format('Y/m').'/'.$installationId.'-'.$invoiceId.'-'.Str::lower((string) Str::ulid()).'.pdf';
        $path = ConversationService::mediaRoot().'/'.$relative;
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new \RuntimeException('Cannot create the documents directory.');
        }
        if (@file_put_contents($path, $pdf, LOCK_EX) !== strlen($pdf)) {
            @unlink($path);
            throw new \RuntimeException('Cannot write the document.');
        }

        $number = self::cleanNumber($invoiceNumber);
        $inserted = DB::table('invoice_documents')->insertOrIgnore([
            'installation_id' => $installationId, 'whmcs_invoice_id' => $invoiceId, 'invoice_number' => $number,
            'sha256' => $sha, 'file_size' => strlen($pdf), 'storage_path' => $relative,
            'created_at' => now()->format('Y-m-d H:i:s'),
        ]) === 1;
        if (! $inserted) {
            @unlink($path); // a concurrent push of the same PDF won
        }

        $doc = InvoiceDocument::query()->where('installation_id', $installationId)
            ->where('whmcs_invoice_id', $invoiceId)->where('sha256', $sha)->firstOrFail();

        return ['document' => $doc, 'duplicate' => ! $inserted];
    }

    public function latest(int $installationId, int $invoiceId): ?InvoiceDocument
    {
        return InvoiceDocument::query()->where('installation_id', $installationId)
            ->where('whmcs_invoice_id', $invoiceId)->orderByDesc('id')->first();
    }

    public static function filePath(InvoiceDocument $doc): ?string
    {
        $relative = (string) $doc->storage_path;
        if ($relative === '' || str_contains($relative, '..') || ! str_starts_with($relative, 'docs/')) {
            return null;
        }
        $path = ConversationService::mediaRoot().'/'.$relative;

        return is_file($path) ? $path : null;
    }

    /**
     * Meta media id for the document, uploading it when needed.
     *
     * @throws GatewayException when the upload fails
     */
    public function mediaIdFor(InvoiceDocument $doc, string $phoneNumberId): ?string
    {
        $fresh = $doc->meta_media_id !== null && $doc->meta_uploaded_at !== null
            && $doc->meta_uploaded_at->gt(now()->subDays(self::MEDIA_ID_DAYS));
        if ($fresh) {
            return (string) $doc->meta_media_id;
        }
        $path = self::filePath($doc);
        if ($path === null) {
            return null;
        }
        $id = $this->gateway->uploadMedia($phoneNumberId, $path, 'application/pdf');
        $doc->forceFill(['meta_media_id' => Str::limit($id, 64, ''), 'meta_uploaded_at' => now()])->save();

        return $id;
    }

    /** "Invoice-<number>.pdf" (number cleaned), else "Invoice-<id>.pdf". */
    public static function filename(?string $number, int $invoiceId): string
    {
        $clean = self::cleanNumber($number);

        return 'Invoice-'.($clean ?? (string) $invoiceId).'.pdf';
    }

    /** Deletes documents (files and rows) older than wagw.documents.keep_days. Returns the number removed. */
    public function prune(): int
    {
        $days = max(1, (int) config('wagw.documents.keep_days', 35));
        $removed = 0;
        InvoiceDocument::query()->where('created_at', '<', now()->subDays($days))->orderBy('id')
            ->chunkById(200, function ($docs) use (&$removed) {
                foreach ($docs as $doc) {
                    $path = self::filePath($doc);
                    if ($path !== null) {
                        @unlink($path);
                    }
                    $doc->delete();
                    $removed++;
                }
            });
        if ($removed > 0) {
            Log::info('wagw.documents.pruned', ['count' => $removed]);
        }

        return $removed;
    }

    /** Deletes every document of an installation (installation deletion). */
    public function forgetInstallation(int $installationId): int
    {
        $n = 0;
        foreach (InvoiceDocument::query()->where('installation_id', $installationId)->get() as $doc) {
            $path = self::filePath($doc);
            if ($path !== null) {
                @unlink($path);
            }
            $doc->delete();
            $n++;
        }

        return $n;
    }

    private static function cleanNumber(?string $number): ?string
    {
        $clean = preg_replace('/[^A-Za-z0-9._-]+/', '-', trim((string) $number)) ?? '';
        $clean = trim($clean, '-.');

        return $clean === '' ? null : substr($clean, 0, 64);
    }
}
