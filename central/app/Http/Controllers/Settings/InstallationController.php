<?php

namespace App\Http\Controllers\Settings;

use App\Domain\Integrations\Installation;
use App\Domain\Integrations\InstallationRegistry;
use App\Domain\Integrations\WhmcsApiClient;
use App\Domain\Integrations\WhmcsApiException;
use App\Domain\WhatsApp\WhatsappNumber;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * /settings/installations (super_admin, §8.1): installations, numbers, WHMCS API credentials and signing
 * secret rotation. New secrets are rendered once in the POST response itself (never flashed to the session
 * or stored in plain text) and the response is marked no-store.
 */
class InstallationController extends Controller
{
    public function index(): Response
    {
        return $this->page();
    }

    public function store(Request $request, InstallationRegistry $registry): Response
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'whmcs_base_url' => ['required', 'string', 'max:255', 'url:https'],
        ]);

        $created = $registry->create($data['name'], $data['whmcs_base_url'], $request->user());

        return $this->page([
            'installation' => $created['installation'],
            'signing_secret' => $created['signing_secret'],
            'sso_secret' => $created['sso_secret'],
        ]);
    }

    public function update(Request $request, Installation $installation, InstallationRegistry $registry): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'whmcs_base_url' => ['required', 'string', 'max:255', 'url:https'],
            'status' => ['required', Rule::in(['active', 'disabled'])],
            'whmcs_api_identifier' => ['nullable', 'string', 'max:255'],
            'whmcs_api_secret' => ['nullable', 'string', 'max:255'],
        ]);

        $registry->update($installation, $data, $request->user());

        return redirect()->route('settings.installations')->with('status', "Saved {$installation->name}.");
    }

    public function rotateSecret(Request $request, Installation $installation, InstallationRegistry $registry): Response
    {
        $secret = $registry->rotateSecret($installation, $request->user());

        return $this->page([
            'installation' => $installation->refresh(),
            'signing_secret' => $secret,
            'sso_secret' => null,
        ]);
    }

    /**
     * Deletes an installation (0.2.7). The admin must type its exact name. History stays (see
     * InstallationRegistry::delete).
     */
    public function destroy(Request $request, Installation $installation, InstallationRegistry $registry): RedirectResponse
    {
        $data = $request->validate(['confirm_name' => ['required', 'string', 'max:100']]);
        if (trim($data['confirm_name']) !== $installation->name) {
            return redirect()->route('settings.installations')
                ->withErrors(['confirm_name' => "Type the installation's name exactly ({$installation->name}) to delete it."]);
        }

        $name = $installation->name;
        $counts = $registry->delete($installation, $request->user());

        return redirect()->route('settings.installations')->with('status', sprintf(
            'Deleted %s. %d conversation%s kept and moved to Unassigned; %d unsent notification%s cancelled; %d client%s removed from the directory.',
            $name,
            $counts['conversations'], $counts['conversations'] === 1 ? '' : 's',
            $counts['cancelled'], $counts['cancelled'] === 1 ? '' : 's',
            $counts['clients'], $counts['clients'] === 1 ? '' : 's',
        ));
    }

    /** POST .../test-api: one GetClients call, to check the WHMCS API credentials and access (0.2.7). */
    public function testApi(Installation $installation, WhmcsApiClient $whmcs): RedirectResponse
    {
        try {
            $whmcs->call($installation, 'GetClients', ['limitstart' => 0, 'limitnum' => 1]);
        } catch (WhmcsApiException $e) {
            return redirect()->route('settings.installations')
                ->withErrors(['whmcs_api' => $installation->name.': '.WhmcsApiClient::explain($e->reason)]);
        }

        return redirect()->route('settings.installations')
            ->with('status', $installation->name.': the WHMCS API works. Contacts can be synced on demand.');
    }

    /**
     * @param  array{installation: Installation, signing_secret: string, sso_secret: ?string}|null  $revealed
     */
    private function page(?array $revealed = null): Response
    {
        return response()->view('settings.installations', [
            'installations' => Installation::query()->orderBy('id')->get(),
            'numbers' => WhatsappNumber::query()->with('installation')->orderBy('id')->get(),
            'revealed' => $revealed,
            'previousSecretHours' => InstallationRegistry::PREVIOUS_SECRET_TTL_HOURS,
        ])->header('Cache-Control', 'no-store, private');
    }
}
