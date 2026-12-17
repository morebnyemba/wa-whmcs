<?php

namespace App\Http\Controllers\Api;

use App\Domain\Events\EventIngestor;
use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyInstallationSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * POST /api/v1/events (§8.1): up to 50 event envelopes from one installation, per-event results.
 *
 * 200 {"results":[{"event_key","result":"accepted|duplicate|rejected","reason"?}]} in request order.
 * 413 batch_too_large above 50 events; 422 validation_failed when "events" is missing, empty or not a list;
 * 503 ingest_failed (Retry-After) when storing failed unexpectedly: the addon retries the batch, and the
 * events already committed come back as "duplicate".
 */
class EventController extends Controller
{
    public const RETRY_AFTER_SECONDS = 60;

    public function __invoke(Request $request, EventIngestor $ingestor): JsonResponse
    {
        $installation = VerifyInstallationSignature::installation($request);

        $payload = json_decode($request->getContent(), true);
        if (! is_array($payload) || (array_is_list($payload) && $payload !== [])) {
            return VerifyInstallationSignature::error(422, 'validation_failed', 'The body must be a JSON object with an "events" array.');
        }
        $events = $payload['events'] ?? null;
        if (! is_array($events) || ! array_is_list($events) || $events === []) {
            return VerifyInstallationSignature::error(422, 'validation_failed', 'The "events" field must be a non-empty array.');
        }
        if (count($events) > EventIngestor::MAX_BATCH) {
            return VerifyInstallationSignature::error(413, 'batch_too_large', 'At most '.EventIngestor::MAX_BATCH.' events per request.', [
                'max_batch' => EventIngestor::MAX_BATCH,
            ]);
        }

        try {
            $results = $ingestor->ingest($installation, $events);
        } catch (Throwable $e) {
            // Never log $e->getMessage(): a QueryException message carries the SQL bindings, i.e. the
            // client snapshot (names, email, phone) from the payload (§14). Class + driver code only.
            Log::error('wagw.event.ingest_failed', [
                'installation_id' => $installation->id,
                'exception' => $e::class,
                'code' => (string) $e->getCode(),
            ]);

            return VerifyInstallationSignature::error(503, 'ingest_failed', 'Events could not be stored; retry the batch later.')
                ->header('Retry-After', (string) self::RETRY_AFTER_SECONDS);
        }

        return response()->json(['results' => $results]);
    }
}
