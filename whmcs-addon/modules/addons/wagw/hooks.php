<?php

declare(strict_types=1);

/*
 * WHMCS hook registrations for the wagw addon (ARCHITECTURE.md §8.2, ADR-004).
 *
 * Every capture handler only reads the WHMCS database and inserts into mod_wagw_outbox; nothing here
 * waits on the network. Every handler is wrapped in try/catch Throwable so a capture problem can never
 * break the WHMCS action that fired the hook.
 *
 * EmailPreSend is used read-only: the handler always returns an empty array, so it never adds merge
 * fields, never attaches files and never returns abortsend.
 *
 * AfterCronJob is the dispatch fallback (ADR-004, §10.1): it runs after WHMCS's own system cron, never
 * during a client or admin request, and calls Dispatcher::runSafely(), which takes the single-runner
 * lock, skips while the dedicated cron/dispatch.php is active and never throws.
 *
 * @author    Slyker Tech Web Services <https://slykertech.net>
 * @copyright Slyker Tech Web Services
 */

use WHMCS\Module\Addon\Wagw\Capture\EventMapper;
use WHMCS\Module\Addon\Wagw\Dispatch\Dispatcher;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

require_once __DIR__.'/autoload.php';

foreach (array_keys(EventMapper::HOOKS) as $wagwHook) {
    if ($wagwHook === 'EmailPreSend') {
        add_hook('EmailPreSend', 1, static function (array $vars): array {
            try {
                EventMapper::capture('EmailPreSend', $vars);
            } catch (Throwable $e) {
                // Never let capture affect the email.
            }

            return [];
        });

        continue;
    }

    add_hook($wagwHook, 1, static function (array $vars) use ($wagwHook): void {
        try {
            EventMapper::capture($wagwHook, $vars);
        } catch (Throwable $e) {
            // Never let capture affect the WHMCS action.
        }
    });
}
unset($wagwHook);

add_hook('AfterCronJob', 1, static function (array $vars = []): void {
    try {
        Dispatcher::runSafely(Dispatcher::SOURCE_HOOK);
    } catch (Throwable $e) {
        // Never let the dispatch fallback affect the WHMCS cron.
    }
});
