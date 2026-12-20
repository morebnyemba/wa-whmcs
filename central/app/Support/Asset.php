<?php

namespace App\Support;

/**
 * Versioned URLs for files in public/assets: asset('assets/app.css') plus ?v=<file change time>.
 *
 * The hosting server tells browsers to keep CSS and JavaScript for 7 days (LiteSpeed's
 * "Cache-Control: public, max-age=604800"), so a fixed URL kept phones on an old or broken copy after an
 * upgrade, showing the dashboard unstyled. A new version on every change makes browsers fetch the new file.
 */
class Asset
{
    /** @var array<string, string> */
    private static array $urls = [];

    public static function url(string $path): string
    {
        $path = ltrim($path, '/');
        if (! isset(self::$urls[$path])) {
            $mtime = @filemtime(public_path($path));
            self::$urls[$path] = asset($path).($mtime ? '?v='.$mtime : '');
        }

        return self::$urls[$path];
    }
}
