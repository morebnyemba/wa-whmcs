<?php

namespace App\Http\Controllers\Settings;

use App\Domain\Admin\Admin;
use App\Domain\Integrations\Installation;
use App\Domain\Monitoring\HealthSnapshot;
use App\Domain\Settings\MetaSettings;
use App\Domain\WhatsApp\GatewayException;
use App\Domain\WhatsApp\MetaOnboarding;
use App\Domain\WhatsApp\NumberRegistry;
use App\Domain\WhatsApp\WhatsappNumber;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

/**
 * Settings > WhatsApp (ADR-013, super admins): Meta credentials stored encrypted, a connection test, a new
 * webhook verify token shown once, and registering the account's phone numbers. Secrets are write-only.
 */
class WhatsappController extends Controller
{
    public function index(MetaSettings $settings, NumberRegistry $numbers): Response
    {
        return $this->page($settings, $numbers);
    }

    public function update(Request $request, MetaSettings $settings): RedirectResponse
    {
        /** @var Admin $admin */
        $admin = $request->user();
        $changed = $settings->update($request->only(array_merge(
            array_keys(MetaSettings::FIELDS),
            array_map(fn ($f) => 'clear_'.$f, array_keys(MetaSettings::FIELDS)),
        )), $admin);

        return redirect()->route('settings.whatsapp')->with('status', $changed === []
            ? 'Nothing changed: empty fields keep their current value.'
            : 'Saved. The new values are in use now.');
    }

    public function verifyToken(Request $request, MetaSettings $settings, NumberRegistry $numbers): Response
    {
        /** @var Admin $admin */
        $admin = $request->user();

        return $this->page($settings, $numbers, revealedToken: $settings->generateVerifyToken($admin));
    }

    public function test(MetaSettings $settings, NumberRegistry $numbers): Response
    {
        return $this->page($settings, $numbers, test: $settings->testConnection($numbers));
    }

    /** Calls the public webhook URL the way Meta does, to catch firewalls and bot checks in front of the app. */
    public function webhookCheck(MetaSettings $settings, NumberRegistry $numbers, MetaOnboarding $onboarding): Response
    {
        return $this->page($settings, $numbers, extra: ['webhookCheck' => $onboarding->checkWebhook(route('webhooks.meta.verify'))]);
    }

    public function subscription(MetaSettings $settings, NumberRegistry $numbers, MetaOnboarding $onboarding): Response
    {
        return $this->page($settings, $numbers, extra: ['subscription' => $onboarding->subscription()]);
    }

    public function subscribe(Request $request, MetaSettings $settings, NumberRegistry $numbers, MetaOnboarding $onboarding): Response
    {
        /** @var Admin $admin */
        $admin = $request->user();
        $result = $onboarding->subscribe($admin);

        return $this->page($settings, $numbers, extra: ['subscription' => $result['ok'] ? $onboarding->subscription() : null, 'result' => $result]);
    }

    public function register(Request $request, WhatsappNumber $number, MetaSettings $settings, NumberRegistry $numbers, MetaOnboarding $onboarding): Response
    {
        /** @var Admin $admin */
        $admin = $request->user();
        // The PIN goes straight to Meta: it is not validated into the session, stored or logged.
        $pin = preg_replace('/\D/', '', (string) $request->input('pin', ''));

        return $this->page($settings, $numbers, extra: ['result' => $onboarding->register($number, $pin, $admin)]);
    }

    public function addNumber(Request $request, NumberRegistry $numbers): RedirectResponse
    {
        $data = $request->validate([
            'phone_number_id' => ['required', 'string', 'regex:/^\d{5,25}$/'],
            'installation' => ['nullable', 'integer'],
            'label' => ['nullable', 'string', 'max:120'],
        ]);
        try {
            $number = $numbers->register($data['phone_number_id'], isset($data['installation']) ? (int) $data['installation'] : null, $data['label'] ?? null);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['phone_number_id' => match ($e->getMessage()) {
                'installation_not_found' => 'That installation no longer exists.',
                'missing_waba' => 'Save the WhatsApp Business Account ID first.',
                default => 'That number is not on this WhatsApp Business Account.',
            }]);
        } catch (GatewayException $e) {
            return back()->withErrors(['phone_number_id' => 'Meta refused the request: '.$e->error->title.'.']);
        }

        return redirect()->route('settings.whatsapp')->with('status', ($number->wasRecentlyCreated ? 'Added ' : 'Updated ')
            .$number->display_phone_number.'. It can send now.');
    }

    /**
     * @param  array{ok: bool, message: string, numbers: list<array<string, mixed>>}|null  $test
     */
    private function page(MetaSettings $settings, NumberRegistry $numbers, ?string $revealedToken = null, ?array $test = null, array $extra = []): Response
    {
        return response()->view('settings.whatsapp', $extra + [
            'webhookCheck' => null,
            'subscription' => null,
            'result' => null,
            'lastWebhookAt' => HealthSnapshot::current()['webhooks']['last_received_at'] ?? null,
            'status' => $settings->status(),
            'registered' => $numbers->registered(),
            'installations' => Installation::query()->orderBy('id')->pluck('name', 'id'),
            'webhookUrl' => route('webhooks.meta.verify'),
            'revealedToken' => $revealedToken,
            'test' => $test,
        ])->header('Cache-Control', 'no-store');
    }
}
