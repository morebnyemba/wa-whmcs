<?php

namespace App\Domain\Operations\Dump;

use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/**
 * Local development and tests only (production is MySQL): `VACUUM INTO` writes a consistent copy of the
 * SQLite database, including an in-memory one.
 */
final class SqliteDumper implements DatabaseDumper
{
    public function __construct(private readonly ConnectionInterface $connection) {}

    public function extension(): string
    {
        return 'sqlite';
    }

    public function dump(string $path): void
    {
        if (file_exists($path)) {
            unlink($path); // VACUUM INTO refuses an existing file
        }
        $this->connection->statement('VACUUM INTO ?', [$path]);
        if (! is_file($path) || filesize($path) === 0) {
            throw new RuntimeException('SQLite dump produced no output.');
        }
    }
}
