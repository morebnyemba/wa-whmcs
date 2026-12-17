<?php

namespace App\Console\Commands;

use App\Domain\Monitoring\SystemStatus;
use App\Domain\Operations\BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Nightly encrypted DB backup with rotation and off-site copy (§10.6, FR-18). `--media` makes the weekly
 * incremental media archive instead; `--decrypt=FILE --output=PATH` turns a backup back into a plain dump
 * for a restore (docs/runbooks/restore-drill.md).
 *
 * Exit code 1 when the backup failed or the off-site copy failed (the local copy is still kept).
 */
class BackupCommand extends Command
{
    protected $signature = 'wagw:backup
        {--media : Archive media files changed since the last media backup instead of dumping the database}
        {--decrypt= : Decrypt this backup file (for a restore) instead of making a backup}
        {--output= : With --decrypt: where to write the plain dump or tar}';

    protected $description = 'Encrypted database (or media) backup with rotation and off-site copy';

    public function handle(BackupService $backups): int
    {
        if ($this->option('decrypt')) {
            return $this->decrypt($backups);
        }

        try {
            $result = $this->option('media') ? $backups->backupMedia() : $backups->backupDatabase();
        } catch (Throwable $e) {
            // Class and origin only in the stored status (§14); the operator sees our own message on the console.
            $error = $e::class.' at '.basename($e->getFile()).':'.$e->getLine();
            SystemStatus::put(BackupService::STATUS_ERROR, ['at' => now()->toIso8601String(),
                'kind' => $this->option('media') ? 'media' : 'database', 'error' => $error]);
            Log::error('wagw.backup.failed', ['error' => $error]);
            $this->error('Backup failed: '.($e instanceof RuntimeException ? $e->getMessage() : $error));

            return self::FAILURE;
        }

        if ($result['file'] === null) {
            $this->info('No media changed since the last media backup.');

            return self::SUCCESS;
        }

        $this->info(sprintf('Backup %s written (%d bytes); off-site: %s.', $result['file'], $result['bytes'], $result['offsite']));
        if ($result['deleted'] !== []) {
            $this->line('Rotated out: '.implode(', ', $result['deleted']));
        }
        if ($result['offsite'] === BackupService::OFFSITE_NOT_CONFIGURED) {
            $this->warn('No off-site target is configured (Q-5); the backup exists on this host only.');
        }

        return $result['offsite'] === BackupService::OFFSITE_FAILED ? self::FAILURE : self::SUCCESS;
    }

    private function decrypt(BackupService $backups): int
    {
        $source = (string) $this->option('decrypt');
        $output = (string) $this->option('output');
        if ($output === '') {
            $this->error('--output is required with --decrypt.');

            return self::INVALID;
        }
        if (file_exists($output)) {
            $this->error('The --output file already exists; choose a new path.');

            return self::INVALID;
        }

        try {
            $bytes = $backups->decrypt($source, $output);
        } catch (RuntimeException $e) {
            @unlink($output);
            $this->error('Decryption failed: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->info("Decrypted {$bytes} bytes to {$output}. Delete it after the restore: it is not encrypted.");

        return self::SUCCESS;
    }
}
