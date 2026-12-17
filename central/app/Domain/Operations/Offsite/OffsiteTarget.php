<?php

namespace App\Domain\Operations\Offsite;

/**
 * Where encrypted backups are copied off the host (§10.6). The concrete target is an open decision (Q-5):
 * the default is NullOffsiteTarget ("not configured"); DiskOffsiteTarget writes to any filesystems.php disk.
 * Only already-encrypted files are ever handed to a target.
 */
interface OffsiteTarget
{
    /** Short name for status output, e.g. "none" or "disk:offsite". */
    public function name(): string;

    public function isConfigured(): bool;

    /** Copy the local file to the target under $remoteName; throws on failure. */
    public function put(string $localPath, string $remoteName): void;
}
