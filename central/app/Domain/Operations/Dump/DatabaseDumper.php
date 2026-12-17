<?php

namespace App\Domain\Operations\Dump;

/** Writes a consistent, unencrypted dump of the central database to a local file (§10.6). */
interface DatabaseDumper
{
    /** File extension of the plain dump, e.g. "sql" or "sqlite". */
    public function extension(): string;

    /** Write the dump to $path; throws on failure. The caller encrypts it and deletes the plain file. */
    public function dump(string $path): void;
}
