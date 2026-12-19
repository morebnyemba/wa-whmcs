<?php

declare(strict_types=1);

/*
 * Stand-in for WHMCS's global decrypt(), as it behaves on the production host (2026-12-19): text it
 * encrypted comes back as typed, and plain text that was never encrypted comes back as 28 bytes of noise.
 * Here "encrypted" means base64 with an "enc:" prefix.
 */
if (!function_exists('decrypt')) {
    function decrypt(string $value): string
    {
        return str_starts_with($value, 'enc:') ? (string) base64_decode(substr($value, 4), true) : substr(sha1($value), 0, 28);
    }
}
