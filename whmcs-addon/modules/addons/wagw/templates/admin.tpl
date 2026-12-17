<?php
/*
 * Addon admin page view (addonmodules.php?module=wagw).
 * Rendered by WHMCS\Module\Addon\Wagw\Admin\AdminPage::renderTemplate() as a plain PHP template
 * (no Smarty in WHMCS admin addon output). In scope: $view (array), $e (HTML escaper), $link (module URL builder).
 * Every dynamic value goes through $e(). Secrets are never part of $view.
 */
if (!isset($view, $e, $link)) {
    exit('This file cannot be accessed directly');
}
$stats = $view['stats'];
$outbox = $view['outbox'];
$test = $view['test'];
$log = $view['log'];
?>
<div class="wagw-admin">
    <p class="text-muted">WhatsApp gateway addon v<?= $e($view['version']) ?>
        <?php if ($view['installation_id'] !== '') { ?> &middot; installation <code><?= $e($view['installation_id']) ?></code><?php } ?>
        <?php if ($view['central_url'] !== '') { ?> &middot; central <code><?= $e($view['central_url']) ?></code><?php } ?>
    </p>

    <?php if ($view['config_errors'] !== []) { ?>
        <div class="alert alert-danger" id="wagw-config-errors">
            <strong>Configuration incomplete.</strong> Events are not sent until this is fixed in
            System Settings &gt; Addon Modules &gt; WhatsApp Gateway &gt; Configure.
            <ul>
                <?php foreach ($view['config_errors'] as $error) { ?>
                    <li><?= $e($error) ?></li>
                <?php } ?>
            </ul>
        </div>
    <?php } ?>

    <?php if (!$view['schema_ok']) { ?>
        <div class="alert alert-danger">The addon tables are missing. Deactivate and activate the addon to create them.</div>
    <?php } ?>

    <?php if (!$view['capture_enabled']) { ?>
        <div class="alert alert-warning">Event capture is switched off (kill switch). No new events are recorded.</div>
    <?php } ?>

    <?php if ($test !== null) { ?>
        <div class="alert <?= $test['ok'] ? (!empty($test['clock_skew_warning']) ? 'alert-warning' : 'alert-success') : 'alert-danger' ?>" id="wagw-test-result">
            <strong><?= $e($test['title']) ?></strong>
            <?php if (!empty($test['installation_name'])) { ?>
                &middot; Installation: <strong id="wagw-installation-name"><?= $e($test['installation_name']) ?></strong>
            <?php } ?>
            <?php if (array_key_exists('clock_skew_seconds', $test) && $test['clock_skew_seconds'] !== null) { ?>
                &middot; Clock skew: <span id="wagw-clock-skew"><?= $e($test['clock_skew_seconds']) ?> s</span>
            <?php } ?>
            <br><?= $e($test['detail']) ?>
        </div>
    <?php } ?>

    <div class="row">
        <div class="col-md-4">
            <div class="panel panel-default">
                <div class="panel-heading"><strong>Connection</strong></div>
                <div class="panel-body">
                    <p>Checks the URL, installation ID, signing secret and clock against the central app.</p>
                    <a class="btn btn-primary" href="<?= $e($link(['action' => 'test'])) ?>">Test Connection</a>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="panel panel-default">
                <div class="panel-heading"><strong>Inbox</strong></div>
                <div class="panel-body" id="wagw-unread">
                    <?php if ($stats === null) { ?>
                        <p class="text-muted">Unread count unavailable until the configuration is valid.</p>
                    <?php } elseif (!$stats['ok']) { ?>
                        <p class="text-muted">Unread count unavailable (<?= $e($stats['error'] ?? 'error') ?>).</p>
                    <?php } else { ?>
                        <p><span class="label label-<?= $stats['unread_conversations'] > 0 ? 'danger' : 'default' ?>" id="wagw-unread-count"><?= $e($stats['unread_conversations']) ?></span>
                            unread conversations (<?= $e($stats['unread_messages']) ?> messages)</p>
                        <p><?= $e($stats['unmatched_conversations']) ?> unmatched conversations
                            (<?= $e($stats['unmatched_unread_conversations']) ?> unread)</p>
                    <?php } ?>
                    <?php if ($view['sso_enabled']) { ?>
                        <?php /* T-20: opens ?action=sso in a new tab, which mints a 60 s token and POSTs it to /sso/whmcs. */ ?>
                        <a class="btn btn-success" id="wagw-open-inbox" href="<?= $e($view['sso_link']) ?>" target="_blank" rel="noopener noreferrer" data-sso="1">Open Inbox</a>
                    <?php } elseif ($stats !== null) { ?>
                        <a class="btn btn-success" id="wagw-open-inbox" href="<?= $e($stats['inbox_url']) ?>" target="_blank" rel="noopener noreferrer">Open Inbox</a>
                    <?php } ?>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="panel panel-default">
                <div class="panel-heading"><strong>Outbox</strong></div>
                <div class="panel-body">
                    <?php if ($outbox === null) { ?>
                        <p class="text-muted">Unavailable.</p>
                    <?php } else { ?>
                        <p>Pending: <strong id="wagw-outbox-pending"><?= $e($outbox['pending']) ?></strong>
                            &middot; Accepted: <?= $e($outbox['accepted']) ?>
                            &middot; Rejected: <?= $e($outbox['rejected']) ?></p>
                        <?php if ($outbox['stale_pending'] > 0) { ?>
                            <p class="text-danger"><?= $e($outbox['stale_pending']) ?> events pending for more than 24 hours
                                (oldest <?= $e($outbox['oldest_pending_at']) ?> UTC). Check the dispatcher cron and the connection.</p>
                        <?php } ?>
                    <?php } ?>
                </div>
            </div>
        </div>
    </div>

    <h3>Integration log</h3>
    <?php if ($log === null) { ?>
        <p class="text-muted">The log is unavailable.</p>
    <?php } else { ?>
        <p>
            Filter:
            <a href="<?= $e($link([])) ?>"<?= $view['log_level'] === null ? ' class="active"' : '' ?>>all</a>
            <?php foreach (['debug', 'info', 'warning', 'error'] as $lvl) { ?>
                &middot; <a href="<?= $e($link(['level' => $lvl])) ?>"<?= $view['log_level'] === $lvl ? ' class="active"' : '' ?>><?= $e($lvl) ?></a>
            <?php } ?>
            &middot; <?= $e($log['total']) ?> entries
        </p>
        <table class="table table-condensed table-striped" id="wagw-log">
            <thead><tr><th>Time (UTC)</th><th>Level</th><th>Message</th><th>Context</th></tr></thead>
            <tbody>
            <?php if ($log['rows'] === []) { ?>
                <tr><td colspan="4" class="text-muted">No log entries.</td></tr>
            <?php } ?>
            <?php foreach ($log['rows'] as $row) { ?>
                <tr>
                    <td><?= $e($row['created_at']) ?></td>
                    <td><?= $e($row['level']) ?></td>
                    <td><?= $e($row['message']) ?></td>
                    <td><code><?= $e($row['context'] ?? '') ?></code></td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
        <?php if ($log['pages'] > 1) { ?>
            <?php $base = $view['log_level'] !== null ? ['level' => $view['log_level']] : []; ?>
            <ul class="pagination" id="wagw-log-pagination">
                <?php if ($log['page'] > 1) { ?>
                    <li><a href="<?= $e($link($base + ['page' => $log['page'] - 1])) ?>">&laquo; Newer</a></li>
                <?php } ?>
                <li class="active"><span>Page <?= $e($log['page']) ?> of <?= $e($log['pages']) ?></span></li>
                <?php if ($log['page'] < $log['pages']) { ?>
                    <li><a href="<?= $e($link($base + ['page' => $log['page'] + 1])) ?>">Older &raquo;</a></li>
                <?php } ?>
            </ul>
        <?php } ?>
    <?php } ?>

    <p class="text-muted small" id="wagw-credit">
        WhatsApp Gateway v<?= $e(\WHMCS\Module\Addon\Wagw\Config::ADDON_VERSION) ?> &middot;
        Developed by <a href="https://slykertech.net" target="_blank" rel="noopener noreferrer">Slyker Tech Web Services</a>
    </p>
</div>
