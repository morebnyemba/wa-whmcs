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

        $q = trim((string) $request->query('q', ''));
        $filters = [
            'filter' => in_array($request->query('filter'), Inbox::FILTERS, true) ? (string) $request->query('filter') : 'all',
            'installation' => $request->integer('installation') ?: null,
            'q' => mb_strlen($q) >= Inbox::SEARCH_MIN_LENGTH ? mb_substr($q, 0, Inbox::SEARCH_MAX_LENGTH) : '',
            'cursor' => is_string($request->query('cursor')) ? (string) $request->query('cursor') : null,
        ];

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
