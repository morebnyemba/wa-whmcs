<?php

namespace App\Domain\WhatsApp;

use App\Domain\Admin\Admin;
use App\Domain\Audit\Audit;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Getting Meta to deliver (Settings > WhatsApp, "Register" steps):
 *  - subscribe this app to the WABA's webhooks (without it Meta sends no message webhooks, even with a verified URL);
 *  - register a number with the Cloud API using its 6-digit two-step PIN (never stored or logged);
 *  - self-test the public webhook URL the way Meta calls it, to catch hosting firewalls and bot checks.
 */
class MetaOnboarding
{
    /** The user agent Meta's webhook requests carry; bot filters often key on it. */
    public const META_USER_AGENT = 'facebookexternalua';

    /** @return array{ok: ?bool, subscribed: bool, apps: list<string>, message: string} */
    public function subscription(): array
    {
        $waba = (string) config('wagw.meta.waba_id');
        if ($waba === '' || (string) config('wagw.meta.access_token') === '') {
            return ['ok' => null, 'subscribed' => false, 'apps' => [], 'message' => 'Save the access token and the WhatsApp Business Account ID first.'];
        }
        try {
            $apps = $this->gateway()->subscribedApps($waba);
        } catch (GatewayException $e) {
            return ['ok' => false, 'subscribed' => false, 'apps' => [], 'message' => 'Meta refused the request: '.$e->error->title.'.'];
        }
        $names = array_values(array_filter(array_map(
            fn (array $a) => (string) ($a['whatsapp_business_api_data']['name'] ?? $a['name'] ?? $a['whatsapp_business_api_data']['id'] ?? $a['id'] ?? ''),
            $apps,
        )));

        return [
            'ok' => true,
            'subscribed' => $apps !== [],
            'apps' => $names,
            'message' => $apps === []
                ? 'No app is subscribed to this WhatsApp Business Account, so Meta sends no message webhooks. Subscribe it below.'
                : 'Subscribed: '.($names === [] ? count($apps).' app(s)' : implode(', ', $names)).'.',
        ];
    }

