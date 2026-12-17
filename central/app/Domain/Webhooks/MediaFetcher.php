<?php

namespace App\Domain\Webhooks;

use App\Domain\Conversations\ConversationService;
use App\Domain\Conversations\Media;
use App\Domain\WhatsApp\GatewayException;
use App\Domain\WhatsApp\WhatsAppGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Downloads inbound media (ARCHITECTURE.md §6.2, FR-14, §9.1 "media fetched by URL guessing").
 *
 * For a 'pending' media row: resolve the media id to a short-lived URL (getMedia, re-resolved on every
 * attempt because the URL only lives about 5 minutes), download it through the gateway with the bearer
 * token and the size cap (config wagw.media.max_bytes), check Meta's sha256, and store it under
 * storage/app/media/YYYY/MM/ (outside the docroot). File names are generated, never taken from the sender.
 *
 * Outcomes: stored | too_large | failed (after MAX_ATTEMPTS or a terminal Meta error) | pending (retry
 * later, with backoff). Network calls never run inside a DB transaction; an attempt is claimed with a
 * compare-and-set on `attempts`, so the inline processor and the runner cannot download the same row twice.
 */
class MediaFetcher
{
    public const MAX_ATTEMPTS = 3;

    public const BATCH_SIZE = 20;

    /** Minutes to wait before retry N+1 after N failed attempts. */
    public const BACKOFF_MINUTES = [1 => 1, 2 => 5];

