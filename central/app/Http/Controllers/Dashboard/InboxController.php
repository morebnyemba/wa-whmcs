<?php

namespace App\Http\Controllers\Dashboard;

use App\Domain\Admin\Admin;
use App\Domain\Conversations\Inbox;
use App\Domain\Integrations\Installation;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * GET /inbox: the conversation list (FR-10, §9.4). Filters all / unread / read / unmatched / archived,
 * one installation, search by name, phone and content, keyset pagination (?cursor=). Scoped to the
 * admin's installations by Inbox (ConversationPolicy::scopeVisible); an installation the admin cannot
 * see gives 403.
 */
class InboxController extends Controller
{
    public function __invoke(Request $request, Inbox $inbox): View
    {
        /** @var Admin $admin */
        $admin = $request->user();

        $filters = Inbox::filtersFrom($request->query());

        try {
            $page = $inbox->page($admin, $filters);
        } catch (InvalidArgumentException) {
            abort(403);
        }

        return view('inbox', [
            'conversations' => $page['conversations'],
            'nextCursor' => $page['next_cursor'],
            'filters' => $filters,
            'inbox' => $inbox,
            'unreadTotal' => $inbox->unreadTotal($admin),
            'installations' => Installation::query()->whereIn('id', $admin->visibleInstallationIds())->orderBy('id')->pluck('name', 'id'),
            'pollCursor' => now()->format('Y-m-d H:i:s'),
        ]);
    }
}
