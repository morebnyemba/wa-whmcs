<?php

namespace App\Http\Controllers\Dashboard;

use App\Domain\Admin\Admin;
use App\Domain\Contacts\ContactMatcher;
use App\Domain\Contacts\WhmcsClient;
use App\Domain\Conversations\Conversation;
use App\Domain\Integrations\Installation;
use App\Domain\Integrations\WhmcsApiException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * POST /conversations/{id}/link and GET /clients/search (§8.1, FR-9, ADR-007, ADR-008). JSON only; the
 * link dialog in the conversation view (T-18) calls these.
 *
 * Link body: {"action":"link","client_id":N} for a directory client, {"action":"link","installation_id":N,
 * "whmcs_client_id":N} for an External API result, or {"action":"unlink"}. The conversation must be
 * visible to the admin and the client must be in an installation the admin can see (ConversationPolicy::link).
 */
class ContactLinkController extends Controller
{
    public function link(Request $request, Conversation $conversation, ContactMatcher $matcher): JsonResponse
    {
        /** @var Admin $admin */
        $admin = $request->user();
        Gate::authorize('link', $conversation);

        $data = $request->validate([
            'action' => ['nullable', 'in:link,unlink'],
            'client_id' => ['nullable', 'integer', 'min:1'],
            'installation_id' => ['nullable', 'integer', 'min:1', 'required_with:whmcs_client_id'],
            'whmcs_client_id' => ['nullable', 'integer', 'min:1', 'max:4294967295', 'required_with:installation_id'],
        ]);

        if (($data['action'] ?? 'link') === 'unlink') {
            if (! $matcher->unlink($conversation, $admin)) {
                return self::error('not_linked', 'This conversation has no manual link.', 422);
            }

            return self::state($conversation);
        }

        if (! empty($data['client_id'])) {
            $client = WhmcsClient::query()->find($data['client_id']);
            if ($client === null) {
                return self::error('not_found', 'Client not found.', 404);
            }
            Gate::authorize('link', [$conversation, $client]);
            if (! $matcher->canLinkToInstallation($conversation, (int) $client->installation_id)) {
                return self::wrongInstallation();
            }
            $matcher->link($conversation, $client, $admin);

            return self::state($conversation);
        }

        if (empty($data['whmcs_client_id'])) {
            return self::error('validation_failed', 'Choose a client to link.', 422);
        }

        $installationId = (int) $data['installation_id'];
        if (! $admin->canSeeInstallation($installationId)) {
            return self::error('forbidden', 'This installation is not available to you.', 403);
        }
        $installation = Installation::query()->findOrFail($installationId);
        if (! $matcher->canLinkToInstallation($conversation, $installationId)) {
            return self::wrongInstallation();
        }

        try {
            $linked = $matcher->linkByWhmcsId($conversation, $installation, (int) $data['whmcs_client_id'], $admin);
        } catch (WhmcsApiException) {
            return self::error('whmcs_unavailable', 'WHMCS could not be reached. Try again later.', 502);
        }
        if ($linked === null) {
            return self::error('not_found', 'Client not found in WHMCS.', 404);
        }

        return self::state($conversation);
    }

    public function search(Request $request, ContactMatcher $matcher): JsonResponse
    {
        /** @var Admin $admin */
        $admin = $request->user();
        $data = $request->validate([
            'q' => ['required', 'string', 'min:'.ContactMatcher::SEARCH_MIN_LENGTH, 'max:'.ContactMatcher::SEARCH_MAX_LENGTH],
            'installation_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json($matcher->search(
            $admin,
            (string) $data['q'],
            isset($data['installation_id']) ? (int) $data['installation_id'] : null,
        ));
    }

    private static function state(Conversation $conversation): JsonResponse
    {
        $conversation->refresh();

        return response()->json(['conversation' => [
            'id' => (int) $conversation->id,
            'installation_id' => $conversation->installation_id === null ? null : (int) $conversation->installation_id,
            'whmcs_client_ref_id' => $conversation->whmcs_client_ref_id === null ? null : (int) $conversation->whmcs_client_ref_id,
            'match_status' => $conversation->match_status,
        ]]);
    }

    private static function wrongInstallation(): JsonResponse
    {
        return self::error('validation_failed', 'This conversation runs on another installation\'s number.', 422);
    }

    /** §8.4 error shape. */
    private static function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['error' => [
            'code' => $code, 'message' => $message, 'request_id' => (string) Str::ulid(),
        ]], $status);
    }
}
