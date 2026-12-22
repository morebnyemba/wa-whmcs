<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Names the network behind a visitor's IP address, for the sign-in notice and the sign-in audit entries.
 *
 * It uses the address's reverse DNS name, asked of the server's own resolver: no outside service receives the
 * address. Many mobile networks publish no name; that is null, never a guess. The name is written by whoever
 * runs the network, so it is reduced to a plain host name and is information only, never an access decision.
 */
class ConnectionInfo
{
    private const FOUND_SECONDS = 86400;

    private const NOT_FOUND_SECONDS = 3600;

    /** Can wait on DNS for some seconds: call it only from the sign-in page's background request. */
    public function network(?string $ip): ?string
    {
        if (! self::isPublic($ip)) {
            return null;
        }
        $known = Cache::get(self::key($ip));
        if (! is_string($known)) {
            $known = self::clean($this->reverseName($ip), $ip) ?? '';
            Cache::put(self::key($ip), $known, $known === '' ? self::NOT_FOUND_SECONDS : self::FOUND_SECONDS);
        }

        return $known === '' ? null : $known;
    }

    /** The name if it is already known; never waits on DNS. */
    public function knownNetwork(?string $ip): ?string
    {
        $known = self::isPublic($ip) ? Cache::get(self::key($ip)) : null;

        return is_string($known) && $known !== '' ? $known : null;
    }

    protected function reverseName(string $ip): ?string
    {
        // Some hosts disable the function; PHP then behaves as if it did not exist.
        return function_exists('gethostbyaddr') ? (@gethostbyaddr($ip) ?: null) : null;
    }

    private static function clean(?string $name, string $ip): ?string
    {
        $name = strtolower(rtrim((string) $name, '.'));
        if ($name === $ip || strlen($name) > 190 || filter_var($name, FILTER_VALIDATE_IP)) {
            return null;
        }

        return preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)+$/', $name) === 1 ? $name : null;
    }

    private static function isPublic(?string $ip): bool
    {
        return $ip !== null
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private static function key(string $ip): string
    {
        return 'connection-network:'.sha1($ip);
    }
}
