<?php

namespace App\Console\Commands;

use App\Domain\Monitoring\AlertEvaluator;
use Illuminate\Console\Command;

/**
 * `wagw:alerts` (§9.3): evaluates the alerts, refreshes the dashboard banner and emails ops at most once an
 * hour per alert. Scheduled every five minutes on its own (not inside wagw:run), so "Runner stalled" still
 * fires when the runner is the thing that is broken.
 */
class AlertsCommand extends Command
{
    protected $signature = 'wagw:alerts';

    protected $description = 'Evaluate monitoring alerts and email ops (de-duplicated hourly)';

    public function handle(AlertEvaluator $alerts): int
    {
        $result = $alerts->run();

        foreach ($result['active'] as $alert) {
            $this->line(sprintf('[%s] %s: %s', $alert['severity'], $alert['title'], $alert['detail']));
        }
        $this->info(sprintf('%d active, %d emailed, %d suppressed (sent within the hour), %d not sent.',
            count($result['active']), count($result['emailed']), count($result['suppressed']), count($result['failed'])));

        return self::SUCCESS;
    }
}
