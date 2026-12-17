<?php

namespace App\Http\Controllers\Settings;

use App\Domain\Integrations\Installation;
use App\Domain\Integrations\InstallationRegistry;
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
