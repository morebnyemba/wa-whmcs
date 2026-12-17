<?php

/**
 * Writes the central app's .env from .env.example (used by install.sh). Every variable named E_<KEY> in the
 * environment replaces the KEY=... line. Values are quoted for phpdotenv so passwords containing spaces, #, $ or
 * quotes survive. Usage: php envwrite.php <.env.example> <target .env>
 * Developed by Slyker Tech Web Services (https://slykertech.net).
 */
[$self, $example, $target] = $argv + [null, null, null];
if (! is_file((string) $example) || $target === null || file_exists($target)) {
    fwrite(STDERR, "usage: php envwrite.php <.env.example> <new .env>  (the target must not exist)\n");
    exit(2);
}

function wagw_env_quote(string $value): string
{
    if ($value === '') {
        return '';
    }
    if (strpos($value, "'") === false) {
        return "'".$value."'"; // single quotes: taken literally by phpdotenv
    }

    return '"'.str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $value).'"';
}

$out = [];
foreach (file($example, FILE_IGNORE_NEW_LINES) as $line) {
    if (preg_match('/^([A-Z][A-Z0-9_]*)=/', $line, $m) && getenv('E_'.$m[1]) !== false) {
        $line = $m[1].'='.wagw_env_quote((string) getenv('E_'.$m[1]));
    }
    $out[] = $line;
}
file_put_contents($target, implode(PHP_EOL, $out).PHP_EOL);
chmod($target, 0600);
