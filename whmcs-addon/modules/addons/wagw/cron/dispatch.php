<?php

declare(strict_types=1);

/*
 * Dispatch cron entry (ARCHITECTURE.md §9.2, §10.1, ADR-004). Run every minute from the host's crontab:
 *
 *   * * * * *  php /path/to/whmcs/modules/addons/wagw/cron/dispatch.php >> /dev/null 2>&1
 *
 * Boots WHMCS (init.php) and runs one dispatcher pass with the 40 s budget. Overlapping runs exit at
 * once (single-runner lock). Prints a one-line JSON summary with counts only (no payloads, no PII).
 *
 * The WHMCS root is four levels up from this file; set WAGW_WHMCS_ROOT when the module directory is
 * symlinked from elsewhere. When included by the test suite (WHMCS already booted, not the CLI entry
 * script) it returns the summary instead of printing and exiting.
 */

use WHMCS\Module\Addon\Wagw\Dispatch\Dispatcher;

require_once dirname(__DIR__).'/autoload.php';

$wagwIsEntry = PHP_SAPI === 'cli'
    && isset($_SERVER['SCRIPT_FILENAME'])
    && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__;

if ($wagwIsEntry || !defined('WHMCS')) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    $wagwRoot = getenv('WAGW_WHMCS_ROOT');
    $wagwRoot = is_string($wagwRoot) && $wagwRoot !== '' ? rtrim($wagwRoot, '/\\') : dirname(__DIR__, 4);
    if (!is_file($wagwRoot.'/init.php')) {
        fwrite(STDERR, "wagw dispatch: WHMCS init.php not found; set WAGW_WHMCS_ROOT\n");
        exit(2);
    }
    if (!defined('WHMCS')) {
        require_once $wagwRoot.'/init.php';
    }
    @set_time_limit(Dispatcher::BUDGET_SECONDS + 50);
}

$wagwSummary = Dispatcher::runSafely(Dispatcher::SOURCE_CRON, Dispatcher::BUDGET_SECONDS);

if (!$wagwIsEntry) {
    return $wagwSummary;
}

echo json_encode($wagwSummary, JSON_UNESCAPED_SLASHES), PHP_EOL;
exit(($wagwSummary['status'] ?? '') === Dispatcher::STATUS_ERROR ? 1 : 0);
