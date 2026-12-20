<?php

namespace App\Domain\Settings;

use App\Domain\Admin\Admin;
use App\Domain\Audit\Audit;
use App\Domain\Monitoring\SystemStatus;
use App\Domain\WhatsApp\GatewayException;
use App\Domain\WhatsApp\NumberRegistry;
use App\Domain\WhatsApp\WhatsAppGateway;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Meta credentials edited in the dashboard (ADR-013). Values are encrypted with APP_KEY in app_settings and
 * copied over config('wagw.meta.*') at boot; .env stays the fallback. Secrets are write-only: status() says
 * whether a value is set and where it comes from, never what it is (§14). Changes are audited without values.
 */
class MetaSettings
{
    /** field => [label, secret, .env name, validation rules] */
    public const FIELDS = [
        'access_token' => ['Access token', true, 'WAGW_META_ACCESS_TOKEN', ['string', 'min:20', 'max:2048', 'regex:/^\S+$/']],
        'app_secret' => ['App secret', true, 'WAGW_META_APP_SECRET', ['string', 'min:16', 'max:128', 'regex:/^\S+$/']],
        'verify_token' => ['Webhook verify token', true, 'WAGW_META_VERIFY_TOKEN', ['string', 'min:16', 'max:128', 'regex:/^[A-Za-z0-9._~-]+$/']],
        'waba_id' => ['WhatsApp Business Account ID', false, 'WAGW_META_WABA_ID', ['string', 'regex:/^\d{5,25}$/']],
        // ADR-015: only needed to submit templates with a PDF header (Resumable Upload API).
        'app_id' => ['Meta app ID', false, 'WAGW_META_APP_ID', ['string', 'regex:/^\d{5,25}$/']],
    ];

    private const KEY_PREFIX = 'meta.';

    /**
     * Per application instance (keyed by spl_object_id, so test cases never share it): the .env values captured
     * before the dashboard values are applied, and the fields whose stored value could not be decrypted.
     *
     * @var array<int, array{env: array<string, mixed>, unreadable: array<string, string>}>
     */
    private static array $state = [];

