<?php
/**
 * Checks the browser installers' cron-job helpers without a web server: loads just those functions from each
 * installer and runs them. Usage: php deploy/tests/installer_cron_test.php (exit code 1 on any failure).
 */

$failures = 0;
function check($ok, $what)
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    if (!$ok) { $failures++; }
}

/** Defines the named top-level functions of an installer, under a prefix, without running the installer. */
function load_functions($file, array $names, $prefix)
{
    $src = file_get_contents($file);
    foreach ($names as $n) {
        if (!preg_match('/^function ' . $n . '\(.*?^\}$/ms', $src, $m)) { throw new RuntimeException("$n not found in $file"); }
        $code = $m[0];
        foreach ($names as $other) { $code = preg_replace('/\b' . $other . '\(/', $prefix . $other . '(', $code); }
        eval($code);
    }
}

$common = array('wagw_sh', 'wagw_can_exec', 'wagw_find_bin', 'wagw_php_cli', 'wagw_cron_merge');
load_functions(__DIR__ . '/../wagw-setup.php', array_merge($common, array('wagw_site_domain', 'wagw_setup_cron', 'wagw_cron_install', 'wagw_exec')), 'c_');
load_functions(__DIR__ . '/../wagw-addon-setup.php', $common, 'a_');

foreach (array('c_', 'a_') as $p) {
    $sh = $p . 'wagw_sh';
    $merge = $p . 'wagw_cron_merge';
    check($sh('/home/u/wagw/current/artisan') === '/home/u/wagw/current/artisan', "$p plain path is not quoted");
    check($sh('/home/u/my dir/x') === escapeshellarg('/home/u/my dir/x'), "$p path with a space is quoted");
    check($sh('a%b') === escapeshellarg('a%b'), "$p percent sign is quoted");

    $line = '* * * * * /opt/alt/php84/usr/bin/php /home/u/wagw/current/artisan schedule:run >/dev/null 2>&1 # wagw-central';
    $isOld = function ($l) { return strpos($l, 'schedule:run') !== false && strpos($l, '/wagw/current') !== false; };
    $existing = "MAILTO=\"\"\n# a comment about wagw/current schedule:run stays\n*/5 * * * * /opt/alt/php82/usr/bin/php -q /home/u/whmcsdata/crons/cron.php\n"
        . "* * * * * cd /home/u/wagw/current && /opt/alt/php84/usr/bin/php artisan schedule:run >/dev/null 2>&1\n";
    list($text, $removed) = $merge($existing, $line, '# wagw-central', $isOld);
    check(count($removed) === 1 && strpos($removed[0], '* * * * * cd /home/u/wagw/current') === 0, "$p the old dashboard line is replaced");
    check(strpos($text, 'MAILTO=""') === 0 && strpos($text, '# a comment') !== false && strpos($text, 'whmcsdata/crons/cron.php') !== false, "$p other jobs, settings and comments are kept");
    check(substr_count($text, 'schedule:run >/dev/null') === 1 && substr($text, -strlen($line) - 1) === $line . "\n", "$p exactly one job line, at the end");

    list($text2, $removed2) = $merge($text, $line, '# wagw-central', $isOld);
    check($removed2 === array($line) && $text2 === $text, "$p running it again changes nothing (reported as already present)");

    list($text3, $removed3) = $merge('', $line, '# wagw-central', $isOld);
    check($removed3 === array() && $text3 === $line . "\n", "$p an empty crontab gets just the line");
}

// Dashboard line: plain, and through cagefs_enter_site on an isolated site.
$_SESSION = array('cfg' => array('url' => 'https://wagw-central.example.com'));
$r = c_wagw_setup_cron('/home/u/wagw', false, false);
check($r['status'] === 'manual' && preg_match('#^\* \* \* \* \* .*php(\.exe)?\"? /home/u/wagw/current/artisan schedule:run >/dev/null 2>&1 \# wagw-central$#', $r['line']) === 1, 'dashboard line without isolation: ' . $r['line']);
$r = c_wagw_setup_cron('/home/u/wagw', true, true);
check(preg_match('#^\* \* \* \* \* \S*cagefs_enter_site wagw-central\.example\.com .*php(\.exe)?\"? /home/u/wagw/current/artisan schedule:run >/dev/null 2>&1 \# wagw-central$#', $r['line']) === 1, 'dashboard line on an isolated site: ' . $r['line']);
check($r['status'] === 'manual', 'isolated site without a visible cagefs_enter_site is left to the user: ' . $r['message']);
$_SESSION = array('cfg' => array('url' => 'https://bad host;rm -rf/'));
$r = c_wagw_setup_cron('/home/u/wagw', true, true);
check(strpos($r['line'], 'YOUR-DASHBOARD-DOMAIN') !== false && $r['status'] === 'manual', 'an unusable domain is never written into the line');

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