    private const EXTENSIONS = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'video/mp4' => 'mp4', 'video/3gpp' => '3gp',
        'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/aac' => 'aac', 'audio/amr' => 'amr',
        'application/pdf' => 'pdf', 'text/plain' => 'txt',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
    ];

    public function __construct(private readonly WhatsAppGateway $gateway) {}

    public static function maxBytes(): int
    {
        return max(1, (int) config('wagw.media.max_bytes', 26214400));
    }

    /**
     * Fetch the given media rows (e.g. those a webhook just created), stopping at $deadline (unix time).
     *
     * @param  list<int>  $ids
     * @return array{stored: int, too_large: int, failed: int, pending: int, skipped: int}
     */
    public function fetchMany(array $ids, ?float $deadline = null): array
    {
        $stats = ['stored' => 0, 'too_large' => 0, 'failed' => 0, 'pending' => 0, 'skipped' => 0];
        foreach ($ids as $id) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                break;
            }
            $media = Media::query()->find($id);
            $stats[$media === null ? 'skipped' : $this->fetch($media)]++;
        }

        return $stats;
    }

    /**
     * Retry due pending media (runner).
     *
     * @return array{stored: int, too_large: int, failed: int, pending: int, skipped: int}
     */
    public function fetchPending(int $limit = self::BATCH_SIZE, ?float $deadline = null): array
    {
        $ids = Media::query()->where('status', 'pending')->where('attempts', '<', self::MAX_ATTEMPTS)
            ->orderBy('id')->limit($limit * 3)->get()
            ->filter(fn (Media $m) => $this->isDue($m))->take($limit)
            ->map(fn (Media $m) => (int) $m->id)->values()->all();

        return $this->fetchMany($ids, $deadline);
    }

    /** @return string stored|too_large|failed|pending|skipped */
    public function fetch(Media $media): string
    {
        $attempts = (int) $media->attempts;
        if ($media->status !== 'pending' || $attempts >= self::MAX_ATTEMPTS) {
            return 'skipped';
        }

        // Claim this attempt (compare-and-set): a concurrent fetcher loses and skips.
        $claimed = DB::table('media')->where('id', $media->id)->where('status', 'pending')->where('attempts', $attempts)
            ->update(['attempts' => $attempts + 1, 'updated_at' => now()->format('Y-m-d H:i:s')]) === 1;
        if (! $claimed) {
            return 'skipped';
        }
        $attempts++;
        $max = self::maxBytes();
        $tmp = null;

        try {
            $info = $this->gateway->getMedia((string) $media->meta_media_id);
            $mime = self::cleanMime($info['mime_type'] ?? null) ?? self::cleanMime($media->mime_type);
            if (isset($info['file_size']) && (int) $info['file_size'] > $max) {
                return $this->finish($media, 'too_large', ['mime_type' => $mime, 'file_size' => (int) $info['file_size']]);
            }

            $relative = now()->format('Y/m').'/'.$media->message_id.'-'.Str::lower((string) Str::ulid()).'.'.self::extension($mime);
            $final = ConversationService::mediaRoot().'/'.$relative;
            $dir = dirname($final);
            if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
                throw new \RuntimeException('Cannot create the media directory.');
            }
            $tmp = $final.'.part';

            $bytes = $this->gateway->downloadMedia((string) $info['url'], $tmp, $max);
            $sha = (string) hash_file('sha256', $tmp);
            $expected = $info['sha256'] ?? $media->sha256;
            if (is_string($expected) && preg_match('/^[a-f0-9]{64}$/i', $expected) && ! hash_equals(strtolower($expected), $sha)) {
                throw new \RuntimeException('Media checksum mismatch.');
            }
            if (! @rename($tmp, $final)) {
                throw new \RuntimeException('Cannot move the media file into place.');
            }
            $tmp = null;

            return $this->finish($media, 'stored', [
                'mime_type' => $mime, 'file_size' => $bytes, 'sha256' => $sha, 'storage_path' => $relative,
            ]);
        } catch (GatewayException $e) {
            if (str_contains($e->error->title, 'size limit')) {
                return $this->finish($media, 'too_large', []);
            }
            if ($e->error->isTerminal()) {
                return $this->finish($media, 'failed', [], $e);
            }

            return $this->retryOrFail($media, $attempts, $e);
        } catch (Throwable $e) {
            return $this->retryOrFail($media, $attempts, $e);
        } finally {
            if ($tmp !== null && is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    private function retryOrFail(Media $media, int $attempts, Throwable $e): string
    {
        if ($attempts >= self::MAX_ATTEMPTS) {
            return $this->finish($media, 'failed', [], $e);
        }
        Log::warning('wagw.media.retry', ['media_id' => $media->id, 'attempts' => $attempts, 'error' => self::describe($e)]);

        return 'pending';
    }

    /** @param array<string, mixed> $values */
    private function finish(Media $media, string $status, array $values, ?Throwable $e = null): string
    {
        $media->forceFill(['status' => $status] + array_filter($values, fn ($v) => $v !== null))->save();
        if ($status !== 'stored') {
            Log::warning('wagw.media.'.$status, ['media_id' => $media->id, 'error' => $e ? self::describe($e) : null]);
        }

        return $status;
    }

    private function isDue(Media $media): bool
    {
        $attempts = (int) $media->attempts;
        if ($attempts === 0) {
            return true;
        }
        $wait = self::BACKOFF_MINUTES[$attempts] ?? 5;

        return $media->updated_at === null || $media->updated_at->lte(now()->subMinutes($wait));
    }

    /** Class and Meta classification only: never URLs (they carry access hashes) or message content. */
    private static function describe(Throwable $e): string
    {
        return $e instanceof GatewayException
            ? 'meta '.$e->error->class.($e->error->code !== null ? ' '.$e->error->code : '')
            : class_basename($e);
    }

    private static function cleanMime(mixed $mime): ?string
    {
        if (! is_string($mime)) {
            return null;
        }
        $mime = strtolower(trim(explode(';', $mime)[0]));

        return preg_match('#^[a-z0-9.+\-]+/[a-z0-9.+\-]+$#', $mime) ? Str::limit($mime, 100, '') : null;
    }

    private static function extension(?string $mime): string
    {
        return self::EXTENSIONS[$mime ?? ''] ?? 'bin';
    }
}
