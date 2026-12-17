<?php

declare(strict_types=1);

/*
 * WHMCS stubs for the addon tests: the WHMCS constant, WHMCS\Database\Capsule backed by an
 * in-memory SQLite connection (illuminate/database, dev only), and the addon autoloader.
 */

require __DIR__.'/../vendor/autoload.php';

if (!defined('WHMCS')) {
    define('WHMCS', true);
}

if (!class_exists('WHMCS\\Database\\Capsule', false)) {
    class_alias(Illuminate\Database\Capsule\Manager::class, 'WHMCS\\Database\\Capsule');
}

require_once __DIR__.'/../modules/addons/wagw/autoload.php';
require_once __DIR__.'/Support/WhmcsTestCase.php';
