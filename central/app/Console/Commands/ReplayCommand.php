<?php

namespace App\Console\Commands;

use App\Domain\Monitoring\SystemStatus;
use App\Domain\Operations\EventReplayer;
use App\Domain\Operations\RunnerLock;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Post-restore replay (§10.6): `wagw:replay --from="2026-12-16 02:30:00"`. Skips events whose messages Meta
 * already accepted (proved by status webhooks received since --from) and re-opens failed/dead events.
 * Takes the runner lock; refuses to run while `wagw:run` is active.
 */
class ReplayCommand extends Command
{
    public const STATUS_KEY = 'replay.last_run';

    protected $signature = 'wagw:replay
        {--from= : Dump time (app timezone), e.g. "2026-12-16 02:30:00"}
        {--dry-run : Report what would change without writing}';

    protected $description = 'After a restore, re-process WHMCS events since the dump, skipping ones already accepted by Meta';

    public function handle(EventReplayer $replayer, RunnerLock $lock): int
    {
        $raw = (string) $this->option('from');
        try {
            $from = $raw !== '' ? Carbon::parse($raw) : null;
        } catch (Throwable) {
            $from = null;
        }
        if ($from === null) {
            $this->error('--from is required and must be a date-time, e.g. --from="2026-12-16 02:30:00".');

            return self::INVALID;
        }
        if ($from->isFuture()) {
            $this->error('--from is in the future.');

            return self::INVALID;
        }

        if (! $lock->acquire()) {
            $this->error('The runner (wagw:run) is active. Disable the cron entry, wait for it to finish, then retry.');

            return self::FAILURE;
        }

        try {
            $stats = $replayer->replay($from, (bool) $this->option('dry-run'));
        } finally {
            $lock->release();
        }

        if (! $stats['dry_run']) {
            SystemStatus::put(self::STATUS_KEY, ['at' => now()->toIso8601String()] + $stats);
        }
        foreach ($stats as $key => $value) {
            $this->line($key.': '.(is_bool($value) ? ($value ? 'yes' : 'no') : $value));
        }

        return self::SUCCESS;
    }
}
