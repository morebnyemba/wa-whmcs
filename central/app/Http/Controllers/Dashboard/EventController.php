<?php

namespace App\Http\Controllers\Dashboard;

use App\Domain\Admin\Admin;
use App\Domain\Events\EventHistory;
use App\Domain\Events\WhmcsEvent;
use App\Domain\Integrations\Installation;
use App\Domain\Notifications\NotificationRule;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * GET /notifications/events: every WHMCS event and what happened to it. POST /events/{id}/send: Send now
 * or Resend (0.2.12). An event of an installation the admin cannot see is a 404.
 */
class EventController extends Controller
{
    public const OUTCOMES = ['all', 'sent', 'not_sent'];

    public function index(Request $request, EventHistory $history): View
    {
        /** @var Admin $admin */
        $admin = $request->user();
        $data = $request->validate([
            'installation' => ['nullable', 'integer', 'min:1'],
            'outcome' => ['nullable', 'in:'.implode(',', self::OUTCOMES)],
            'type' => ['nullable', 'in:'.implode(',', NotificationRule::notifiableEventTypes())],
        ]);
        $filters = [
            'installation' => isset($data['installation']) && $admin->canSeeInstallation((int) $data['installation']) ? (int) $data['installation'] : null,
            'outcome' => $data['outcome'] ?? 'all',
            'type' => $data['type'] ?? null,
        ];

        return view('notifications-events', [
            'events' => $history->paginate($admin, $filters),
            'filters' => $filters,
            'installations' => Installation::query()->whereIn('id', $admin->visibleInstallationIds() ?: [0])->orderBy('id')->pluck('name', 'id'),
            'types' => NotificationRule::notifiableEventTypes(),
        ]);
    }

    public function send(Request $request, WhmcsEvent $event, EventHistory $history): RedirectResponse|JsonResponse
    {
        /** @var Admin $admin */
        $admin = $request->user();
        abort_unless($admin->canSeeInstallation((int) $event->installation_id), 404);

        $result = $history->send($event, $admin);
        if ($request->expectsJson()) {
            return response()->json($result, $result['ok'] ? 200 : 422);
        }
        $back = back(fallback: route('notifications.events'));

        return $result['ok'] ? $back->with('status', $result['message']) : $back->withErrors(['send' => $result['message']]);
    }
}
