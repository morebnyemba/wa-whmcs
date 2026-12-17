<?php

namespace App\Http\Controllers\Webhook;

use App\Domain\Webhooks\InlineAfterAck;
use App\Domain\Webhooks\WebhookIntake;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Meta WhatsApp webhook (ARCHITECTURE.md §6.2, §8.1, ADR-003). GET is the subscription handshake; POST is
 * signature-checked by VerifyMetaSignature, persisted (deduplicated by payload hash), acknowledged with 200,
 * then processed inline after the response when the host supports finish-request.
 */
class MetaWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        // PHP turns "hub.mode" into "hub_mode" when parsing the query string; read both spellings.
        $mode = (string) ($request->query('hub_mode') ?? $request->query('hub.mode') ?? '');
        $token = (string) ($request->query('hub_verify_token') ?? $request->query('hub.verify_token') ?? '');
        $challenge = (string) ($request->query('hub_challenge') ?? $request->query('hub.challenge') ?? '');
        $expected = (string) config('wagw.meta.verify_token');

        if ($mode !== 'subscribe' || $expected === '' || ! hash_equals($expected, $token) || $challenge === '') {
            return response('Forbidden', 403, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        return response($challenge, 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function receive(Request $request, WebhookIntake $intake, InlineAfterAck $inline): JsonResponse
    {
        $raw = $request->getContent();
        $payload = json_decode($raw, true, 64);
        if (! is_array($payload)) {
            return response()->json(['error' => 'invalid_json'], 400);
        }

        $stored = $intake->store($raw, $payload);
        if ($stored['inserted']) {
            $inline->schedule($stored['id']);
        }

        return response()->json(['ok' => true]);
    }
}
