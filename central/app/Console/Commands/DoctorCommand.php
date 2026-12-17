<?php

namespace App\Console\Commands;

use App\Domain\Monitoring\SystemStatus;
use App\Domain\WhatsApp\GatewayException;
use App\Domain\WhatsApp\WhatsAppGateway;
use App\Domain\WhatsApp\WhatsappNumber;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Runtime self-check (§5.7, §9.3 runbooks): database, storage, Meta config, Meta token, every
 * registered phone number, and cron recency. Exit code 1 when any check FAILs. Never prints secrets.
 */
class DoctorCommand extends Command
{
    protected $signature = 'wagw:doctor';

    protected $description = 'Check database, storage, Meta token, phone numbers and cron recency';

    /** @var list<array{0: string, 1: string, 2: string}> */
    private array $rows = [];

    public function handle(WhatsAppGateway $gateway): int
    {
        $this->checkDatabase();
        $this->checkStorage();
        $configOk = $this->checkConfig();
        if ($configOk) {
            $this->checkMeta($gateway);
        }
        $this->checkCron();

        $this->table(['Check', 'Result', 'Detail'], $this->rows);

        $failed = count(array_filter($this->rows, fn ($r) => $r[1] === 'FAIL'));
        try {
            SystemStatus::put('doctor.last_run', ['at' => now()->toIso8601String(), 'failed' => $failed]);
        } catch (Throwable) {
            // database already reported as failing
        }

        if ($failed > 0) {
            $this->error("{$failed} check(s) failed.");

            return self::FAILURE;
        }
        $this->info('All checks passed.');

        return self::SUCCESS;
    }

    private function checkDatabase(): void
    {
        try {
            DB::select('select 1');
            $this->row('Database', 'OK', DB::connection()->getDriverName());
        } catch (Throwable $e) {
            $this->row('Database', 'FAIL', class_basename($e));
        }
    }

    private function checkStorage(): void
    {
        foreach (['storage/app' => storage_path('app'), 'storage/logs' => storage_path('logs')] as $label => $dir) {
            $this->row('Writable '.$label, is_dir($dir) && is_writable($dir) ? 'OK' : 'FAIL', '');
        }
    }

    private function checkConfig(): bool
    {
        $version = (string) config('wagw.meta.graph_version');
        $versionOk = (bool) preg_match('/^v\d+\.\d+$/', $version);
        $this->row('Graph API version', $versionOk ? 'OK' : 'FAIL', $version);

        $token = config('wagw.meta.access_token');
        $tokenSet = is_string($token) && $token !== '';
        $this->row('WAGW_META_ACCESS_TOKEN', $tokenSet ? 'OK' : 'FAIL', $tokenSet ? 'set' : 'missing');

        $waba = config('wagw.meta.waba_id');
        $wabaSet = is_string($waba) && $waba !== '';
        $this->row('WAGW_META_WABA_ID', $wabaSet ? 'OK' : 'FAIL', $wabaSet ? $waba : 'missing');

        foreach (['app_secret' => 'WAGW_META_APP_SECRET', 'verify_token' => 'WAGW_META_VERIFY_TOKEN'] as $key => $env) {
            $set = is_string(config("wagw.meta.{$key}")) && config("wagw.meta.{$key}") !== '';
            $this->row($env, $set ? 'OK' : 'WARN', $set ? 'set' : 'missing (webhooks will be rejected)');
        }

        return $versionOk && $tokenSet && $wabaSet;
    }

    private function checkMeta(WhatsAppGateway $gateway): void
    {
        $waba = (string) config('wagw.meta.waba_id');

        try {
            $remote = $gateway->listPhoneNumbers($waba);
            $this->row('Meta token', 'OK', count($remote).' number(s) on WABA');
            SystemStatus::put('meta.last_ok', ['at' => now()->toIso8601String(), 'source' => 'doctor']);
        } catch (GatewayException $e) {
            $this->row('Meta token', 'FAIL', $e->error->class.': '.$e->error->title);

            return;
        }

        $remoteIds = array_map(fn ($n) => (string) ($n['id'] ?? ''), $remote);
        $numbers = WhatsappNumber::query()->where('status', 'active')->get();
        if ($numbers->isEmpty()) {
            $this->row('Phone numbers', 'WARN', 'no active number registered in whatsapp_numbers');

            return;
        }

        foreach ($numbers as $number) {
            $label = 'Number '.$number->display_phone_number;
            try {
                $info = $gateway->phoneInfo($number->phone_number_id);
            } catch (GatewayException $e) {
                $this->row($label, 'FAIL', $e->error->class.': '.$e->error->title);

                continue;
            }
            if ($number->waba_id === $waba && ! in_array($number->phone_number_id, $remoteIds, true)) {
                $this->row($label, 'FAIL', 'not listed on WABA '.$waba);

                continue;
            }
            $quality = (string) ($info['quality_rating'] ?? 'unknown');
            $this->row($label, strtoupper($quality) === 'RED' ? 'WARN' : 'OK',
                trim(($info['verified_name'] ?? '').' quality '.$quality));
        }
    }

    private function checkCron(): void
    {
        $status = SystemStatus::query()->find('runner.last_success');
        if ($status === null) {
            $this->row('Cron runner', 'WARN', 'runner has not reported yet');

            return;
        }
        $age = (int) abs(now()->diffInSeconds($status->updated_at));
        $this->row('Cron runner', $age <= 600 ? 'OK' : 'WARN', "last success {$age}s ago");
    }

    private function row(string $check, string $result, string $detail): void
    {
        $this->rows[] = [$check, $result, $detail];
    }
}
