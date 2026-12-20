<?php

namespace App\Http\Controllers\Api;

use App\Domain\Documents\InvoiceDocuments;
use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyInstallationSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Throwable;

/**
 * POST /api/v1/documents (ADR-015): an invoice PDF from the WHMCS addon, signed like every /api/v1 call
 * (the signature is checked over the raw body before this runs).
 * Body: {"kind": "invoice_pdf", "invoice_id": 123, "invoice_number": "INV-123", "content_base64": "..."}.
 * Answers {"ok": true, "id": N, "duplicate": bool}. The content is never logged.
 */
class DocumentController extends Controller
{
    public function __invoke(Request $request, InvoiceDocuments $documents): JsonResponse
    {
        $installation = VerifyInstallationSignature::installation($request);

        $payload = $request->json()->all();
        $validator = Validator::make(is_array($payload) ? $payload : [], [
            'kind' => ['required', 'in:invoice_pdf'],
            'invoice_id' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'invoice_number' => ['nullable', 'string', 'max:64'],
            'content_base64' => ['required', 'string'],
        ]);
        if ($validator->fails()) {
            return VerifyInstallationSignature::error(422, 'validation_failed', $validator->errors()->first());
        }
        $data = $validator->validated();

        $pdf = base64_decode((string) $data['content_base64'], true);
        if ($pdf === false) {
            return VerifyInstallationSignature::error(422, 'validation_failed', 'content_base64 is not valid base64.');
        }

        try {
            $stored = $documents->store((int) $installation->id, (int) $data['invoice_id'], $data['invoice_number'] ?? null, $pdf);
        } catch (InvalidArgumentException $e) {
            return VerifyInstallationSignature::error(422, 'validation_failed', $e->getMessage());
        } catch (Throwable $e) {
            Log::error('wagw.documents.store_failed', ['installation_id' => $installation->id, 'error' => class_basename($e)]);

            return VerifyInstallationSignature::error(500, 'storage_failed', 'The document could not be stored.');
        }

        return response()->json(['ok' => true, 'id' => (int) $stored['document']->id, 'duplicate' => $stored['duplicate']]);
    }
}
