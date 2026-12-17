<?php

namespace App\Domain\Operations\Offsite;

/** Default while Q-5 is open: nothing is copied and the backup status reports offsite = "not_configured". */
final class NullOffsiteTarget implements OffsiteTarget
{
    public function name(): string
    {
        return 'none';
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function put(string $localPath, string $remoteName): void {}
}
