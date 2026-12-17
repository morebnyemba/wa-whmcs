<?php

namespace App\Domain\Operations\Dump;

use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * `mysqldump --single-transaction` of the central DB (§10.6). The password goes through a temporary 0600
 * --defaults-extra-file that is deleted afterwards, never through the command line (visible in `ps`).
 * Error output is not echoed into exceptions: it can contain the DB user and host.
 */
final class MysqlDumper implements DatabaseDumper
{
    /** @param array<string, mixed> $connection a config('database.connections.*') entry */
    public function __construct(
        private readonly array $connection,
        private readonly string $binary = 'mysqldump',
        private readonly int $timeoutSeconds = 1800,
    ) {}

    public function extension(): string
    {
        return 'sql';
    }

    public function dump(string $path): void
    {
        $defaults = tempnam(dirname($path), 'wagw-my');
        if ($defaults === false) {
            throw new RuntimeException('Cannot create the mysqldump options file.');
        }
        @chmod($defaults, 0600);

        try {
            file_put_contents($defaults, $this->optionsFile());
            $result = Process::timeout($this->timeoutSeconds)->run($this->command($defaults, $path));
            if (! $result->successful()) {
                throw new RuntimeException('mysqldump failed with exit code '.$result->exitCode().'.');
            }
            if (! is_file($path) || filesize($path) === 0) {
                throw new RuntimeException('mysqldump produced no output.');
            }
        } finally {
            @unlink($defaults);
        }
    }

    /** @return list<string> */
    public function command(string $defaultsFile, string $path): array
    {
        return [
            $this->binary,
            '--defaults-extra-file='.$defaultsFile,   // must be the first option
            '--single-transaction',
            '--quick',
            '--routines',
            '--triggers',
            '--no-tablespaces',
            '--default-character-set=utf8mb4',
            '--result-file='.$path,
            (string) ($this->connection['database'] ?? ''),
        ];
    }

    public function optionsFile(): string
    {
        $lines = ['[client]'];
        $map = ['user' => 'username', 'password' => 'password', 'host' => 'host', 'port' => 'port', 'socket' => 'unix_socket'];
        foreach ($map as $option => $key) {
            $value = $this->connection[$key] ?? null;
            if ($value !== null && $value !== '') {
                $lines[] = $option.'="'.addcslashes((string) $value, '"\\').'"';
            }
        }

        return implode("\n", $lines)."\n";
    }
}
