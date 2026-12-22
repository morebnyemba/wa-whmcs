<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Names the network behind a visitor's IP address, for the sign-in notice and the sign-in audit entries.
 *
 * The provider's name comes from Team Cymru's IP-to-ASN service over DNS (ADR-016). Only the address's block is
 * sent (/24 for IPv4, /48 for IPv6), never the full address. Without an answer it falls back to the address's
 * reverse DNS name, and then to null, never a guess. Names are written by whoever runs the network, so they are
 * cleaned and are information only, never an access decision.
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
            $provider = $this->provider($ip);
            $known = $provider ?? self::clean($this->reverseName($ip), $ip) ?? '';
            // A fallback is kept for less time, so one failed lookup does not hide the provider all day.
            Cache::put(self::key($ip), $known, $provider === null ? self::NOT_FOUND_SECONDS : self::FOUND_SECONDS);
        }

        return $known === '' ? null : $known;
    }

    /** The name if it is already known; never waits on DNS. */
    public function knownNetwork(?string $ip): ?string
    {
        $known = self::isPublic($ip) ? Cache::get(self::key($ip)) : null;

        return is_string($known) && $known !== '' ? $known : null;
    }

    private function provider(string $ip): ?string
    {
        // "37204 | 41.220.16.0/20 | ZW | afrinic | 2010-04-16"; several networks may announce the block, and the
        // most specific prefix is the one traffic follows.
        $asn = null;
        $longest = -1;
        foreach ($this->txt(self::originQuery($ip)) as $record) {
            if (preg_match('~^\s*(\d{1,10})[\d\s]*\|\s*[0-9a-f.:]+/(\d{1,3})\s*\|~i', $record, $m) && (int) $m[2] > $longest) {
                [$asn, $longest] = [$m[1], (int) $m[2]];
            }
        }
        if ($asn === null) {
            return null;
        }

        // "37204 | ZW | afrinic | 2010-04-16 | TELONE - Telone PVT Ltd, ZW"
        $fields = explode('|', $this->txt("AS{$asn}.asn.cymru.com")[0] ?? '', 5);
        $name = mb_scrub($fields[4] ?? '', 'UTF-8');
        $name = (string) preg_replace('/[\p{C}\s]+/u', ' ', $name);
        $name = (string) preg_replace('/, [A-Z]{2}$/', '', trim($name));
        $name = trim(str_contains($name, ' - ') ? explode(' - ', $name, 2)[1] : $name);

        return $name === '' ? null : mb_substr($name, 0, 120);
    }

    private static function originQuery(string $ip): string
    {
        $bytes = (string) inet_pton($ip);

        return strlen($bytes) === 4
            ? '0.'.implode('.', array_reverse(array_slice(explode('.', $ip), 0, 3))).'.origin.asn.cymru.com'
            : implode('.', array_reverse(str_split(bin2hex(substr($bytes, 0, 6))))).'.origin6.asn.cymru.com';
    }

    /** @return list<string> */
    protected function txt(string $name): array
    {
        $records = function_exists('dns_get_record') ? @dns_get_record($name, DNS_TXT) : false;

        return array_values(array_filter(array_column($records ?: [], 'txt'), 'is_string'));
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
        return 'connection-provider:'.sha1($ip);
    }
}
