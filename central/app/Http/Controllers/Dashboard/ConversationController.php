<?php

namespace App\Http\Controllers\Dashboard;

use App\Domain\Admin\Admin;
use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\CustomerServiceWindow;
use App\Domain\Conversations\Inbox;
use App\Domain\Integrations\Installation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * GET /conversations/{id}: thread view with window state and delivery ticks (FR-11); opening it marks the
 * conversation read. POST /conversations/{id}/state: read / unread / archive / unarchive (FR-13).
 * Both are authorized by ConversationPolicy (view; archive for archive/unarchive).
 */
class ConversationController extends Controller
{
    public function show(Request $request, Conversation $conversation, Inbox $inbox): View
    {
        Gate::authorize('view', $conversation);
        /** @var Admin $admin */
        $admin = $request->user();

        if ($conversation->unread_count > 0 && ! $request->has('before')) {
            $inbox->setState($conversation, 'read', $admin);
        }
        $before = $request->integer('before') ?: null;
        $thread = $inbox->thread($admin, $conversation, $before);
        $conversation->loadMissing(['waContact', 'client', 'installation']);

        // The inbox list shown beside the chat on wide screens: first page, same filters as the list it came from.
        $filters = ['cursor' => null] + Inbox::filtersFrom($request->query());
        try {
            $list = $inbox->page($admin, $filters);
        } catch (InvalidArgumentException) {
            $filters = Inbox::filtersFrom([]);
            $list = $inbox->page($admin, $filters);
        }

        return view('conversation', [
            'conversations' => $list['conversations'],
            'nextCursor' => $list['next_cursor'],
            'filters' => $filters,
            'installations' => Installation::query()->whereIn('id', $admin->visibleInstallationIds())->orderBy('id')->pluck('name', 'id'),
            'conversation' => $conversation,
            'messages' => $thread['messages'],
            'olderCursor' => $thread['older_cursor'],
            'window' => CustomerServiceWindow::state($conversation),
            'inbox' => $inbox,
            'unreadTotal' => $inbox->unreadTotal($admin),
            'pollCursor' => now()->format('Y-m-d H:i:s'),
            'lastMessageId' => (int) ($before === null ? ($thread['messages']->last()->id ?? 0) : 0),
        ]);
    }

    public function state(Request $request, Conversation $conversation, Inbox $inbox): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['state' => ['required', 'string', 'in:'.implode(',', Inbox::STATES)]]);
        $state = (string) $data['state'];
        Gate::authorize(in_array($state, ['archive', 'unarchive'], true) ? 'archive' : 'view', $conversation);

        /** @var Admin $admin */
        $admin = $request->user();
        $changed = $inbox->setState($conversation, $state, $admin);

        if ($request->expectsJson()) {
            return response()->json(['changed' => $changed, 'conversation' => $inbox->conversationRow($conversation->load(['waContact', 'client', 'installation']), $request->user())]);
        }

        // After archiving, the thread leaves the inbox: go back to the list. Marking unread also returns there.
        if ($state === 'archive' || $state === 'unread') {
            return redirect()->route('inbox')->with('status', $state === 'archive' ? 'Conversation archived.' : 'Conversation marked unread.');
        }

        return redirect()->route('conversations.show', $conversation->id);
    }
}
