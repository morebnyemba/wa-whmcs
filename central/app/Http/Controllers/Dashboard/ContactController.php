<?php

namespace App\Http\Controllers\Dashboard;

use App\Domain\Admin\Admin;
use App\Domain\Contacts\ClientSync;
use App\Domain\Contacts\ContactDirectory;
use App\Domain\Contacts\WhmcsClient;
use App\Domain\Conversations\Inbox;
use App\Domain\Events\EventHistory;
use App\Domain\Integrations\CustomerPanel;
use App\Domain\Integrations\Installation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * /contacts (0.2.7): WHMCS clients and WhatsApp contacts, a client profile page, and "Sync now".
 * A client of an installation the admin cannot see is a 404 (its existence is not confirmed).
 */
class ContactController extends Controller
{
    public function index(Request $request, ContactDirectory $directory, Inbox $inbox): Response
    {
        /** @var Admin $admin */
        $admin = $request->user();
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'installation' => ['nullable', 'integer', 'min:1'],
            'filter' => ['nullable', 'in:'.implode(',', ContactDirectory::FILTERS)],
            'tab' => ['nullable', 'in:clients,whatsapp'],
        ]);
        $filters = [
            'q' => (string) ($data['q'] ?? ''),
            'installation' => isset($data['installation']) && $admin->canSeeInstallation((int) $data['installation']) ? (int) $data['installation'] : null,
            'filter' => $data['filter'] ?? 'all',
            'tab' => $data['tab'] ?? 'clients',
        ];

        return response()->view('contacts.index', [
            'filters' => $filters,
            'clients' => $filters['tab'] === 'clients' ? $directory->clients($admin, $filters) : null,
            'contacts' => $filters['tab'] === 'whatsapp' ? $directory->whatsapp($admin, $filters) : null,
            'installations' => Installation::query()->whereIn('id', $admin->visibleInstallationIds() ?: [0])->orderBy('name')->get(),
            'inbox' => $inbox,
            'unreadTotal' => $inbox->unreadTotal($admin),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function show(Request $request, WhmcsClient $client, CustomerPanel $panel, ContactDirectory $directory, Inbox $inbox, EventHistory $events): Response
    {
        /** @var Admin $admin */
        $admin = $request->user();
        abort_unless($admin->canSeeInstallation((int) $client->installation_id), 404);

        return response()->view('contacts.show', [
            'client' => $client,
            'profile' => $panel->forClient($client, $request->boolean('refresh')),
            'conversations' => $directory->conversationsOf($admin, $client),
            'events' => $events->forClient($admin, (int) $client->installation_id, (int) $client->whmcs_client_id),
            'inbox' => $inbox,
            'unreadTotal' => $inbox->unreadTotal($admin),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function sync(Request $request, WhmcsClient $client, ClientSync $sync): JsonResponse|RedirectResponse
    {
        /** @var Admin $admin */
        $admin = $request->user();
        abort_unless($admin->canSeeInstallation((int) $client->installation_id), 404);

        $result = $sync->sync($client, $admin);

        if ($request->expectsJson()) {
            return response()->json($result, $result['ok'] ? 200 : 422)->header('Cache-Control', 'no-store');
        }

        $back = redirect()->route('contacts.show', $client->id);

        return $result['ok'] ? $back->with('status', $result['message']) : $back->withErrors(['sync' => $result['message']]);
    }
}
