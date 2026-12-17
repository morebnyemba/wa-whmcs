<?php

namespace App\Console\Commands;

use App\Domain\Events\EventProcessor;
use App\Domain\Monitoring\SystemStatus;
use App\Domain\Outbound\OutboundSender;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The cron-driven runner (ADR-003, §9.2). Scheduled every minute with withoutOverlapping(); on top of that a
 * global lock (GET_LOCK('wagw_runner', 0) on MySQL, a cache lock elsewhere) makes an overlapping run exit at
 * once. No new work starts after the time budget (45 s by default).
 *
 * Stages, in order: WHMCS events -> webhooks (T-15, when present) -> outbound -> unknown-outcome sweep.
 * runner.last_success is written when every stage succeeded; runner.last_error otherwise.
 */
class RunCommand extends Command
{
    public const LOCK_NAME = 'wagw_runner';

    /** T-15 adds this processor; the runner calls processBatch(deadline: float) on it once it exists. */
    public const WEBHOOK_PROCESSOR = 'App\\Domain\\Webhooks\\WebhookProcessor';

    protected $signature = 'wagw:run {--budget= : Seconds after which no new work starts (default wagw.runner.budget_seconds)}';

    protected $description = 'Process WHMCS events, webhooks and outbound messages within a time budget';

    private ?Lock $cacheLock = null;

    public function handle(EventProcessor $events, OutboundSender $sender): int
    {
        $start = microtime(true);
        $budget = (float) ($this->option('budget') ?: config('wagw.runner.budget_seconds', 45));
        $deadline = $start + max(1.0, $budget);

        if (! $this->acquireLock((int) ceil($budget) + 30)) {
            $this->line('Another runner is active; exiting.');

            return self::SUCCESS;
        }

        $stats = [];
        $errors = [];
        try {
            $this->stage('events', $stats, $errors, fn () => $this->drainEvents($events, $deadline));
            $this->stage('webhooks', $stats, $errors, fn () => $this->drainWebhooks($deadline));
            $this->stage('outbound', $stats, $errors, fn () => $sender->drain($deadline));
            $this->stage('sweep', $stats, $errors, fn () => $sender->sweep());
        } finally {
            $this->releaseLock();
        }

        $durationMs = (int) round((microtime(true) - $start) * 1000);
        if ($errors === []) {
            SystemStatus::put('runner.last_success', ['at' => now()->toIso8601String(), 'duration_ms' => $durationMs] + $stats);
        } else {
            SystemStatus::put('runner.last_error', ['at' => now()->toIso8601String(), 'duration_ms' => $durationMs, 'errors' => $errors]);
        }

        if ($this->output->isVerbose()) {
            foreach ($stats as $stage => $values) {
                $this->line($stage.': '.json_encode($values));
            }
        }
        foreach ($errors as $stage => $error) {
            $this->error("Stage {$stage} failed: {$error}");
        }

        return $errors === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $stats
     * @param  array<string, string>  $errors
     */
    private function stage(string $name, array &$stats, array &$errors, callable $work): void
    {
        try {
            $result = $work();
            if ($result !== null) {
                $stats[$name] = $result;
            }
        } catch (Throwable $e) {
            // Class and origin only: exception messages (SQL errors) can carry personal data (§14).
            $errors[$name] = $e::class.' at '.basename($e->getFile()).':'.$e->getLine();
            Log::error('wagw.runner.stage_failed', ['stage' => $name, 'error' => $errors[$name]]);
        }
    }

    /** @return array<string, int> */
    private function drainEvents(EventProcessor $events, float $deadline): array
    {
        $total = [];
        while (microtime(true) < $deadline) {
            $batch = $events->processBatch(deadline: $deadline);
            foreach ($batch as $key => $value) {
                $total[$key] = ($total[$key] ?? 0) + $value;
            }
            if ($batch['claimed'] < EventProcessor::BATCH_SIZE) {
                break;
            }
        }

        return $total;
    }

    private function drainWebhooks(float $deadline): ?array
    {
        if (! class_exists(self::WEBHOOK_PROCESSOR) || ! method_exists(self::WEBHOOK_PROCESSOR, 'processBatch')) {
            return null;
        }

        $result = app(self::WEBHOOK_PROCESSOR)->processBatch(deadline: $deadline);

        return is_array($result) ? $result : null;
    }

    private function acquireLock(int $seconds): bool
    {
        if (DB::connection()->getDriverName() === 'mysql' || DB::connection()->getDriverName() === 'mariadb') {
            return (int) (DB::selectOne('SELECT GET_LOCK(?, 0) AS l', [self::LOCK_NAME])->l ?? 0) === 1;
        }

        $this->cacheLock = Cache::lock(self::LOCK_NAME, $seconds);

        return $this->cacheLock->get();
    }

    private function releaseLock(): void
    {
        if ($this->cacheLock !== null) {
            $this->cacheLock->release();
            $this->cacheLock = null;

            return;
        }

        DB::selectOne('SELECT RELEASE_LOCK(?) AS r', [self::LOCK_NAME]);
    }
}
