<?php

namespace App\Http\Controllers\Api;

use App\Domain\Admin\ConversationPolicy;
use App\Domain\Conversations\Conversation;
use App\Domain\Integrations\HmacSigner;
use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyInstallationSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * GET /api/v1/status (connection test) and GET /api/v1/stats (unread and unmatched counts), §8.1, FR-3, FR-19.
 */
class StatusController extends Controller
{
    /** The addon page warns above this skew; requests are refused above HmacSigner::MAX_SKEW_SECONDS. */
    public const SKEW_WARN_SECONDS = 60;

    public function status(Request $request): JsonResponse
    {
        $installation = VerifyInstallationSignature::installation($request);
        $now = Carbon::now()->getTimestamp();
        $clientTime = (int) $request->headers->get(HmacSigner::HEADER_TIMESTAMP);
        $skew = $clientTime - $now;   // positive: the WHMCS clock is ahead of central

        return response()->json([
            'ok' => true,
            'api_version' => 'v1',
            'installation' => [
                'public_id' => $installation->public_id,
                'name' => $installation->name,
                'status' => $installation->status,
            ],
            'server_time' => $now,
            'server_time_iso' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'client_time' => $clientTime,
            'clock_skew_seconds' => $skew,
            'clock_skew_max_seconds' => HmacSigner::MAX_SKEW_SECONDS,
            'clock_skew_warning' => abs($skew) > self::SKEW_WARN_SECONDS,
        ]);
    }

    /**
     * unread_*: open (not archived) conversations of this installation, including cross-installation
     * threads on the shared number (installation_id NULL, match_status matched/ambiguous/manual, ADR-007)
     * that involve this installation; shared_unread_conversations reports those separately.
     * unmatched_*: open shared-number threads with match_status 'unmatched'. They belong to no installation,
     * so the count is the same for every installation.
     */
    public function stats(Request $request): JsonResponse
    {
        $installation = VerifyInstallationSignature::installation($request);

        $own = Conversation::query()
            ->where('installation_id', $installation->id)
            ->whereNull('archived_at')
            ->where('unread_count', '>', 0);

        // Cross-installation threads with unread messages are few; resolve involvement with the policy rule.
        $shared = Conversation::query()
            ->whereNull('installation_id')
            ->whereNull('archived_at')
            ->where('unread_count', '>', 0)
            ->where('match_status', '!=', 'unmatched')
            ->with('waContact')
            ->get()
            ->filter(fn (Conversation $c) => in_array((int) $installation->id, ConversationPolicy::involvedInstallationIds($c), true));

        $unmatched = Conversation::query()
            ->whereNull('installation_id')
            ->whereNull('archived_at')
            ->where('match_status', 'unmatched');

        return response()->json([
            'ok' => true,
            'unread_conversations' => (clone $own)->count() + $shared->count(),
            'unread_messages' => (int) (clone $own)->sum('unread_count') + (int) $shared->sum('unread_count'),
            'shared_unread_conversations' => $shared->count(),
            'unmatched_conversations' => (clone $unmatched)->count(),
            'unmatched_unread_conversations' => (clone $unmatched)->where('unread_count', '>', 0)->count(),
            'inbox_url' => url('/inbox'),
            'server_time' => Carbon::now()->getTimestamp(),
        ]);
    }
}
