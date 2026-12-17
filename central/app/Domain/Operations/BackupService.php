<?php

namespace App\Domain\Operations;

use App\Domain\Monitoring\SystemStatus;
use App\Domain\Operations\Dump\DatabaseDumper;
use App\Domain\Operations\Dump\MysqlDumper;
use App\Domain\Operations\Dump\SqliteDumper;
use App\Domain\Operations\Offsite\DiskOffsiteTarget;
use App\Domain\Operations\Offsite\NullOffsiteTarget;
use App\Domain\Operations\Offsite\OffsiteTarget;
use FilesystemIterator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

/**
 * Backups (§10.6, FR-18): nightly encrypted DB dump with 7 daily + 4 weekly local copies, weekly incremental
 * media archive, both copied off-site through an OffsiteTarget (target per Q-5, default: none).
 *
 * Files: wagw-db-YYYYMMDD-HHMMSS.<sql|sqlite>.gz.enc and wagw-media-YYYYMMDD-HHMMSS.tar.gz.enc, in the format of
 * `openssl enc -aes-256-cbc -pbkdf2` (BackupEncryptor). The plain dump only exists while it is encrypted and is
 * always deleted; a final file appears atomically (written as .partial, then renamed).
 */
class BackupService
{
    public const DB_PREFIX = 'wagw-db-';

    public const MEDIA_PREFIX = 'wagw-media-';

    public const SUFFIX = '.gz.enc';

    public const STATUS_SUCCESS = 'backup.last_success';

    public const STATUS_ERROR = 'backup.last_error';

    public const STATUS_MEDIA = 'backup.media_last_success';

    public const OFFSITE_COPIED = 'copied';

    public const OFFSITE_NOT_CONFIGURED = 'not_configured';

    public const OFFSITE_FAILED = 'failed';

    /** Resolved lazily from config so a bad off-site setting fails inside the backup run, before the dump. */
    private ?OffsiteTarget $offsite;

    public function __construct(private readonly ?DatabaseDumper $dumper = null, ?OffsiteTarget $offsite = null)
    {
        $this->offsite = $offsite;
    }

    public static function offsiteFromConfig(): OffsiteTarget
    {
        $driver = (string) config('wagw.backup.offsite.driver', 'none');
        $target = (string) config('wagw.backup.offsite.target', '');

        return match ($driver) {
            'none', '' => new NullOffsiteTarget,
            'disk' => $target !== '' ? new DiskOffsiteTarget($target)
                : throw new RuntimeException('WAGW_OFFSITE_TARGET must name a filesystem disk for the "disk" driver.'),
            default => throw new RuntimeException("Off-site driver '{$driver}' is not implemented (Q-5 is open); use none or disk."),
        };
    }

    public function offsite(): OffsiteTarget
    {
        return $this->offsite ??= self::offsiteFromConfig();
    }

    public function directory(): string
    {
        $dir = rtrim((string) config('wagw.backup.path', storage_path('backups')), '/\\');
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Cannot create the backup directory.');
        }

