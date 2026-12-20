<?php

namespace App\Domain\Operations;

use App\Domain\Documents\InvoiceDocuments;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Retention (§7.6, FR-18). Every step works in batches (default 1,000 rows) with a pause (default 50 ms)
 * between batches, so no statement locks a large range and the host is not saturated.
 *
 *   webhook_events     processed/dead rows older than 30 days (unprocessed rows are never deleted)
 *   whmcs_events       payload replaced by {} after 90 days for processed/ignored/dead events (row kept)
 *   used_nonces        rows past expires_at
 *   media              files deleted after 1 year, the row kept with status 'expired'
 *   messages           older than 3 years [ASSUMPTION], with their media rows/files and status events
 *   audit_logs         older than 2 years
 */
class Pruner
{
    /** Messages that may still be sent or resolved are never deleted, whatever their age. */
    private const ACTIVE_MESSAGE_STATUSES = ['queued', 'deferred', 'sending', 'unknown'];

    private int $batchSize;

    private int $sleepMs;

    private int $batches = 0;

    public function __construct(?int $batchSize = null, ?int $sleepMs = null)
    {
        $this->batchSize = max(1, $batchSize ?? (int) config('wagw.retention.batch_size', 1000));
        $this->sleepMs = max(0, $sleepMs ?? (int) config('wagw.retention.sleep_ms', 50));
    }

    /** @return array{webhook_events: int, whmcs_event_payloads: int, used_nonces: int, media_expired: int, messages: int, audit_logs: int, invoice_documents: int, batches: int} */
    public function prune(): array
    {
        $this->batches = 0;
        $days = fn (string $key, int $default): Carbon => now()->subDays((int) config('wagw.retention.'.$key, $default));

        $result = [
            'webhook_events' => $this->pruneWebhookEvents($days('webhook_events_days', 30)),
            'whmcs_event_payloads' => $this->stripEventPayloads($days('whmcs_event_payload_days', 90)),
            'used_nonces' => $this->pruneNonces(now()),
            'media_expired' => $this->expireMedia($days('media_days', 365)),
            'messages' => $this->pruneMessages($days('messages_days', 1095)),
            'audit_logs' => $this->deleteByIds('audit_logs', fn ($q) => $q->where('created_at', '<', $days('audit_logs_days', 730)->format('Y-m-d H:i:s'))),
            // ADR-015: invoice PDFs hold personal data; kept wagw.documents.keep_days (default 35).
            'invoice_documents' => app(InvoiceDocuments::class)->prune(),
        ];
        $result['batches'] = $this->batches;

        return $result;
    }

    public function pruneWebhookEvents(Carbon $before): int
    {
        return $this->deleteByIds('webhook_events', fn ($q) => $q
            ->whereIn('status', ['processed', 'dead'])
            ->where('received_at', '<', $before->format('Y-m-d H:i:s')));
    }

    public function stripEventPayloads(Carbon $before): int
    {
        $mysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);

