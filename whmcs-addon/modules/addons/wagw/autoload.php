<?php

declare(strict_types=1);

/*
 * PSR-4 autoloader for WHMCS\Module\Addon\Wagw\ -> lib/. WHMCS does not run Composer for addons,
 * so wagw.php, hooks.php and cron/dispatch.php require this file. Safe to include more than once.
 */
if (!function_exists('wagw_autoload')) {
    function wagw_autoload(string $class): void
    {
        $prefix = 'WHMCS\\Module\\Addon\\Wagw\\';
        if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
            return;
        }
        $file = __DIR__.'/lib/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($file)) {
            require_once $file;
        }
    }

    spl_autoload_register('wagw_autoload');
}
