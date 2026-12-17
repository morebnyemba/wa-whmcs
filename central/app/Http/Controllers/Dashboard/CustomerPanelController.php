<?php

namespace App\Http\Controllers\Dashboard;

use App\Domain\Admin\Admin;
use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\Inbox;
use App\Domain\Integrations\CustomerPanel;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * GET /conversations/{id}/customer: customer information panel (FR-12). JSON for the conversation page's
 * script (Accept: application/json); a plain HTML page otherwise (works without JavaScript).
 * ?refresh=1 skips the 5 min cache. Authorized by ConversationPolicy 'view'.
 */
class CustomerPanelController extends Controller
{
    public function __invoke(Request $request, Conversation $conversation, CustomerPanel $panel): JsonResponse|Response
    {
        Gate::authorize('view', $conversation);
        /** @var Admin $admin */
        $admin = $request->user();

        $data = $panel->forConversation($conversation, $admin, $request->boolean('refresh'));

        if ($request->expectsJson()) {
            return response()->json($data)->header('Cache-Control', 'no-store, private');
        }

        $conversation->loadMissing(['waContact', 'client', 'installation']);

        return response()->view('customer', [
            'conversation' => $conversation,
            'title' => Inbox::displayName($conversation),
            'panel' => $data,
        ])->header('Cache-Control', 'no-store, private');
    }
}
