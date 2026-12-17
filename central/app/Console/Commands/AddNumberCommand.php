<?php

namespace App\Console\Commands;

use App\Domain\Integrations\Installation;
use App\Domain\WhatsApp\GatewayException;
use App\Domain\WhatsApp\WhatsAppGateway;
use App\Domain\WhatsApp\WhatsappNumber;
use Illuminate\Console\Command;

/**
 * wagw:number:add - register a WhatsApp Cloud API phone number with the gateway (setup step, INSTALL.md step 6).
 * Without an ID it lists the numbers on the WABA. With an ID it checks the number at Meta (it must belong to the
 * WABA) and creates or updates the whatsapp_numbers row. A number with no --installation is the shared number
 * that serves every installation (ADR-007).
 */
class AddNumberCommand extends Command
{
    protected $signature = 'wagw:number:add
        {phone_number_id? : The Meta phone number ID (omit it to list the numbers on your WABA)}
        {--label= : Label shown in the dashboard (default: the verified business name)}
        {--installation= : Installation id for a number dedicated to one installation (omit for a shared number)}
        {--waba= : WhatsApp Business Account ID (default: WAGW_META_WABA_ID)}';

    protected $description = 'Register a WhatsApp phone number, or list the numbers on your WABA';

    public function handle(WhatsAppGateway $gateway): int
    {
        $waba = (string) ($this->option('waba') ?: config('wagw.meta.waba_id'));
        if ($waba === '') {
            $this->error('Set WAGW_META_WABA_ID in .env (then php artisan config:cache) or pass --waba=.');

            return self::FAILURE;
        }

        try {
            $remote = $gateway->listPhoneNumbers($waba);
        } catch (GatewayException $e) {
            $this->error('Meta refused the request: '.$e->error->class.': '.$e->error->title.'. Check WAGW_META_ACCESS_TOKEN.');

            return self::FAILURE;
        }

        $id = (string) ($this->argument('phone_number_id') ?? '');
        if ($id === '') {
            $this->table(['Phone number ID', 'Number', 'Verified name', 'Quality'], array_map(fn ($n) => [
                $n['id'] ?? '', $n['display_phone_number'] ?? '', $n['verified_name'] ?? '', $n['quality_rating'] ?? '',
            ], $remote));
            $this->line('Register one with: php artisan wagw:number:add <phone number ID>');

            return self::SUCCESS;
        }

        $listed = collect($remote)->first(fn ($n) => (string) ($n['id'] ?? '') === $id);
        if ($listed === null) {
            $this->error("Phone number ID $id is not on WABA $waba. Run without an ID to list the numbers.");

            return self::FAILURE;
        }

        $installationId = $this->option('installation');
        if ($installationId !== null && Installation::query()->find((int) $installationId) === null) {
            $this->error("No installation with id $installationId (see Settings > Installations).");

            return self::FAILURE;
        }

        try {
            $info = $gateway->phoneInfo($id) + $listed;
        } catch (GatewayException $e) {
            $info = $listed;
        }

        $number = WhatsappNumber::query()->updateOrCreate(['phone_number_id' => $id], [
            'display_phone_number' => (string) ($info['display_phone_number'] ?? $id),
            'waba_id' => $waba,
            'installation_id' => $installationId !== null ? (int) $installationId : null,
            'label' => (string) ($this->option('label') ?: ($info['verified_name'] ?? 'WhatsApp number')),
            'quality_rating' => isset($info['quality_rating']) ? (string) $info['quality_rating'] : null,
            'status' => 'active',
        ]);

        $this->info(sprintf('%s %s (%s), %s.', $number->wasRecentlyCreated ? 'Registered' : 'Updated',
            $number->display_phone_number, $number->label, $number->installation_id ? 'dedicated to installation '.$number->installation_id : 'shared by all installations'));

        return self::SUCCESS;
    }
}
