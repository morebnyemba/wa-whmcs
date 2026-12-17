<?php

namespace App\Domain\Operations\Offsite;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Copies to a Laravel filesystem disk (config wagw.backup.offsite.target = disk name). An SFTP or S3 disk
 * needs its Flysystem adapter and explicit timeouts in its disk config (§14) once Q-5 picks the target.
 */
final class DiskOffsiteTarget implements OffsiteTarget
{
    public function __construct(private readonly string $disk, private readonly string $prefix = 'wagw') {}

    public function name(): string
    {
        return 'disk:'.$this->disk;
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function put(string $localPath, string $remoteName): void
    {
        $stream = @fopen($localPath, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Cannot open '.basename($localPath).' for the off-site copy.');
        }

        try {
            $remote = trim($this->prefix.'/'.$remoteName, '/');
            $ok = Storage::disk($this->disk)->writeStream($remote, $stream);
            if ($ok === false || Storage::disk($this->disk)->size($remote) !== filesize($localPath)) {
                throw new RuntimeException('Off-site copy to '.$this->name().' failed or is incomplete.');
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }
}
