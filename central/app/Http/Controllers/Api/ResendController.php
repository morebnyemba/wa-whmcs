<?php

namespace App\Http\Controllers\Api;

use App\Domain\Events\EventHistory;
use App\Domain\Events\WhmcsEvent;
use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyInstallationSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * POST /api/v1/events/resend (0.2.12): the WHMCS addon's "Send on WhatsApp" button on a client's page.
 * Body: {"event_key": "..."}. Only events of the signing installation are found. Answers
 * {"ok": bool, "message": "..."}: queued, or the reason nothing could be sent.
 */
class ResendController extends Controller
{
    public function __invoke(Request $request, EventHistory $history): JsonResponse
    {
        $installation = VerifyInstallationSignature::installation($request);
        $payload = $request->json()->all();
        $validator = Validator::make(is_array($payload) ? $payload : [], ['event_key' => ['required', 'string', 'max:191']]);
        if ($validator->fails()) {
            return VerifyInstallationSignature::error(422, 'validation_failed', $validator->errors()->first());
        }

        $event = WhmcsEvent::query()->where('installation_id', $installation->id)
            ->where('event_key', (string) $validator->validated()['event_key'])->first();
        if ($event === null) {
            return response()->json(['ok' => false, 'message' => 'The dashboard has not received this event yet. Try again in a minute.'], 404);
        }

        $result = $history->send($event);

        return response()->json(['ok' => $result['ok'], 'message' => $result['message']], $result['ok'] ? 200 : 422);
    }
}
