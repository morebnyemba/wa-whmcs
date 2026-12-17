<?php

namespace App\Http\Controllers\Api;

use App\Domain\Integrations\InstallationRegistry;
use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyInstallationSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * POST /api/v1/heartbeat (§8.1): liveness, addon version and outbox backlog from one installation.
 * Body: {"addon_version": "1.0.0", "outbox_backlog": 12}; unknown keys are ignored.
 */
class HeartbeatController extends Controller
{
    public function __invoke(Request $request, InstallationRegistry $registry): JsonResponse
    {
        $installation = VerifyInstallationSignature::installation($request);

        $payload = $request->json()->all();
        $validator = Validator::make(is_array($payload) ? $payload : [], [
            'addon_version' => ['nullable', 'string', 'max:20'],
            'outbox_backlog' => ['nullable', 'integer', 'min:0', 'max:4294967295'],
        ]);
        if ($validator->fails()) {
            return VerifyInstallationSignature::error(422, 'validation_failed', $validator->errors()->first());
        }
        $data = $validator->validated();

        $registry->recordHeartbeat(
            $installation,
            $data['addon_version'] ?? null,
            isset($data['outbox_backlog']) ? (int) $data['outbox_backlog'] : null,
        );

        return response()->json([
            'ok' => true,
            'server_time' => Carbon::now()->getTimestamp(),
        ]);
    }
}