    /** @return array{ok: bool, message: string} */
    public function subscribe(Admin $actor): array
    {
        $waba = (string) config('wagw.meta.waba_id');
        if ($waba === '' || (string) config('wagw.meta.access_token') === '') {
            return ['ok' => false, 'message' => 'Save the access token and the WhatsApp Business Account ID first.'];
        }
        try {
            $this->gateway()->subscribeApp($waba);
        } catch (GatewayException $e) {
            return ['ok' => false, 'message' => 'Meta refused the subscription: '.$e->error->title.'. The token needs whatsapp_business_management on this account.'];
        }
        Audit::record('meta_app_subscribed', null, ['waba_id' => $waba], admin: $actor);

        return ['ok' => true, 'message' => 'This app is now subscribed to the account. Meta will send message and status webhooks to the callback URL.'];
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function register(WhatsappNumber $number, string $pin, Admin $actor): array
    {
        if (! preg_match('/^\d{6}$/', $pin)) {
            return ['ok' => false, 'message' => 'The PIN is 6 digits.'];
        }
        try {
            $this->gateway()->registerNumber((string) $number->phone_number_id, $pin);
        } catch (GatewayException $e) {
            $hint = $e->error->code === 133016
                ? ' Meta allows 10 registration attempts per 72 hours; wait before trying again.'
                : ' If the number already has two-step verification, use that PIN (change it in WhatsApp Manager if forgotten).';

            return ['ok' => false, 'message' => 'Meta refused the registration: '.$e->error->title.'.'.$hint];
        }
        Audit::record('meta_number_registered', $number, ['phone_number_id' => $number->phone_number_id], admin: $actor);

        return ['ok' => true, 'message' => $number->display_phone_number.' is registered with the Cloud API. Keep the PIN: it is now the number\'s two-step verification PIN.'];
    }

    /**
     * Calls the public webhook URL as Meta does (verification GET with the saved token, and an unsigned POST),
     * so problems in front of the app (firewalls, bot checks, wrong document root) show up here.
     *
     * @return array{ok: bool, checks: list<array{ok: bool, label: string, detail: string}>, blocked: bool}
     */
    public function checkWebhook(string $url): array
    {
        $token = (string) config('wagw.meta.verify_token');
        $challenge = (string) random_int(100000000, 999999999);
        $checks = [];
        $blocked = false;

        if ($token === '') {
            $checks[] = ['ok' => false, 'label' => 'Verification request', 'detail' => 'No verify token is set yet: generate one first.'];
        } else {
            [$status, $body, $error] = $this->fetch('get', $url.'?'.http_build_query(['hub.mode' => 'subscribe', 'hub.verify_token' => $token, 'hub.challenge' => $challenge]));
            $ok = $status === 200 && trim($body) === $challenge;
            $blocked = $blocked || $this->looksBlocked($status, $body, expectJson: false);
            $checks[] = ['ok' => $ok, 'label' => 'Verification request (what Meta sends when you click Verify and save)', 'detail' => $ok
                ? 'The app answered with the challenge, as Meta expects.'
                : ($error ?? $this->describe($status, $body))];
        }

        // An unsigned POST must reach the app and be refused by it (401 JSON), not by something in front of it.
        [$status, $body, $error] = $this->fetch('post', $url);
        $ok = $status === 401 && str_contains($body, '{');
        $blocked = $blocked || $this->looksBlocked($status, $body, expectJson: true);
        $checks[] = ['ok' => $ok, 'label' => 'Message delivery (what Meta sends for each message)', 'detail' => $ok
            ? 'The app received it and rejected the missing signature, as it should.'
            : ($error ?? $this->describe($status, $body))];

        // The WHMCS addon's calls (events, heartbeat) go to /api/v1 on the same host and can be intercepted the same way.
        [$status, $body, $error] = $this->fetch('get', url('/api/v1/status'), 'wagw-whmcs-addon/check');
        $ok = $status === 401 && str_contains($body, '{');
        $blocked = $blocked || $this->looksBlocked($status, $body, expectJson: true);
        $checks[] = ['ok' => $ok, 'label' => 'WHMCS addon calls (events and heartbeat, /api/v1)', 'detail' => $ok
            ? 'The app received it and asked for the addon\'s signature, as it should.'
            : ($error ?? $this->describe($status, $body))];

        return ['ok' => collect($checks)->every(fn ($c) => $c['ok']), 'checks' => $checks, 'blocked' => $blocked];
    }

    /** @return array{0: ?int, 1: string, 2: ?string} status, body (first 4 KB), transport error */
    private function fetch(string $method, string $url, string $userAgent = self::META_USER_AGENT): array
    {
        try {
            $request = Http::withUserAgent($userAgent)->accept('*/*')->connectTimeout(5)->timeout(10)->withoutRedirecting();
            $response = $method === 'get'
                ? $request->get($url)
                : $request->withBody('{"object":"whatsapp_business_account","entry":[]}', 'application/json')->post($url);

            return [$response->status(), Str::limit($response->body(), 4096, ''), null];
        } catch (ConnectionException $e) {
            return [null, '', 'The server could not reach its own webhook URL ('.Str::limit($e->getMessage(), 120).'). Check DNS and https for the subdomain.'];
        } catch (Throwable $e) {
            return [null, '', 'The request failed: '.class_basename($e).'.'];
        }
    }

    private function looksBlocked(?int $status, string $body, bool $expectJson): bool
    {
        if ($status === null) {
            return false;
        }
        $html = stripos($body, '<html') !== false || stripos($body, '<!doctype') !== false;

        return $html || ($status === 403 && ! str_contains($body, '{')) || ($expectJson && $status === 200);
    }

    private function describe(?int $status, string $body): string
    {
        $html = stripos($body, '<html') !== false || stripos($body, '<!doctype') !== false;
        if ($html && preg_match('/<title>(.*?)<\/title>/is', $body, $m)) {
            return 'Got HTTP '.$status.' with a web page titled “'.Str::limit(trim(strip_tags($m[1])), 60).'” instead of the app\'s answer: something in front of the app intercepted the request.';
        }
        if ($status === 403) {
            return 'Got HTTP 403 from something other than the app (a firewall or bot filter refusing Meta\'s user agent).';
        }

        return 'Got HTTP '.($status ?? 0).' instead of the expected answer.';
    }

    private function gateway(): WhatsAppGateway
    {
        return app(WhatsAppGateway::class);
    }
}