    /**
     * Copies stored values over config('wagw.meta.*'). Called once per request from AppServiceProvider::boot.
     * Quietly does nothing before the migration has run (fresh install, tests before RefreshDatabase).
     */
    public static function applyToConfig(): void
    {
        $appId = spl_object_id(app());
        self::$state[$appId] ??= ['env' => array_combine(array_keys(self::FIELDS), array_map(fn ($f) => config('wagw.meta.'.$f), array_keys(self::FIELDS))), 'unreadable' => []];
        $env = self::$state[$appId]['env'];
        try {
            $rows = AppSetting::query()->whereIn('key', self::keys())->pluck('value', 'key');
        } catch (Throwable) {
            return;
        }
        $unreadable = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $cipher = $rows[self::KEY_PREFIX.$field] ?? null;
            if ($cipher === null) {
                config(['wagw.meta.'.$field => $env[$field]]);

                continue;
            }
            try {
                config(['wagw.meta.'.$field => Crypt::decryptString($cipher)]);
            } catch (DecryptException) {
                // APP_KEY changed: ignore the stored value (the .env fallback applies) and say so on the page.
                $unreadable[$field] = $field;
                config(['wagw.meta.'.$field => $env[$field]]);
                Log::warning('Stored Meta setting could not be decrypted; re-enter it in Settings > WhatsApp', ['field' => $field]);
            }
        }
        self::$state[$appId]['unreadable'] = $unreadable;
    }

    /**
     * What the settings page shows: whether each value is set and where it comes from. Never a secret.
     *
     * @return array<string, array{label: string, secret: bool, env: string, source: ?string, updated_at: ?Carbon, updated_by: ?string, value: ?string, unreadable: bool}>
     */
    public function status(): array
    {
        $rows = AppSetting::query()->with('updatedBy:id,name')->whereIn('key', self::keys())->get()->keyBy('key');
        $state = self::$state[spl_object_id(app())] ?? ['env' => [], 'unreadable' => []];
        $envValues = $state['env'];
        $unreadableFields = $state['unreadable'];
        $out = [];
        foreach (self::FIELDS as $field => [$label, $secret, $env]) {
            $row = $rows[self::KEY_PREFIX.$field] ?? null;
            $unreadable = isset($unreadableFields[$field]);
            $fromEnv = (string) (array_key_exists($field, $envValues) ? $envValues[$field] : config('wagw.meta.'.$field)) !== '';
            $source = $row !== null && ! $unreadable ? 'dashboard' : ($fromEnv ? 'env' : null);
            $out[$field] = [
                'label' => $label,
                'secret' => $secret,
                'env' => $env,
                'source' => $source,
                'updated_at' => $row?->updated_at,
                'updated_by' => $row?->updatedBy?->name,
                'value' => $secret || $source === null ? null : (string) config('wagw.meta.'.$field),
                'unreadable' => $unreadable,
            ];
        }

        return $out;
    }

    /**
     * Saves the fields that were filled in and removes the ones marked clear_<field> (falling back to .env).
     * Empty fields keep their current value. Returns the fields that changed.
     *
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    public function update(array $input, Admin $actor): array
    {
        $rules = [];
        foreach (self::FIELDS as $field => [, , , $fieldRules]) {
            $rules[$field] = array_merge(['nullable'], $fieldRules);
            $rules['clear_'.$field] = ['nullable', 'boolean'];
        }
        $data = Validator::make($input, $rules, [
            'access_token.regex' => 'The access token cannot contain spaces.',
            'app_secret.regex' => 'The app secret cannot contain spaces.',
            'verify_token.regex' => 'Use only letters, digits, dot, dash, underscore or tilde in the verify token.',
            'waba_id.regex' => 'The WhatsApp Business Account ID is a number (5 to 25 digits).',
            'app_id.regex' => 'The Meta app ID is a number (5 to 25 digits).',
        ])->validate();

        $changed = [];
        $cleared = [];
        DB::transaction(function () use ($data, $actor, &$changed, &$cleared) {
            foreach (array_keys(self::FIELDS) as $field) {
                if (! empty($data['clear_'.$field])) {
                    if (AppSetting::query()->whereKey(self::KEY_PREFIX.$field)->delete() > 0) {
                        $cleared[] = $field;
                    }

                    continue;
                }
                $value = trim((string) ($data[$field] ?? ''));
                if ($value !== '') {
                    $this->store($field, $value, $actor);
                    $changed[] = $field;
                }
            }
        });

        if ($changed !== [] || $cleared !== []) {
            Audit::record('meta_settings_updated', null, ['changed' => $changed, 'cleared' => $cleared], admin: $actor);
            $this->reload();
        }

        return array_merge($changed, $cleared);
    }

    /** A new random webhook verify token, stored and returned once so it can be pasted into Meta. */
    public function generateVerifyToken(Admin $actor): string
    {
        $token = bin2hex(random_bytes(24));
        $this->store('verify_token', $token, $actor);
        Audit::record('meta_settings_updated', null, ['changed' => ['verify_token'], 'generated' => true], admin: $actor);
        $this->reload();

        return $token;
    }

    /**
     * Checks the current token and WABA ID against Meta by listing the account's phone numbers.
     *
     * @return array{ok: bool, message: string, numbers: list<array<string, mixed>>}
     */
    public function testConnection(NumberRegistry $numbers): array
    {
        if ((string) config('wagw.meta.access_token') === '' || (string) config('wagw.meta.waba_id') === '') {
            return ['ok' => false, 'message' => 'Enter the access token and the WhatsApp Business Account ID first.', 'numbers' => []];
        }
        try {
            $list = $numbers->remote();
        } catch (GatewayException $e) {
            return ['ok' => false, 'message' => 'Meta refused the request: '.$e->error->title.' ('.$e->error->class.'). Check the access token and the account ID.', 'numbers' => []];
        }

        SystemStatus::put('meta.last_ok', ['at' => now()->toIso8601String(), 'source' => 'settings_test']);

        return ['ok' => true, 'message' => 'Connected to Meta. '.count($list).' phone '.(count($list) === 1 ? 'number' : 'numbers').' on this account.', 'numbers' => $list];
    }

    private function store(string $field, string $value, Admin $actor): void
    {
        AppSetting::query()->updateOrCreate(['key' => self::KEY_PREFIX.$field], [
            'value' => Crypt::encryptString($value),
            'updated_by_admin_id' => $actor->id,
        ]);
    }

    /** Applies the new values to this request too, and drops the gateway built with the old token. */
    private function reload(): void
    {
        self::applyToConfig();
        app()->forgetInstance(WhatsAppGateway::class);
    }

    /** @return list<string> */
    private static function keys(): array
    {
        return array_map(fn ($f) => self::KEY_PREFIX.$f, array_keys(self::FIELDS));
    }
}
