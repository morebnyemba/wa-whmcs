<?php

namespace App\Domain\Operations;

use RuntimeException;

/**
 * Streams gzip + AES-256-CBC encryption in the exact file format of
 * `openssl enc -aes-256-cbc -pbkdf2 -iter 10000 -md sha256` (§10.6):
 *
 *   "Salted__" | 8-byte salt | AES-256-CBC(PKCS#7) ciphertext, key||iv = PBKDF2-HMAC-SHA256(pass, salt, 10000, 48)
 *
 * so a backup can be restored with the openssl CLI alone (see docs/runbooks/restore-drill.md). It runs in-process
 * with PHP's openssl extension, so the passphrase never appears in a process list or environment, and it works on
 * hosts without the openssl binary. Data is processed in chunks: memory stays flat for large dumps.
 */
final class BackupEncryptor
{
    public const MAGIC = 'Salted__';

    public const ITERATIONS = 10000;

    private const CIPHER = 'aes-256-cbc';

    private const CHUNK = 1048576; // 1 MiB, a multiple of the 16-byte block

    /**
     * @param  resource  $in
     * @param  resource  $out
     * @return int bytes written
     */
    public static function encryptStream($in, $out, string $passphrase, bool $gzip = true): int
    {
        self::assertPassphrase($passphrase);
        $salt = random_bytes(8);
        [$key, $iv] = self::derive($passphrase, $salt);
        $written = self::write($out, self::MAGIC.$salt);

        $deflate = $gzip ? deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]) : null;
        $buffer = '';
        while (! feof($in)) {
            $chunk = fread($in, self::CHUNK);
            if ($chunk === false) {
                throw new RuntimeException('Could not read the backup source.');
            }
            $buffer .= $deflate ? deflate_add($deflate, $chunk, ZLIB_NO_FLUSH) : $chunk;
            $usable = strlen($buffer) - (strlen($buffer) % 16);
            if ($usable >= self::CHUNK) {
                $written += self::write($out, self::cbc(substr($buffer, 0, $usable), $key, $iv, true));
                $buffer = substr($buffer, $usable);
            }
        }
        if ($deflate) {
            $buffer .= deflate_add($deflate, '', ZLIB_FINISH);
        }

        $pad = 16 - (strlen($buffer) % 16); // PKCS#7: always 1..16 bytes
        $written += self::write($out, self::cbc($buffer.str_repeat(chr($pad), $pad), $key, $iv, true));

        return $written;
    }

    /**
     * @param  resource  $in
     * @param  resource  $out
     * @return int bytes written
     */
    public static function decryptStream($in, $out, string $passphrase, bool $gunzip = true): int
    {
        self::assertPassphrase($passphrase);
        $header = fread($in, 16);
        if ($header === false || strlen($header) !== 16 || ! str_starts_with($header, self::MAGIC)) {
            throw new RuntimeException('Not an encrypted wagw backup (missing salt header).');
        }
        [$key, $iv] = self::derive($passphrase, substr($header, 8, 8));

        $inflate = $gunzip ? inflate_init(ZLIB_ENCODING_GZIP) : null;
        $emit = function (string $plain, bool $final) use ($out, $inflate): int {
            if ($inflate === null) {
                return self::write($out, $plain);
            }
            $data = @inflate_add($inflate, $plain, $final ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
            if ($data === false) {
                throw new RuntimeException('Backup decompression failed (wrong passphrase or corrupt file).');
            }

            return self::write($out, $data);
        };

        $written = 0;
        $pending = '';
        while (! feof($in)) {
            $chunk = fread($in, self::CHUNK);
            if ($chunk === false) {
                throw new RuntimeException('Could not read the encrypted backup.');
            }
            $pending .= $chunk;
            // Keep the last block back: it carries the padding and is only known to be last at EOF.
            $usable = strlen($pending) - (strlen($pending) % 16) - 16;
            if ($usable >= self::CHUNK) {
                $written += $emit(self::cbc(substr($pending, 0, $usable), $key, $iv, false), false);
                $pending = substr($pending, $usable);
            }
        }

        if ($pending === '' || strlen($pending) % 16 !== 0) {
            throw new RuntimeException('Encrypted backup is truncated.');
        }
        $plain = self::cbc($pending, $key, $iv, false);
        $pad = ord($plain[strlen($plain) - 1]);
        if ($pad < 1 || $pad > 16 || substr($plain, -$pad) !== str_repeat(chr($pad), $pad)) {
            throw new RuntimeException('Backup decryption failed (wrong passphrase or corrupt file).');
        }

        return $written + $emit(substr($plain, 0, -$pad), true);
    }

    public static function encryptFile(string $source, string $target, string $passphrase, bool $gzip = true): int
    {
        return self::withFiles($source, $target, fn ($in, $out) => self::encryptStream($in, $out, $passphrase, $gzip));
    }

    public static function decryptFile(string $source, string $target, string $passphrase, bool $gunzip = true): int
    {
        return self::withFiles($source, $target, fn ($in, $out) => self::decryptStream($in, $out, $passphrase, $gunzip));
    }

    private static function withFiles(string $source, string $target, callable $work): int
    {
        $in = @fopen($source, 'rb');
        if ($in === false) {
            throw new RuntimeException('Cannot open '.basename($source).' for reading.');
        }
        $out = @fopen($target, 'wb');
        if ($out === false) {
            fclose($in);
            throw new RuntimeException('Cannot open '.basename($target).' for writing.');
        }
        @chmod($target, 0600);

        try {
            return $work($in, $out);
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /** @return array{0: string, 1: string} key, iv */
    private static function derive(string $passphrase, string $salt): array
    {
        $material = hash_pbkdf2('sha256', $passphrase, $salt, self::ITERATIONS, 48, true);

        return [substr($material, 0, 32), substr($material, 32, 16)];
    }

    /** CBC over whole blocks without padding; $iv advances to the last ciphertext block (chaining across chunks). */
    private static function cbc(string $data, string $key, string &$iv, bool $encrypt): string
    {
        if ($data === '') {
            return '';
        }
        $flags = OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING;
        $result = $encrypt
            ? openssl_encrypt($data, self::CIPHER, $key, $flags, $iv)
            : openssl_decrypt($data, self::CIPHER, $key, $flags, $iv);
        if ($result === false) {
            throw new RuntimeException('AES-256-CBC operation failed.');
        }
        $iv = substr($encrypt ? $result : $data, -16);

        return $result;
    }

    /** @param resource $out */
    private static function write($out, string $data): int
    {
        if ($data === '') {
            return 0;
        }
        $n = fwrite($out, $data);
        if ($n !== strlen($data)) {
            throw new RuntimeException('Could not write the backup file (disk full?).');
        }

        return $n;
    }

    private static function assertPassphrase(string $passphrase): void
    {
        if (strlen($passphrase) < 16) {
            throw new RuntimeException('WAGW_BACKUP_PASSPHRASE must be set and at least 16 characters long.');
        }
    }
}
