<?php

namespace App\Http\Controllers\Dashboard;

use App\Domain\Admin\Admin;
use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\Inbox;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * GET /dashboard/poll?since=&conversation=&after= (§9.4, ADR-010): changes since the cursor for the inbox
 * and, when a conversation is open, its new messages and status changes. The open conversation is
 * authorized through ConversationPolicy::view (403 otherwise).
 */
class PollController extends Controller
{
    public function __invoke(Request $request, Inbox $inbox): JsonResponse
    {
        /** @var Admin $admin */
        $admin = $request->user();
        $data = $request->validate([
            'since' => ['nullable', 'string', 'max:19'],
            'conversation' => ['nullable', 'integer', 'min:1'],
            'after' => ['nullable', 'integer', 'min:0'],
        ]);

        $conversation = null;
        if (! empty($data['conversation'])) {
            $conversation = Conversation::query()->findOrFail((int) $data['conversation']);
            Gate::authorize('view', $conversation);
        }

        return response()->json(
            $inbox->poll($admin, $data['since'] ?? null, $conversation, isset($data['after']) ? (int) $data['after'] : null),
        )->header('Cache-Control', 'no-store');
    }
}