        return $this->eachIdBatch('whmcs_events', function ($q) use ($before, $mysql) {
            $q->whereIn('status', ['processed', 'ignored', 'dead'])
                ->where('received_at', '<', $before->format('Y-m-d H:i:s'));
            // A JSON column compared with '{}' is a JSON string on MySQL, never equal to an object.
            $mysql ? $q->whereRaw('JSON_LENGTH(payload) > 0') : $q->where('payload', '<>', '{}');
        }, fn (array $ids) => DB::table('whmcs_events')->whereIn('id', $ids)->update(['payload' => '{}']));
    }

    /** used_nonces has a composite key: delete by an expires_at cursor instead of ids. */
    public function pruneNonces(Carbon $now): int
    {
        $total = 0;
        $cutoff = $now->format('Y-m-d H:i:s');
        while (true) {
            $edge = DB::table('used_nonces')->where('expires_at', '<', $cutoff)
                ->orderBy('expires_at')->offset($this->batchSize - 1)->limit(1)->value('expires_at');
            $query = DB::table('used_nonces')->where('expires_at', '<', $cutoff);
            if ($edge !== null) {
                $query->where('expires_at', '<=', $edge);
            }
            $deleted = $query->delete();
            $total += $deleted;
            $this->batches += $deleted > 0 ? 1 : 0;
            if ($edge === null || $deleted === 0) {
                return $total;
            }
            $this->pause();
        }
    }

    public function expireMedia(Carbon $before): int
    {
        return $this->eachIdBatch('media', fn ($q) => $q
            ->where('status', '<>', 'expired')
            ->where('created_at', '<', $before->format('Y-m-d H:i:s')),
            function (array $ids): int {
                // Files go only after the rows say 'expired': a failed UPDATE must not leave rows pointing at nothing.
                $files = $this->mediaFiles($ids);
                $updated = DB::table('media')->whereIn('id', $ids)
                    ->update(['status' => 'expired', 'storage_path' => null, 'updated_at' => now()->format('Y-m-d H:i:s')]);
                $this->unlinkFiles($files);

                return $updated;
            });
    }

    public function pruneMessages(Carbon $before): int
    {
        return $this->eachIdBatch('messages', fn ($q) => $q
            ->whereNotIn('status', self::ACTIVE_MESSAGE_STATUSES)
            ->where('created_at', '<', $before->format('Y-m-d H:i:s')),
            function (array $ids): int {
                $files = [];
                $deleted = DB::transaction(function () use ($ids, &$files): int {
                    $files = $this->mediaFiles(DB::table('media')->whereIn('message_id', $ids)->pluck('id')->all());
                    DB::table('media')->whereIn('message_id', $ids)->delete();
                    DB::table('message_status_events')->whereIn('message_id', $ids)->delete();

                    return DB::table('messages')->whereIn('id', $ids)->delete();
                });
                // Unlink after the commit: a rolled-back batch keeps its files.
                $this->unlinkFiles($files);

                return $deleted;
            });
    }

    /** @param callable(Builder): mixed $where */
    private function deleteByIds(string $table, callable $where): int
    {
        return $this->eachIdBatch($table, $where, fn (array $ids) => DB::table($table)->whereIn('id', $ids)->delete());
    }

    /**
     * Select up to batchSize matching ids (ascending), apply $action, pause, repeat until a short batch.
     *
     * @param  callable(Builder): mixed  $where
     * @param  callable(list<int>): int  $action
     */
    private function eachIdBatch(string $table, callable $where, callable $action): int
    {
        $total = 0;
        $lastId = 0;
        while (true) {
            $query = DB::table($table)->where('id', '>', $lastId)->orderBy('id')->limit($this->batchSize);
            $where($query);
            $ids = array_map('intval', $query->pluck('id')->all());
            if ($ids === []) {
                return $total;
            }
            $total += $action($ids);
            $this->batches++;
            $lastId = max($ids);
            if (count($ids) < $this->batchSize) {
                return $total;
            }
            $this->pause();
        }
    }

    /**
     * Absolute paths of the stored files of these media rows that lie inside the media root.
     *
     * @param  list<int>  $mediaIds
     * @return list<string>
     */
    private function mediaFiles(array $mediaIds): array
    {
        if ($mediaIds === []) {
            return [];
        }
        $root = realpath((string) config('wagw.media.path', storage_path('app/media')));
        if ($root === false) {
            return [];
        }
        $files = [];
        $paths = DB::table('media')->whereIn('id', $mediaIds)->whereNotNull('storage_path')->pluck('storage_path');
        foreach ($paths as $relative) {
            $full = realpath($root.DIRECTORY_SEPARATOR.$relative);
            // Only files inside the media root: a bad storage_path must never delete anything else.
            if ($full !== false && str_starts_with($full, $root.DIRECTORY_SEPARATOR) && is_file($full)) {
                $files[] = $full;
            }
        }

        return $files;
    }

    /** @param list<string> $files */
    private function unlinkFiles(array $files): void
    {
        foreach ($files as $full) {
            if (is_file($full) && ! @unlink($full)) {
                Log::warning('wagw.prune.media_unlink_failed', ['path' => basename($full)]);
            }
        }
    }

    private function pause(): void
    {
        if ($this->sleepMs > 0) {
            usleep($this->sleepMs * 1000);
        }
    }
}
