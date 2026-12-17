<?php

namespace App\Console\Commands;

use App\Domain\Monitoring\SystemStatus;
use App\Domain\Operations\Pruner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Daily retention job (§7.6, FR-18): deletes in batches of 1,000 with a 50 ms pause between them. */
class PruneCommand extends Command
{
    public const STATUS_KEY = 'prune.last_run';

    protected $signature = 'wagw:prune';

    protected $description = 'Delete or strip data past its retention period, in small batches';

    public function handle(Pruner $pruner): int
    {
        $start = microtime(true);
        try {
            $result = $pruner->prune();
        } catch (Throwable $e) {
            $error = $e::class.' at '.basename($e->getFile()).':'.$e->getLine();
            SystemStatus::put(self::STATUS_KEY, ['at' => now()->toIso8601String(), 'ok' => false, 'error' => $error]);
            Log::error('wagw.prune.failed', ['error' => $error]);
            $this->error('Prune failed: '.$error);

            return self::FAILURE;
        }

        $durationMs = (int) round((microtime(true) - $start) * 1000);
        SystemStatus::put(self::STATUS_KEY, ['at' => now()->toIso8601String(), 'ok' => true, 'duration_ms' => $durationMs] + $result);
        foreach ($result as $what => $count) {
            $this->line("{$what}: {$count}");
        }

        return self::SUCCESS;
    }
}
