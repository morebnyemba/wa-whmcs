<?php

namespace App\Http\Controllers\Dashboard;

use App\Domain\Admin\Admin;
use App\Domain\Conversations\Message;
use App\Domain\Integrations\Installation;
use App\Domain\Monitoring\NotificationHistory;
use App\Domain\Templates\MessageTemplate;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * GET /notifications: notification history and failures; POST /notifications/{id}/retry: manual requeue of
 * eligible rows only (§8.1). Both are scoped to the admin's installations (403 outside them).
 */
class NotificationController extends Controller
{
    public const REASONS = [
        'not_outbound' => 'Only outbound messages can be retried.',
        'status_not_retryable' => 'Only deferred messages, or failed ones with a retryable Meta error, can be retried.',
        'error_not_retryable' => 'This failure is permanent (terminal or unknown error); fix the cause instead of retrying.',
        'opted_out' => 'The customer has opted out.',
        'template_not_approved' => 'The template is no longer approved.',
        'status_changed' => 'The message changed status in the meantime; reload the page.',
    ];

    public function index(Request $request, NotificationHistory $history): View
    {
        /** @var Admin $admin */
        $admin = $request->user();
        $filters = [
            'status' => $request->query('status'),
            'kind' => $request->query('kind', 'notification'),
            'installation' => $request->integer('installation') ?: null,
        ];
        // Same rule as the inbox (T-23): filtering on an installation the admin cannot see is a 403, not an empty page.
        abort_if($filters['installation'] !== null && ! $admin->canSeeInstallation($filters['installation']), 403);
        $messages = $history->paginate($admin, $filters);

        return view('notifications', [
            'messages' => $messages,
            'filters' => $filters,
            'statuses' => NotificationHistory::STATUSES,
            'installations' => Installation::query()->whereIn('id', $admin->visibleInstallationIds())->orderBy('id')->pluck('name', 'id'),
            'templates' => MessageTemplate::query()->whereIn('id', collect($messages->items())->pluck('template_id')->filter()->unique())
                ->pluck('name', 'id'),
            'retryable' => collect($messages->items())->mapWithKeys(fn (Message $m) => [$m->id => $history->retryBlockReason($m) === null]),
        ]);
    }

    public function retry(Request $request, Message $message, NotificationHistory $history): RedirectResponse
    {
        /** @var Admin $admin */
        $admin = $request->user();
        abort_unless($history->canView($admin, $message), 403);

        $reason = $history->retry($admin, $message);
        if ($reason !== null) {
            return back(fallback: route('notifications'))->withErrors(['retry' => self::REASONS[$reason] ?? 'This message cannot be retried.']);
        }

        return back(fallback: route('notifications'))->with('status', "Message #{$message->id} was requeued.");
    }
}
