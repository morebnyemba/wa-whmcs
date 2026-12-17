<?php

namespace App\Domain\WhatsApp;

use App\Domain\Integrations\Installation;
use InvalidArgumentException;

/**
 * Lists the phone numbers on the WhatsApp Business Account and registers one for sending (whatsapp_numbers).
 * Shared by `php artisan wagw:number:add` and Settings > WhatsApp (ADR-013). The gateway is resolved per call,
 * so a token just changed in the dashboard is used straight away.
 */
class NumberRegistry
{
    /**
     * @return list<array<string, mixed>> Meta's phone_numbers entries (id, display_phone_number, verified_name, quality_rating)
     *
     * @throws GatewayException when Meta refuses the request
     * @throws InvalidArgumentException when no WABA ID is configured
     */
    public function remote(?string $waba = null): array
    {
        return array_values($this->gateway()->listPhoneNumbers($this->waba($waba)));
    }

    /**
     * Registers (or updates) a number from the account. $installationId null means shared by all installations.
     *
     * @throws InvalidArgumentException not_on_account | installation_not_found | missing WABA
     * @throws GatewayException
     */
    public function register(string $phoneNumberId, ?int $installationId = null, ?string $label = null, ?string $waba = null): WhatsappNumber
    {
        $waba = $this->waba($waba);
        $listed = collect($this->remote($waba))->first(fn ($n) => (string) ($n['id'] ?? '') === $phoneNumberId);
        if ($listed === null) {
            throw new InvalidArgumentException('not_on_account');
        }
        if ($installationId !== null && Installation::query()->find($installationId) === null) {
            throw new InvalidArgumentException('installation_not_found');
        }

        try {
            $info = $this->gateway()->phoneInfo($phoneNumberId) + $listed;
        } catch (GatewayException) {
            $info = $listed;
        }

        return WhatsappNumber::query()->updateOrCreate(['phone_number_id' => $phoneNumberId], [
            'display_phone_number' => (string) ($info['display_phone_number'] ?? $phoneNumberId),
            'waba_id' => $waba,
            'installation_id' => $installationId,
            'label' => (string) ($label ?: ($info['verified_name'] ?? 'WhatsApp number')),
            'quality_rating' => isset($info['quality_rating']) ? (string) $info['quality_rating'] : null,
            'status' => 'active',
        ]);
    }

    /** @return array<string, WhatsappNumber> registered numbers keyed by phone_number_id */
    public function registered(): array
    {
        return WhatsappNumber::query()->orderBy('id')->get()->keyBy('phone_number_id')->all();
    }

    private function waba(?string $waba): string
    {
        $waba = (string) ($waba ?: config('wagw.meta.waba_id'));
        if ($waba === '') {
            throw new InvalidArgumentException('missing_waba');
        }

        return $waba;
    }

    private function gateway(): WhatsAppGateway
    {
        return app(WhatsAppGateway::class);
    }
}
