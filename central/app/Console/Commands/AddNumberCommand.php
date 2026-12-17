<?php

namespace App\Console\Commands;

use App\Domain\WhatsApp\GatewayException;
use App\Domain\WhatsApp\NumberRegistry;
use Illuminate\Console\Command;
use InvalidArgumentException;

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

    public function handle(NumberRegistry $registry): int
    {
        $waba = (string) ($this->option('waba') ?: config('wagw.meta.waba_id'));
        if ($waba === '') {
            $this->error('Set the WhatsApp Business Account ID in Settings > WhatsApp (or WAGW_META_WABA_ID in .env), or pass --waba=.');

            return self::FAILURE;
        }

        try {
            $remote = $registry->remote($waba);
        } catch (GatewayException $e) {
            $this->error('Meta refused the request: '.$e->error->class.': '.$e->error->title.'. Check the access token.');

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

        $installationId = $this->option('installation');
        try {
            $number = $registry->register($id, $installationId !== null ? (int) $installationId : null, $this->option('label') ?: null, $waba);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage() === 'installation_not_found'
                ? "No installation with id $installationId (see Settings > Installations)."
                : "Phone number ID $id is not on WABA $waba. Run without an ID to list the numbers.");

            return self::FAILURE;
        } catch (GatewayException $e) {
            $this->error('Meta refused the request: '.$e->error->class.': '.$e->error->title.'.');

            return self::FAILURE;
        }

        $this->info(sprintf('%s %s (%s), %s.', $number->wasRecentlyCreated ? 'Registered' : 'Updated',
            $number->display_phone_number, $number->label, $number->installation_id ? 'dedicated to installation '.$number->installation_id : 'shared by all installations'));

        return self::SUCCESS;
    }
}