        return $dir;
    }

    /**
     * Dump, encrypt, rotate, copy off-site. The local copy is kept even if the off-site copy fails.
     *
     * @return array{file: string, bytes: int, duration_ms: int, offsite: string, kept: int, deleted: list<string>}
     */
    public function backupDatabase(): array
    {
        $start = microtime(true);
        $passphrase = $this->passphrase();
        $offsite = $this->offsite();
        $dumper = $this->dumper ?? $this->dumperForConnection();
        $dir = $this->directory();
        $name = self::DB_PREFIX.now()->format('Ymd-His').'.'.$dumper->extension().self::SUFFIX;
        $plain = $dir.DIRECTORY_SEPARATOR.'.'.$name.'.plain';
        $partial = $dir.DIRECTORY_SEPARATOR.$name.'.partial';
        $final = $dir.DIRECTORY_SEPARATOR.$name;

        try {
            $dumper->dump($plain);
            @chmod($plain, 0600);
            $bytes = BackupEncryptor::encryptFile($plain, $partial, $passphrase);
            if (! @rename($partial, $final)) {
                throw new RuntimeException('Cannot move the finished backup into place.');
            }
        } finally {
            @unlink($plain);
            @unlink($partial);
        }

        $rotation = $this->rotate();
        $copied = $this->copyOffsite($final);

        $result = [
            'file' => $name,
            'bytes' => $bytes,
            'duration_ms' => (int) round((microtime(true) - $start) * 1000),
            'offsite' => $copied,
            'kept' => count($rotation['kept']),
            'deleted' => $rotation['deleted'],
        ];
        SystemStatus::put(self::STATUS_SUCCESS, ['at' => now()->toIso8601String(), 'target' => $offsite->name()] + $result);

        return $result;
    }

    /**
     * Weekly media archive: files under the media root changed since the previous media backup (incremental),
     * tarred, gzipped, encrypted and copied off-site. Local copies: the newest wagw.backup.keep_media.
     *
     * @return array{file: ?string, files: int, bytes: int, offsite: ?string, deleted: list<string>}
     */
    public function backupMedia(): array
    {
        $passphrase = $this->passphrase();
        $offsite = $this->offsite();
        $root = rtrim((string) config('wagw.media.path', storage_path('app/media')), '/\\');
        $since = $this->lastMediaBackupAt();
        $startedAt = now();

        $files = [];
        if (is_dir($root)) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->isFile() && ($since === null || $file->getMTime() >= $since->getTimestamp())) {
                    $files[] = $file->getPathname();
                }
            }
        }
        sort($files);

        $result = ['file' => null, 'files' => count($files), 'bytes' => 0, 'offsite' => null, 'deleted' => []];
        if ($files !== []) {
            $dir = $this->directory();
            $name = self::MEDIA_PREFIX.$startedAt->format('Ymd-His').'.tar'.self::SUFFIX;
            $tar = $dir.DIRECTORY_SEPARATOR.'.'.$startedAt->format('Ymd-His').'-media.tar';
            $partial = $dir.DIRECTORY_SEPARATOR.$name.'.partial';
            $final = $dir.DIRECTORY_SEPARATOR.$name;
            try {
                $archive = new PharData($tar);
                foreach ($files as $path) {
                    $archive->addFile($path, str_replace('\\', '/', substr($path, strlen($root) + 1)));
                }
                unset($archive); // release the handle before reading the tar (Windows)
                $result['bytes'] = BackupEncryptor::encryptFile($tar, $partial, $passphrase);
                if (! @rename($partial, $final)) {
                    throw new RuntimeException('Cannot move the finished media backup into place.');
                }
            } finally {
                @unlink($tar);
                @unlink($partial);
            }
            $result['file'] = $name;
            $result['deleted'] = $this->pruneMediaArchives();
            $result['offsite'] = $this->copyOffsite($final);
        }

        SystemStatus::put(self::STATUS_MEDIA, ['at' => $startedAt->toIso8601String(), 'target' => $offsite->name()] + $result);

        return $result;
    }

    /**
     * Apply the 7 daily + 4 weekly policy to the local DB dumps.
     *
     * @return array{kept: list<string>, deleted: list<string>}
     */
    public function rotate(): array
    {
        $dir = $this->directory();
        $files = $this->listBackups(self::DB_PREFIX);
        $keep = self::selectRetained($files, (int) config('wagw.backup.keep_daily', 7), (int) config('wagw.backup.keep_weekly', 4));

        $deleted = [];
        foreach (array_keys($files) as $name) {
            if (! in_array($name, $keep, true) && @unlink($dir.DIRECTORY_SEPARATOR.$name)) {
                $deleted[] = $name;
            }
        }

        return ['kept' => $keep, 'deleted' => $deleted];
    }

    /**
     * Pure retention rule: the newest backup of each of the newest $daily calendar days, plus the newest
     * backup of each of the newest $weekly ISO weeks.
     *
     * @param  array<string, Carbon>  $files  name => backup time
     * @return list<string> names to keep, newest first
     */
    public static function selectRetained(array $files, int $daily, int $weekly): array
    {
        uasort($files, fn (Carbon $a, Carbon $b) => $b <=> $a);

        $keep = [];
        $days = [];
        $weeks = [];
        foreach ($files as $name => $at) {
            $day = $at->format('Y-m-d');
            if (! isset($days[$day]) && count($days) < $daily) {
                $days[$day] = true;
                $keep[$name] = true;
            }
            $week = $at->format('o-W');
            if (! isset($weeks[$week]) && count($weeks) < $weekly) {
                $weeks[$week] = true;
                $keep[$name] = true;
            }
        }

        return array_keys($keep);
    }

    /**
     * Backups in the local directory with the given prefix, by time.
     *
     * @return array<string, Carbon>
     */
    public function listBackups(string $prefix): array
    {
        $files = [];
        foreach (scandir($this->directory()) ?: [] as $name) {
            if (preg_match('/^'.preg_quote($prefix, '/').'(\d{8}-\d{6})\.[a-z]+'.preg_quote(self::SUFFIX, '/').'$/', $name, $m)) {
                $files[$name] = Carbon::createFromFormat('Ymd-His', $m[1]);
            }
        }

        return $files;
    }

    /** Decrypt (and gunzip) a backup for a restore; see docs/runbooks/restore-drill.md. */
    public function decrypt(string $encryptedPath, string $outputPath): int
    {
        return BackupEncryptor::decryptFile($encryptedPath, $outputPath, $this->passphrase());
    }

    /** @return string copied|not_configured|failed */
    private function copyOffsite(string $path): string
    {
        $offsite = $this->offsite();
        if (! $offsite->isConfigured()) {
            Log::warning('wagw.backup.offsite_not_configured', ['file' => basename($path)]);

            return self::OFFSITE_NOT_CONFIGURED;
        }

        try {
            $offsite->put($path, basename($path));

            return self::OFFSITE_COPIED;
        } catch (Throwable $e) {
            Log::error('wagw.backup.offsite_failed', ['file' => basename($path), 'target' => $offsite->name(),
                'error' => $e::class.' at '.basename($e->getFile()).':'.$e->getLine()]);

            return self::OFFSITE_FAILED;
        }
    }

    /** @return list<string> */
    private function pruneMediaArchives(): array
    {
        $files = $this->listBackups(self::MEDIA_PREFIX);
        arsort($files);
        $deleted = [];
        foreach (array_slice(array_keys($files), max(1, (int) config('wagw.backup.keep_media', 8))) as $name) {
            if (@unlink($this->directory().DIRECTORY_SEPARATOR.$name)) {
                $deleted[] = $name;
            }
        }

        return $deleted;
    }

    private function lastMediaBackupAt(): ?Carbon
    {
        $value = SystemStatus::query()->find(self::STATUS_MEDIA)?->value;

        return isset($value['at']) ? Carbon::parse($value['at']) : null;
    }

    private function dumperForConnection(): DatabaseDumper
    {
        $connection = DB::connection();

        return match ($connection->getDriverName()) {
            'mysql', 'mariadb' => new MysqlDumper(
                (array) config('database.connections.'.$connection->getName()),
                (string) config('wagw.backup.mysqldump_binary', 'mysqldump'),
                (int) config('wagw.backup.dump_timeout', 1800),
            ),
            'sqlite' => new SqliteDumper($connection),
            default => throw new RuntimeException('No backup dumper for driver '.$connection->getDriverName().'.'),
        };
    }

    private function passphrase(): string
    {
        $passphrase = (string) config('wagw.backup.passphrase', '');
        if (strlen($passphrase) < 16) {
            throw new RuntimeException('WAGW_BACKUP_PASSPHRASE must be set (at least 16 characters) before backups can run.');
        }

        return $passphrase;
    }
}
