<?php

namespace App\Console\Commands;

use App\Domain\Templates\TemplateSync;
use App\Domain\WhatsApp\GatewayException;
use Illuminate\Console\Command;

/** Daily template mirror (routes/console.php, 03:00) and manual sync. */
class SyncTemplatesCommand extends Command
{
    protected $signature = 'wagw:sync-templates {--waba= : Only this WABA id}';

    protected $description = 'Sync WhatsApp message templates from Meta';

    public function handle(TemplateSync $sync): int
    {
        try {
            $report = $sync->run($this->option('waba') ?: null);
        } catch (GatewayException $e) {
            $this->error('Template sync failed: '.$e->error->class.': '.$e->error->title);

            return self::FAILURE;
        }

        $this->info(sprintf(
            'WABA %s: %d created, %d updated, %d unchanged, %d deleted, %d skipped, %d rule(s) disabled.',
            implode(',', $report['wabas']) ?: '(none)',
            $report['created'], $report['updated'], $report['unchanged'], $report['deleted'], $report['skipped'], $report['rules_disabled'],
        ));
        foreach ($report['not_approved'] as $line) {
            $this->warn('Not approved: '.$line);
        }

        return self::SUCCESS;
    }
}
