<?php
/**
 * WAGW host capability check (task T-01, FR-20).
 *
 * Inspects the cPanel account that will host the central messaging app and reports, in plain
 * language and as JSON, every fact the architecture depends on (ADR-001, ADR-003, ADR-011, §3.2, §10.1).
 * Single file, no dependencies, PHP 7.0+ syntax so it still reports on hosts with an old default CLI PHP.
 * Nothing secret is ever written to the report.
 *
 * USAGE (run over SSH or cPanel Terminal, from the account that will host the app)
 *   php hostcheck.php --cli                         CLI checks: PHP, extensions, limits, network, disk, binaries
 *   php hostcheck.php --cli --db-host=localhost --db-name=cpuser_wagw --db-user=cpuser_wagw
 *                                                   + database checks (password: env HOSTCHECK_DB_PASSWORD, else prompt)
 *   php hostcheck.php --cli --whmcs-url=https://whmcs2.example.com
 *                                                   + reachability of other hosts (comma-separated)
 *
 * WEB SAPI + "finish request" probe (decides ADR-003 inline-after-ack):
 *   1. Copy this file into the messaging subdomain's document root (temporarily).
 *   2. php hostcheck.php --web-token               creates .hostcheck.token.php next to the file (valid 60 min)
 *   3. php hostcheck.php --cli --web-url=https://messages.example.com/hostcheck.php
 *   4. Delete hostcheck.php and .hostcheck.*.php from the document root afterwards.
 *
 * CRON probe (decides cron interval and whether runs of ~55 s survive; §10.1, R-2):
 *   Add a cPanel cron job:   * * * * *  /path/to/php /path/to/hostcheck.php --cron-probe >/dev/null 2>&1
 *   Wait 10+ minutes, then:  php hostcheck.php --cron-report      (also included in --cli automatically)
 *   Remove the cron job afterwards.
 *
 * AFTER DEPLOY (T-02), docroot exposure test (ADR-011):
 *   php hostcheck.php --cli --app-url=https://messages.example.com
 *
 * OTHER FLAGS
 *   --out=FILE      where to write the JSON report (default: $HOME/hostcheck-report-YYYYmmdd-His.json)
 *   --json          print only the JSON report to stdout
 *   --count-inodes  count files under $HOME (slow on big accounts; capped at 60 s)
 *   --strict        exit 1 when any check FAILs (default: exit 0 once the report is produced)
 *   --help
 */

define('HC_VERSION', '1.0.0');
define('HC_PHP_MIN', '8.3.0');                  // Laravel 13 minimum (composer: php ^8.3); WHMCS 9.1 supports 8.3, recommends 8.4
define('HC_GRAPH_URL', 'https://graph.facebook.com/v27.0/');
define('HC_TOKEN_FILE', __DIR__ . '/.hostcheck.token.php');
define('HC_MARKER_FILE', __DIR__ . '/.hostcheck.marker.php');
define('HC_PHP_GUARD', "<?php exit; ?>\n");      // makes the token/marker files unreadable over HTTP

// Laravel 13 server requirements [VERIFY against laravel.com/docs/deployment] + project needs.
$HC_REQUIRED_EXT = array('ctype', 'curl', 'dom', 'fileinfo', 'filter', 'hash', 'json', 'mbstring', 'openssl',
    'pcre', 'pdo', 'pdo_mysql', 'session', 'sodium', 'tokenizer', 'xml');
$HC_RECOMMENDED_EXT = array('intl', 'bcmath', 'zip', 'zlib');
// Functions the design relies on, and why.
$HC_FUNCTIONS = array(
    'proc_open' => 'mysqldump for wagw:backup (§10.6)',
    'set_time_limit' => 'runner time budget (ADR-003)',
    'ignore_user_abort' => 'inline-after-ack webhook processing (ADR-003)',
    'symlink' => 'atomic release switch (ADR-011)',
    'putenv' => 'Laravel env handling',
    'fastcgi_finish_request' => 'inline-after-ack on PHP-FPM (ADR-003), web SAPI only',
    'litespeed_finish_request' => 'inline-after-ack on LiteSpeed (ADR-003), web SAPI only',
);

// ---------------------------------------------------------------------------------------------
// Entry point
// ---------------------------------------------------------------------------------------------
if (PHP_SAPI !== 'cli') {
    hc_web_main();
    exit;
}
exit(hc_cli_main($argv));

// ---------------------------------------------------------------------------------------------
// Result collection
// ---------------------------------------------------------------------------------------------
function hc_add(&$results, $section, $name, $status, $value, $note = '')
{
    $results[] = array('section' => $section, 'check' => $name, 'status' => $status,
        'value' => $value, 'note' => $note);
}

function hc_find(array $results, $section, $name)
{
    foreach ($results as $r) {
        if ($r['section'] === $section && $r['check'] === $name) {
            return $r;
        }
    }
    return null;
}

// ---------------------------------------------------------------------------------------------
// CLI
// ---------------------------------------------------------------------------------------------
function hc_parse_args(array $argv)
{
    $known = array('cli', 'json', 'strict', 'help', 'web-token', 'cron-probe', 'cron-report', 'count-inodes',
        'db-host', 'db-port', 'db-name', 'db-user', 'web-url', 'app-url', 'whmcs-url', 'out');
    $opts = array();
    for ($i = 1; $i < count($argv); $i++) {
        $a = $argv[$i];
        if (strpos($a, '--') !== 0) {
            return array(null, "Unexpected argument: $a");
        }
        $a = substr($a, 2);
        $eq = strpos($a, '=');
        $key = $eq === false ? $a : substr($a, 0, $eq);
        $val = $eq === false ? true : substr($a, $eq + 1);
        if (!in_array($key, $known, true)) {
            return array(null, "Unknown option: --$key");
        }
        $opts[$key] = $val;
    }
    return array($opts, null);
}

function hc_cli_main(array $argv)
{
    list($opts, $err) = hc_parse_args($argv);
    if ($err !== null || isset($opts['help'])) {
        if ($err !== null) {
            fwrite(STDERR, $err . "\n\n");
        }
        fwrite($err !== null ? STDERR : STDOUT, hc_usage());
        return $err !== null ? 2 : 0;
    }
    if (isset($opts['web-token'])) {
        return hc_cmd_web_token();
    }
    if (isset($opts['cron-probe'])) {
        return hc_cmd_cron_probe();
    }
    if (isset($opts['cron-report'])) {
        $results = array();
        hc_check_cron($results);
        echo hc_render_human($results, array());
        return 0;
    }

    $results = array();
    $context = array();
    hc_check_environment($results, $context);
    hc_check_php($results);
    hc_check_extensions($results);
    hc_check_limits($results);
    hc_check_functions($results);
    hc_check_binaries($results, $context);
    hc_check_network($results, $opts);
    hc_check_disk($results, $context, isset($opts['count-inodes']));
    hc_check_database($results, $opts);
    hc_check_cron($results);
    hc_check_web($results, $opts);
    hc_check_exposure($results, $opts);

    $report = hc_build_report($results, $context);
    $outFile = isset($opts['out']) && is_string($opts['out']) ? $opts['out'] : hc_default_report_path();
    $written = @file_put_contents($outFile, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    if ($written !== false) {
        @chmod($outFile, 0600);
    }

    if (isset($opts['json'])) {
        echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    } else {
        echo hc_render_human($results, $report);
        echo "\nJSON report: " . ($written !== false ? $outFile : "NOT written (could not write $outFile)") . "\n";
    }
    if (isset($opts['strict']) && $report['summary']['FAIL'] > 0) {
        return 1;
    }
    return 0;
}

function hc_usage()
{
    $src = file_get_contents(__FILE__);
    if (preg_match('#/\*\*(.*?)\*/#s', $src, $m)) {
        return preg_replace('/^\s*\* ?/m', '', trim($m[1])) . "\n";
    }
    return "php hostcheck.php --cli\n";
}

function hc_home()
{
    $home = getenv('HOME');
    if (!$home && function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
        $pw = @posix_getpwuid(posix_geteuid());
        $home = isset($pw['dir']) ? $pw['dir'] : '';
    }
    if (!$home) {
        $home = getenv('USERPROFILE');
    }
    return $home ? rtrim($home, '/\\') : sys_get_temp_dir();
}

function hc_default_report_path()
{
    return hc_home() . DIRECTORY_SEPARATOR . 'hostcheck-report-' . date('Ymd-His') . '.json';
}

function hc_is_windows()
{
    return DIRECTORY_SEPARATOR === '\\';
}

function hc_fn_usable($fn)
{
    if (!function_exists($fn)) {
        return false;
    }
    $disabled = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
    return !in_array(strtolower($fn), $disabled, true);
}

function hc_shell($cmd)
{
    if (!hc_fn_usable('proc_open')) {
        return null;
    }
    $p = @proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    if (!is_resource($p)) {
        return null;
    }
    $out = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($p);
    return array('code' => $code, 'out' => trim((string) $out));
}

function hc_bytes($v)
{
    $v = trim((string) $v);
    if ($v === '' || $v === '-1') {
        return -1;
    }
    $n = (float) $v;
    switch (strtolower(substr($v, -1))) {
        case 'g': $n *= 1024;
        // no break
        case 'm': $n *= 1024;
        // no break
        case 'k': $n *= 1024;
    }
    return (int) $n;
}

function hc_human_bytes($b)
{
    if ($b < 0) {
        return 'unlimited';
    }
    $u = array('B', 'KB', 'MB', 'GB', 'TB');
    $i = 0;
    while ($b >= 1024 && $i < 4) {
        $b /= 1024;
        $i++;
    }
    return round($b, 1) . ' ' . $u[$i];
}

// ---------------------------------------------------------------------------------------------
// Checks
// ---------------------------------------------------------------------------------------------
function hc_check_environment(&$r, &$ctx)
{
    $ctx['hostname'] = php_uname('n');
    $ctx['os'] = php_uname('s') . ' ' . php_uname('r');
    $ctx['user'] = function_exists('get_current_user') ? get_current_user() : '';
    $ctx['home'] = hc_home();

    $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
    $cpanel = @is_dir('/usr/local/cpanel') || @is_dir($ctx['home'] . '/.cpanel');
    $cloudlinux = @file_exists('/etc/cloudlinux-release') || @file_exists('/proc/lve/list');
    $litespeed = @is_dir('/usr/local/lsws');

    hc_add($r, 'environment', 'os', 'INFO', $ctx['os'], 'Host ' . $ctx['hostname'] . ', user ' . $ctx['user']);
    hc_add($r, 'environment', 'cpanel_detected', $cpanel ? 'PASS' : 'INFO', $cpanel ? 'yes' : 'no',
        $cpanel ? '' : 'Not a cPanel account (fine for a local smoke test)');
    hc_add($r, 'environment', 'running_as_root', 'INFO', $isRoot ? 'yes' : 'no',
        $isRoot ? 'Root: a worker tier would be possible, but the design does not need one'
                : 'No root: matches the shared-hosting assumption (no daemons; cron only)');
    hc_add($r, 'environment', 'cloudlinux_lve', 'INFO', $cloudlinux ? 'yes' : 'no',
        $cloudlinux ? 'CloudLinux LVE limits apply (CPU, memory, entry processes, I/O). Check them in cPanel > Resource Usage' : '');
    hc_add($r, 'environment', 'litespeed_installed', 'INFO', $litespeed ? 'yes' : 'unknown (confirm in web mode)', '');
}

function hc_check_php(&$r)
{
    $ok = version_compare(PHP_VERSION, HC_PHP_MIN, '>=');
    hc_add($r, 'php', 'cli_version', $ok ? 'PASS' : 'FAIL', PHP_VERSION,
        $ok ? 'Binary: ' . PHP_BINARY
            : 'This CLI PHP is below ' . HC_PHP_MIN . '. Check "PHP binaries found" below for a newer one to use in cron (ADR-001)');
    hc_add($r, 'php', 'cli_binary', 'INFO', PHP_BINARY, 'Use the path of a PHP >= ' . HC_PHP_MIN . ' binary in every cron line');
    hc_add($r, 'php', 'ini_file', 'INFO', (string) php_ini_loaded_file(), '');
}

function hc_check_extensions(&$r)
{
    global $HC_REQUIRED_EXT, $HC_RECOMMENDED_EXT;
    $missing = array();
    foreach ($HC_REQUIRED_EXT as $e) {
        if (!extension_loaded($e)) {
            $missing[] = $e;
        }
    }
    hc_add($r, 'extensions', 'required_cli', $missing ? 'FAIL' : 'PASS',
        $missing ? 'missing: ' . implode(', ', $missing) : 'all ' . count($HC_REQUIRED_EXT) . ' present',
        $missing ? 'Enable them in cPanel > Select PHP Version / MultiPHP INI Editor (web and CLI can differ)' : '');
    $missingRec = array();
    foreach ($HC_RECOMMENDED_EXT as $e) {
        if (!extension_loaded($e)) {
            $missingRec[] = $e;
        }
    }
    hc_add($r, 'extensions', 'recommended_cli', $missingRec ? 'WARN' : 'PASS',
        $missingRec ? 'missing: ' . implode(', ', $missingRec) : 'all present',
        $missingRec ? 'intl improves phone/number formatting; zip and zlib help backups' : '');
}

function hc_check_limits(&$r)
{
    $mem = hc_bytes(ini_get('memory_limit'));
    $memStatus = ($mem < 0 || $mem >= 256 * 1048576) ? 'PASS' : ($mem >= 128 * 1048576 ? 'WARN' : 'FAIL');
    hc_add($r, 'limits', 'memory_limit_cli', $memStatus, hc_human_bytes($mem), 'Runner target: under 128 MB; 256 MB recommended');

    $met = (int) ini_get('max_execution_time');
    hc_add($r, 'limits', 'max_execution_time_cli', ($met === 0 || $met >= 60) ? 'PASS' : 'WARN',
        $met === 0 ? 'unlimited' : $met . ' s', 'Runner budget is 45 s; the cron probe shows whether the host kills longer runs');

    foreach (array('upload_max_filesize', 'post_max_size') as $k) {
        $v = hc_bytes(ini_get($k));
        hc_add($r, 'limits', $k, ($v < 0 || $v >= 16 * 1048576) ? 'PASS' : 'WARN', hc_human_bytes($v),
            'Dashboard media replies need 16 MB (CLI value; confirm in web mode)');
    }
    $ob = (string) ini_get('open_basedir');
    hc_add($r, 'limits', 'open_basedir', 'INFO', $ob === '' ? 'none' : $ob,
        $ob === '' ? '' : 'The app, storage and releases must all sit inside these paths');
    hc_add($r, 'limits', 'date_timezone', 'INFO', ini_get('date.timezone') ?: '(unset, defaults to UTC)',
        'The app stores UTC regardless');
}

function hc_check_functions(&$r)
{
    global $HC_FUNCTIONS;
    $disabled = trim((string) ini_get('disable_functions'));
    hc_add($r, 'functions', 'disable_functions', 'INFO', $disabled === '' ? 'none' : $disabled, '');
    foreach ($HC_FUNCTIONS as $fn => $why) {
        if ($fn === 'fastcgi_finish_request' || $fn === 'litespeed_finish_request') {
            continue; // only meaningful in the web SAPI; see the web section
        }
        $ok = hc_fn_usable($fn);
        $status = $ok ? 'PASS' : ($fn === 'proc_open' || $fn === 'symlink' ? 'WARN' : 'FAIL');
        hc_add($r, 'functions', $fn, $status, $ok ? 'available' : 'disabled or missing', 'Needed for: ' . $why);
    }
}

function hc_which($name)
{
    $dirs = explode(PATH_SEPARATOR, (string) getenv('PATH'));
    $dirs = array_merge($dirs, array('/usr/bin', '/usr/local/bin', '/bin', '/opt/cpanel/composer/bin'));
    $exts = hc_is_windows() ? array('.exe', '.bat', '.cmd', '') : array('');
    foreach (array_unique($dirs) as $d) {
        if ($d === '') {
            continue;
        }
        foreach ($exts as $e) {
            $p = rtrim($d, '/\\') . DIRECTORY_SEPARATOR . $name . $e;
            if (@is_file($p) && @is_executable($p)) {
                return $p;
            }
        }
    }
    return null;
}

function hc_check_binaries(&$r, &$ctx)
{
    $wanted = array(
        'mysqldump' => array('WARN', 'Nightly backup (§10.6). Without it, wagw:backup needs a PHP fallback'),
        'mysql' => array('INFO', 'Restore drill'),
        'openssl' => array('INFO', 'Backup encryption (PHP sodium is the fallback)'),
        'gzip' => array('INFO', 'Backup compression (PHP zlib is the fallback)'),
        'composer' => array('INFO', 'Only needed if deploying with .cpanel.yml instead of a CI-built artifact'),
        'git' => array('INFO', 'Only needed for cPanel Git Version Control deploys'),
    );
    foreach ($wanted as $bin => $meta) {
        $p = hc_which($bin);
        hc_add($r, 'binaries', $bin, $p ? 'PASS' : $meta[0], $p ?: 'not found', $meta[1]);
    }

    // PHP binaries a cron line could use (cPanel EA4, CloudLinux alt-php, generic).
    $candidates = array_merge(
        (array) @glob('/opt/cpanel/ea-php*/root/usr/bin/php'),
        (array) @glob('/opt/alt/php*/usr/bin/php'),
        (array) @glob('/usr/local/bin/ea-php*'),
        array('/usr/local/bin/php', '/usr/bin/php', PHP_BINARY)
    );
    $found = array();
    foreach (array_unique(array_filter($candidates)) as $bin) {
        if (!@is_file($bin) || !@is_executable($bin)) {
            continue;
        }
        $ver = null;
        $res = hc_shell(escapeshellarg($bin) . ' -n -r ' . escapeshellarg('echo PHP_VERSION;'));
        if ($res !== null && $res['code'] === 0 && preg_match('/^\d+\.\d+\.\d+/', $res['out'])) {
            $ver = $res['out'];
        }
        $found[$bin] = $ver;
    }
    $best = null;
    foreach ($found as $bin => $ver) {
        if ($ver !== null && version_compare($ver, HC_PHP_MIN, '>=') && ($best === null || version_compare($ver, $found[$best], '>'))) {
            $best = $bin;
        }
    }
    $list = array();
    foreach ($found as $bin => $ver) {
        $list[] = $bin . ' (' . ($ver ?: 'version unknown') . ')';
    }
    hc_add($r, 'binaries', 'php_binaries_found', $best ? 'PASS' : (version_compare(PHP_VERSION, HC_PHP_MIN, '>=') ? 'PASS' : 'FAIL'),
        $list ? implode('; ', $list) : 'none found besides the current one',
        $best ? 'Use this for cron: ' . $best : 'No PHP >= ' . HC_PHP_MIN . ' binary identified for cron');
    $ctx['cron_php'] = $best ?: PHP_BINARY;
}

function hc_http($url, $timeout = 15, $headers = array())
{
    if (!function_exists('curl_init')) {
        return array('error' => 'curl extension missing', 'code' => 0, 'time' => 0, 'body' => '', 'date' => null, 'ssl_ok' => null);
    }
    $respHeaders = array();
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'wagw-hostcheck/' . HC_VERSION,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respHeaders) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($line);
        },
    ));
    $body = curl_exec($ch);
    $res = array(
        'code' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
        'time' => round((float) curl_getinfo($ch, CURLINFO_TOTAL_TIME), 3),
        'body' => $body === false ? '' : (string) $body,
        'error' => $body === false ? curl_error($ch) : null,
        'date' => isset($respHeaders['date']) ? $respHeaders['date'] : null,
        'ssl_ok' => curl_getinfo($ch, CURLINFO_SSL_VERIFYRESULT) === 0,
    );
    curl_close($ch);
    return $res;
}

function hc_check_network(&$r, $opts)
{
    $res = hc_http(HC_GRAPH_URL, 15);
    if ($res['error'] !== null) {
        $tls = stripos($res['error'], 'SSL') !== false || stripos($res['error'], 'certificate') !== false;
        hc_add($r, 'network', 'graph_facebook_https', 'FAIL', $res['error'],
            $tls ? 'TLS verification failed: PHP has no CA bundle (set curl.cainfo / openssl.cafile in php.ini, or ask the host). Never disable verification'
                 : 'The central app cannot reach Meta. Ask the host to allow outbound HTTPS to graph.facebook.com');
    } else {
        // Any HTTP answer (typically 400 with a JSON error, since no token is sent) proves reachability.
        hc_add($r, 'network', 'graph_facebook_https', 'PASS', 'HTTP ' . $res['code'] . ' in ' . $res['time'] . ' s',
            'TLS verified; an error status is expected without a token');
        if ($res['date']) {
            $skew = time() - strtotime($res['date']);
            hc_add($r, 'network', 'clock_skew_vs_meta', abs($skew) <= 60 ? 'PASS' : (abs($skew) <= 300 ? 'WARN' : 'FAIL'),
                $skew . ' s', 'HMAC signing tolerates +/-300 s (ADR-005); keep it well under that');
        }
    }
    if (isset($opts['whmcs-url']) && is_string($opts['whmcs-url'])) {
        foreach (array_filter(array_map('trim', explode(',', $opts['whmcs-url']))) as $u) {
            $res = hc_http($u, 15);
            hc_add($r, 'network', 'reach ' . $u, $res['error'] === null ? 'PASS' : 'FAIL',
                $res['error'] === null ? 'HTTP ' . $res['code'] . ' in ' . $res['time'] . ' s' : $res['error'],
                'Central app to WHMCS External API (ADR-008)');
        }
    }
}

function hc_check_disk(&$r, $ctx, $countInodes)
{
    $home = $ctx['home'];
    $free = @disk_free_space($home);
    $total = @disk_total_space($home);
    // Year-one estimate: 3 releases (~210 MB) + DB (~4 GB/yr) + media (~1 GB) + 7 daily compressed dumps.
    $need = 6 * 1073741824;
    if ($free === false) {
        hc_add($r, 'disk', 'filesystem_free', 'WARN', 'unknown', 'Check cPanel > Disk Usage');
    } else {
        hc_add($r, 'disk', 'filesystem_free', $free >= $need ? 'PASS' : ($free >= $need / 3 ? 'WARN' : 'FAIL'),
            hc_human_bytes($free) . ' free of ' . hc_human_bytes($total),
            'Year one needs about 6 GB (DB counts toward the cPanel quota). On shared hosting the account QUOTA, not the filesystem, is the real limit');
    }
    $q = hc_is_windows() ? null : hc_shell('quota -s 2>&1');
    if ($q !== null && $q['out'] !== '') {
        hc_add($r, 'disk', 'account_quota', 'INFO', preg_replace('/\s+/', ' ', $q['out']), 'Raw output of quota -s');
    } else {
        hc_add($r, 'disk', 'account_quota', 'WARN', 'not readable here', 'Read disk and inode quota in cPanel > Statistics');
    }
    $di = hc_is_windows() ? null : hc_shell('df -i ' . escapeshellarg($home) . ' 2>&1');
    if ($di !== null && $di['code'] === 0) {
        hc_add($r, 'disk', 'filesystem_inodes', 'INFO', preg_replace('/\s+/', ' ', $di['out']),
            'Filesystem view. Laravel with 3 releases needs about 35,000 inodes (ADR-001)');
    } else {
        hc_add($r, 'disk', 'filesystem_inodes', 'WARN', 'not readable here',
            'Check the inode limit in cPanel > Statistics; the app needs about 35,000 (ADR-001, R-11)');
    }
    if ($countInodes) {
        $count = 0;
        $start = microtime(true);
        $capped = false;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($home, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($it as $unused) {
            $count++;
            if (($count & 1023) === 0 && microtime(true) - $start > 60) {
                $capped = true;
                break;
            }
        }
        hc_add($r, 'disk', 'inodes_used_in_home', 'INFO', ($capped ? '>= ' : '') . number_format($count),
            'Compare with the account inode limit shown in cPanel');
    }
}

function hc_check_database(&$r, $opts)
{
    if (!isset($opts['db-user']) || !isset($opts['db-name'])) {
        hc_add($r, 'database', 'connection', 'SKIP', 'no credentials given',
            'Create an empty database + user in cPanel > MySQL Databases, then re-run with --db-host --db-name --db-user');
        return;
    }
    if (!extension_loaded('pdo_mysql')) {
        hc_add($r, 'database', 'connection', 'FAIL', 'pdo_mysql missing', '');
        return;
    }
    $pass = getenv('HOSTCHECK_DB_PASSWORD');
    if ($pass === false) {
        if (function_exists('stream_isatty') && @stream_isatty(STDIN)) {
            fwrite(STDOUT, 'DB password for ' . $opts['db-user'] . ' (input is visible): ');
            $pass = rtrim((string) fgets(STDIN), "\r\n");
        } else {
            $pass = '';
        }
    }
    $host = isset($opts['db-host']) && is_string($opts['db-host']) ? $opts['db-host'] : 'localhost';
    $port = isset($opts['db-port']) && is_string($opts['db-port']) ? (int) $opts['db-port'] : 3306;
    $dsn = 'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $opts['db-name'] . ';charset=utf8mb4';
    try {
        $pdo = new PDO($dsn, $opts['db-user'], $pass, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5));
    } catch (Exception $e) {
        hc_add($r, 'database', 'connection', 'FAIL', 'cannot connect', hc_redact($e->getMessage(), $pass));
        return;
    }
    hc_add($r, 'database', 'connection', 'PASS', $opts['db-user'] . '@' . $host . '/' . $opts['db-name'], '');

    $ver = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
    $isMaria = stripos($ver, 'mariadb') !== false;
    preg_match('/^(\d+\.\d+\.\d+)/', $ver, $m);
    $num = isset($m[1]) ? $m[1] : '0.0.0';
    if ($isMaria) {
        $st = version_compare($num, '10.6.0', '>=') ? 'PASS' : (version_compare($num, '10.3.0', '>=') ? 'WARN' : 'FAIL');
    } else {
        $st = version_compare($num, '8.0.0', '>=') ? 'PASS' : (version_compare($num, '5.7.8', '>=') ? 'WARN' : 'FAIL');
    }
    hc_add($r, 'database', 'server_version', $st, $ver,
        'Target MySQL 8.0+ / MariaDB 10.6+. Older still works (leases avoid SKIP LOCKED) but review ADR-002');

    // Feature probe on a throwaway table.
    $t = 'hc_probe_' . bin2hex(random_bytes(4));
    try {
        $pdo->exec("CREATE TABLE `$t` (id INT AUTO_INCREMENT PRIMARY KEY, doc JSON NULL, body TEXT, FULLTEXT KEY ft (body))
                    ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        hc_add($r, 'database', 'innodb_json_fulltext_utf8mb4', 'PASS', 'supported', 'Needed by the schema in §7.1');
        $pdo->exec("INSERT INTO `$t` (doc, body) VALUES ('{\"a\":1}', 'probe')");
        $pdo->beginTransaction();
        try {
            $pdo->query("SELECT id FROM `$t` FOR UPDATE SKIP LOCKED")->fetchAll();
            hc_add($r, 'database', 'skip_locked', 'INFO', 'supported', 'Not required: the design uses leases');
        } catch (Exception $e) {
            hc_add($r, 'database', 'skip_locked', 'INFO', 'not supported', 'Not required: the design uses leases');
        }
        $pdo->rollBack();
    } catch (Exception $e) {
        hc_add($r, 'database', 'innodb_json_fulltext_utf8mb4', 'FAIL', 'not supported', hc_redact($e->getMessage(), $pass));
    }
    try {
        $pdo->exec("DROP TABLE IF EXISTS `$t`");
    } catch (Exception $e) {
        hc_add($r, 'database', 'cleanup', 'WARN', "could not drop $t", 'Drop it manually in phpMyAdmin');
    }

    $lock = $pdo->query("SELECT GET_LOCK('wagw_hostcheck', 0)")->fetchColumn();
    $pdo->query("SELECT RELEASE_LOCK('wagw_hostcheck')");
    hc_add($r, 'database', 'get_lock', $lock == 1 ? 'PASS' : 'FAIL', $lock == 1 ? 'works' : 'failed',
        'Single-runner guard (ADR-003)');

    $vars = array();
    foreach ($pdo->query("SHOW VARIABLES WHERE Variable_name IN ('max_allowed_packet','innodb_ft_min_token_size','ft_min_word_len','sql_mode','time_zone','wait_timeout','max_user_connections','character_set_server')") as $row) {
        $vars[$row[0]] = $row[1];
    }
    $map = isset($vars['max_allowed_packet']) ? (int) $vars['max_allowed_packet'] : 0;
    hc_add($r, 'database', 'max_allowed_packet', $map >= 16 * 1048576 ? 'PASS' : 'WARN', hc_human_bytes($map),
        'Webhook payloads and dumps; 16 MB or more recommended');
    if (isset($vars['innodb_ft_min_token_size'])) {
        hc_add($r, 'database', 'innodb_ft_min_token_size', 'INFO', $vars['innodb_ft_min_token_size'],
            'Shorter words are not found by message search');
    }
    if (isset($vars['max_user_connections'])) {
        $muc = (int) $vars['max_user_connections'];
        hc_add($r, 'database', 'max_user_connections', ($muc === 0 || $muc >= 10) ? 'PASS' : 'WARN', $muc === 0 ? 'unlimited' : (string) $muc,
            'Web requests + runner + polling share this');
    }
    hc_add($r, 'database', 'sql_mode', 'INFO', isset($vars['sql_mode']) ? $vars['sql_mode'] : '?', 'Laravel sets strict mode per connection');

    $grants = array();
    try {
        foreach ($pdo->query('SHOW GRANTS FOR CURRENT_USER()') as $row) {
            $grants[] = $row[0];
        }
    } catch (Exception $e) {
        $grants = array();
    }
    $g = strtoupper(implode(' ', $grants));
    $needed = array('SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'DROP', 'INDEX', 'REFERENCES', 'LOCK TABLES');
    $missing = array();
    if (strpos($g, 'ALL PRIVILEGES') === false) {
        foreach ($needed as $p) {
            if (strpos($g, $p) === false) {
                $missing[] = $p;
            }
        }
    }
    hc_add($r, 'database', 'privileges', $missing ? 'WARN' : 'PASS', $missing ? 'missing: ' . implode(', ', $missing) : 'sufficient',
        $missing ? 'Grant ALL PRIVILEGES on this database in cPanel > MySQL Databases (migrations, FKs, mysqldump)' : '');
}

function hc_redact($msg, $secret)
{
    return $secret !== '' ? str_replace($secret, '***', $msg) : $msg;
}

// ---------------------------------------------------------------------------------------------
// Cron probe
// ---------------------------------------------------------------------------------------------
function hc_cron_log()
{
    return hc_home() . DIRECTORY_SEPARATOR . '.hostcheck-cron.log';
}

function hc_cmd_cron_probe()
{
    $log = hc_cron_log();
    $id = bin2hex(random_bytes(4));
    $start = microtime(true);
    $mem = memory_get_usage(true);
    file_put_contents($log, json_encode(array('id' => $id, 'ev' => 'start', 't' => $start, 'php' => PHP_VERSION, 'bin' => PHP_BINARY)) . "\n", FILE_APPEND | LOCK_EX);
    // Stay alive ~55 s, like the real runner (45 s budget + slack), to see whether the host kills it.
    while (microtime(true) - $start < 55) {
        sleep(5);
        file_put_contents($log, json_encode(array('id' => $id, 'ev' => 'tick', 't' => microtime(true))) . "\n", FILE_APPEND | LOCK_EX);
    }
    file_put_contents($log, json_encode(array('id' => $id, 'ev' => 'end', 't' => microtime(true), 'mem' => $mem)) . "\n", FILE_APPEND | LOCK_EX);
    return 0;
}

function hc_check_cron(&$r)
{
    $log = hc_cron_log();
    if (!is_file($log)) {
        hc_add($r, 'cron', 'probe', 'SKIP', 'no probe data yet',
            'Add the cron line printed at the end, wait 10 minutes, then run --cron-report');
        return;
    }
    $runs = array();
    foreach (file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $e = json_decode($line, true);
        if (!is_array($e) || !isset($e['id'])) {
            continue;
        }
        if (!isset($runs[$e['id']])) {
            $runs[$e['id']] = array('start' => null, 'last' => null, 'end' => null, 'php' => null);
        }
        if ($e['ev'] === 'start') {
            $runs[$e['id']]['start'] = $e['t'];
            $runs[$e['id']]['php'] = isset($e['php']) ? $e['php'] : null;
        }
        $runs[$e['id']]['last'] = $e['t'];
        if ($e['ev'] === 'end') {
            $runs[$e['id']]['end'] = $e['t'];
        }
    }
    $starts = array();
    $completed = 0;
    $killed = 0;
    $killedAt = null;
    $longest = 0;
    $phpSeen = array();
    $now = microtime(true);
    $latestStart = 0;
    foreach ($runs as $run) {
        $latestStart = max($latestStart, (float) $run['start']);
    }
    foreach ($runs as $run) {
        if ($run['start'] === null) {
            continue;
        }
        $starts[] = $run['start'];
        $longest = max($longest, $run['last'] - $run['start']);
        if ($run['php']) {
            $phpSeen[$run['php']] = true;
        }
        if ($run['end'] !== null) {
            $completed++;
        } elseif ($run['start'] < $latestStart || $now - $run['last'] > 30) {
            // unfinished and either a later run already started, or it has been silent too long
            $killed++;
            $dur = $run['last'] - $run['start'];
            $killedAt = $killedAt === null ? $dur : min($killedAt, $dur);
        }
    }
    sort($starts);
    $gaps = array();
    for ($i = 1; $i < count($starts); $i++) {
        $gaps[] = $starts[$i] - $starts[$i - 1];
    }
    if (count($starts) < 3) {
        hc_add($r, 'cron', 'probe', 'WARN', count($starts) . ' run(s) recorded', 'Let the probe run at least 10 minutes');
        return;
    }
    sort($gaps);
    $median = $gaps[(int) floor(count($gaps) / 2)];
    $interval = (int) round($median / 60);
    hc_add($r, 'cron', 'interval', $interval <= 1 ? 'PASS' : ($interval <= 5 ? 'WARN' : 'FAIL'),
        'about every ' . max(1, $interval) . ' min (median gap ' . round($median) . ' s over ' . count($starts) . ' runs)',
        $interval <= 1 ? 'Latency targets of §3.2 (3 min) hold'
                       : 'Use the slower row of §3.2 (12 min at 5-minute cron); see R-2');
    hc_add($r, 'cron', 'runs_survive_55s', $killed === 0 ? 'PASS' : 'FAIL',
        $completed . ' completed, ' . $killed . ' killed, longest ' . round($longest) . ' s',
        $killed === 0 ? 'The 45 s runner budget is safe' : 'Host killed a run after about ' . (int) $killedAt . ' s: set WAGW_RUNNER_BUDGET_SECONDS well below that');
    hc_add($r, 'cron', 'php_version_in_cron', 'INFO', implode(', ', array_keys($phpSeen)), 'PHP that cron actually ran');
}

// ---------------------------------------------------------------------------------------------
// Web SAPI probe
// ---------------------------------------------------------------------------------------------
function hc_cmd_web_token()
{
    $token = bin2hex(random_bytes(24));
    $data = array('token' => $token, 'expires' => time() + 3600);
    if (@file_put_contents(HC_TOKEN_FILE, HC_PHP_GUARD . json_encode($data)) === false) {
        fwrite(STDERR, 'Cannot write ' . HC_TOKEN_FILE . "\n");
        return 1;
    }
    @chmod(HC_TOKEN_FILE, 0600);
    echo "Web token written to " . HC_TOKEN_FILE . " (valid 60 min; unreadable over HTTP).\n";
    echo "Now run: php " . basename(__FILE__) . " --cli --web-url=https://YOUR-SUBDOMAIN/" . basename(__FILE__) . "\n";
    return 0;
}

function hc_read_token()
{
    $raw = @file_get_contents(HC_TOKEN_FILE);
    if ($raw === false) {
        return null;
    }
    $data = json_decode(substr($raw, strlen(HC_PHP_GUARD)), true);
    if (!is_array($data) || !isset($data['token'], $data['expires']) || $data['expires'] < time()) {
        return null;
    }
    return $data['token'];
}

function hc_web_main()
{
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    $token = hc_read_token();
    $given = isset($_GET['token']) ? (string) $_GET['token'] : '';
    if ($token === null || !hash_equals($token, $given)) {
        http_response_code(404);
        header('Content-Type: text/plain');
        echo "Not found\n";
        return;
    }
    header('Content-Type: application/json');
    if (isset($_GET['probe']) && $_GET['probe'] === 'finish') {
        hc_web_finish_probe();
        return;
    }
    global $HC_REQUIRED_EXT;
    $missing = array();
    foreach ($HC_REQUIRED_EXT as $e) {
        if (!extension_loaded($e)) {
            $missing[] = $e;
        }
    }
    echo json_encode(array(
        'php_version' => PHP_VERSION,
        'sapi' => PHP_SAPI,
        'server_software' => isset($_SERVER['SERVER_SOFTWARE']) ? $_SERVER['SERVER_SOFTWARE'] : '',
        'https' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'document_root' => isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : '',
        'script_dir' => __DIR__,
        'missing_required_extensions' => $missing,
        'memory_limit' => ini_get('memory_limit'),
        'max_execution_time' => ini_get('max_execution_time'),
        'upload_max_filesize' => ini_get('upload_max_filesize'),
        'post_max_size' => ini_get('post_max_size'),
        'fastcgi_finish_request' => hc_fn_usable('fastcgi_finish_request'),
        'litespeed_finish_request' => hc_fn_usable('litespeed_finish_request'),
        'ignore_user_abort' => hc_fn_usable('ignore_user_abort'),
        'user' => function_exists('get_current_user') ? get_current_user() : '',
    ), JSON_UNESCAPED_SLASHES);
}

function hc_web_finish_probe()
{
    @unlink(HC_MARKER_FILE);
    if (hc_fn_usable('ignore_user_abort')) {
        ignore_user_abort(true);
    }
    $body = json_encode(array('probe' => 'finish', 'sent_at' => microtime(true)));
    header('Content-Length: ' . strlen($body));
    header('Connection: close');
    echo $body;
    $method = 'flush';
    if (hc_fn_usable('fastcgi_finish_request')) {
        fastcgi_finish_request();
        $method = 'fastcgi_finish_request';
    } elseif (hc_fn_usable('litespeed_finish_request')) {
        litespeed_finish_request();
        $method = 'litespeed_finish_request';
    } else {
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
    }
    sleep(3); // simulated "process after ack"
    file_put_contents(HC_MARKER_FILE, HC_PHP_GUARD . json_encode(array('method' => $method, 'written_at' => microtime(true))));
}

function hc_check_web(&$r, $opts)
{
    if (!isset($opts['web-url']) || !is_string($opts['web-url'])) {
        hc_add($r, 'web', 'web_sapi', 'SKIP', 'not tested',
            'Copy this file to the subdomain docroot, run --web-token, then --web-url=... (decides ADR-003)');
        return;
    }
    $token = hc_read_token();
    if ($token === null) {
        hc_add($r, 'web', 'web_sapi', 'FAIL', 'no valid token', 'Run --web-token first (from the directory holding the web copy)');
        return;
    }
    $base = $opts['web-url'] . (strpos($opts['web-url'], '?') === false ? '?' : '&') . 'token=' . rawurlencode($token);
    $res = hc_http($base, 20);
    $info = $res['error'] === null ? json_decode($res['body'], true) : null;
    if (!is_array($info)) {
        hc_add($r, 'web', 'web_sapi', 'FAIL', $res['error'] ?: ('HTTP ' . $res['code']), 'Could not read the web probe; check the URL and that the token file sits next to the web copy');
        return;
    }
    $ok = version_compare($info['php_version'], HC_PHP_MIN, '>=');
    hc_add($r, 'web', 'php_version_web', $ok ? 'PASS' : 'FAIL', $info['php_version'] . ' (' . $info['sapi'] . ')',
        $ok ? '' : 'Set PHP ' . HC_PHP_MIN . '+ for the subdomain in cPanel > MultiPHP Manager');
    hc_add($r, 'web', 'server_software', 'INFO', $info['server_software'], 'Docroot: ' . $info['document_root']);
    hc_add($r, 'web', 'https', $info['https'] ? 'PASS' : 'FAIL', $info['https'] ? 'yes' : 'no', 'AutoSSL must cover the subdomain');
    hc_add($r, 'web', 'required_extensions_web', $info['missing_required_extensions'] ? 'FAIL' : 'PASS',
        $info['missing_required_extensions'] ? 'missing: ' . implode(', ', $info['missing_required_extensions']) : 'all present', '');
    hc_add($r, 'web', 'limits_web', 'INFO', 'memory ' . $info['memory_limit'] . ', max_exec ' . $info['max_execution_time']
        . ' s, upload ' . $info['upload_max_filesize'] . ', post ' . $info['post_max_size'], '');

    // Finish-request probe: the response must arrive before the 3 s "processing" ends, and the marker must appear afterwards.
    @unlink(HC_MARKER_FILE);
    $t0 = microtime(true);
    $pr = hc_http($base . '&probe=finish', 20);
    $elapsed = microtime(true) - $t0;
    sleep(5);
    $marker = @file_get_contents(HC_MARKER_FILE);
    $m = $marker !== false ? json_decode(substr($marker, strlen(HC_PHP_GUARD)), true) : null;
    @unlink(HC_MARKER_FILE);
    if ($pr['error'] !== null) {
        hc_add($r, 'web', 'inline_after_ack', 'FAIL', $pr['error'], '');
    } elseif ($elapsed < 2.0 && is_array($m)) {
        hc_add($r, 'web', 'inline_after_ack', 'PASS', 'works via ' . $m['method'] . ' (response in ' . round($elapsed, 2) . ' s)',
            $m['method'] === 'flush'
                ? 'ADR-003: works only through Content-Length + Connection: close + flush (no finish_request function); T-14 must use that technique'
                : 'ADR-003: webhooks can be processed right after the 200; inbound p95 about 15 s');
    } else {
        hc_add($r, 'web', 'inline_after_ack', 'WARN',
            'response took ' . round($elapsed, 2) . ' s; background work ' . (is_array($m) ? 'ran' : 'did not run'),
            'ADR-003 falls back to cron-only processing; inbound p95 becomes about 75 s (§3.2)');
    }
}

function hc_check_exposure(&$r, $opts)
{
    if (!isset($opts['app-url']) || !is_string($opts['app-url'])) {
        hc_add($r, 'exposure', 'docroot_exposure', 'SKIP', 'not tested', 'After T-02 deploy, re-run with --app-url=https://messages.example.com');
        return;
    }
    $base = rtrim($opts['app-url'], '/');
    $bad = array();
    foreach (array('/.env', '/storage/logs/laravel.log', '/composer.json', '/.git/config', '/../.env') as $p) {
        $res = hc_http($base . $p, 10);
        if ($res['error'] === null && $res['code'] >= 200 && $res['code'] < 300) {
            $bad[] = $p . ' (HTTP ' . $res['code'] . ')';
        }
    }
    hc_add($r, 'exposure', 'docroot_exposure', $bad ? 'FAIL' : 'PASS', $bad ? 'EXPOSED: ' . implode(', ', $bad) : 'no sensitive path served',
        $bad ? 'The subdomain docroot must be the app public/ directory (ADR-011). Fix before going live' : '');
}

// ---------------------------------------------------------------------------------------------
// Report
// ---------------------------------------------------------------------------------------------
function hc_build_report(array $results, array $ctx)
{
    $summary = array('PASS' => 0, 'WARN' => 0, 'FAIL' => 0, 'INFO' => 0, 'SKIP' => 0);
    foreach ($results as $x) {
        $summary[$x['status']]++;
    }
    return array(
        'tool' => 'wagw-hostcheck',
        'version' => HC_VERSION,
        'generated_at' => gmdate('c'),
        'host' => array('hostname' => $ctx['hostname'], 'os' => $ctx['os'], 'user' => $ctx['user']),
        'summary' => $summary,
        'verdict' => $summary['FAIL'] > 0 ? 'blocked' : ($summary['WARN'] > 0 ? 'ok_with_warnings' : 'ok'),
        'impact' => hc_impact($results),
        'cron_lines' => hc_cron_lines($ctx),
        'results' => $results,
    );
}

/** Translate findings into consequences for the architecture document. */
function hc_impact(array $results)
{
    $out = array();
    $st = function ($s, $c) use ($results) {
        $x = hc_find($results, $s, $c);
        return $x ? $x['status'] : 'SKIP';
    };
    if ($st('php', 'cli_version') === 'FAIL' && $st('binaries', 'php_binaries_found') === 'FAIL') {
        $out[] = 'ADR-001 blocked: no PHP ' . HC_PHP_MIN . '+ available. Ask the host to enable it (WHMCS 9.1 needs it too).';
    }
    if ($st('extensions', 'required_cli') === 'FAIL' || $st('web', 'required_extensions_web') === 'FAIL') {
        $out[] = 'ADR-001: enable the missing PHP extensions before T-02.';
    }
    if ($st('network', 'graph_facebook_https') === 'FAIL') {
        $out[] = 'Blocker: no outbound HTTPS to Meta; the whole design depends on it.';
    }
    $w = $st('web', 'inline_after_ack');
    if ($w === 'PASS') {
        $out[] = 'ADR-003: inline-after-ack available; keep the 15 s inbound target.';
    } elseif ($w !== 'SKIP') {
        $out[] = 'ADR-003: no inline-after-ack; inbound latency target becomes 75 s (cron-only).';
    }
    $c = $st('cron', 'interval');
    if ($c === 'WARN' || $c === 'FAIL') {
        $out[] = '§3.2/§10.1: cron slower than 1 minute; use the 12-minute notification latency row (R-2).';
    }
    if ($st('cron', 'runs_survive_55s') === 'FAIL') {
        $out[] = 'ADR-003: host kills long cron runs; lower WAGW_RUNNER_BUDGET_SECONDS.';
    }
    if ($st('functions', 'proc_open') !== 'PASS' || $st('binaries', 'mysqldump') !== 'PASS') {
        $out[] = '§10.6: mysqldump not usable from PHP; wagw:backup needs its PDO-based fallback (T-22).';
    }
    if ($st('functions', 'symlink') !== 'PASS') {
        $out[] = 'ADR-011: no symlink(); deploy in place with artisan down/up instead of release symlinks.';
    }
    if ($st('database', 'server_version') === 'WARN') {
        $out[] = 'ADR-002: database below MySQL 8 / MariaDB 10.6; design still works (leases), re-check JSON and FULLTEXT behaviour.';
    }
    if ($st('database', 'server_version') === 'FAIL' || $st('database', 'innodb_json_fulltext_utf8mb4') === 'FAIL') {
        $out[] = 'ADR-002 blocked: database too old for the §7.1 schema.';
    }
    if ($st('disk', 'filesystem_free') === 'FAIL') {
        $out[] = 'R-11: not enough disk for year one; shorten retention (§7.6) or raise the quota.';
    }
    if ($st('exposure', 'docroot_exposure') === 'FAIL') {
        $out[] = 'ADR-011 violated: sensitive files are served. Fix the subdomain document root now.';
    }
    if (!$out) {
        $out[] = 'No finding so far changes the architecture. Finish the SKIPped checks (database, cron probe, web probe) before T-02.';
    }
    return $out;
}

function hc_cron_lines(array $ctx)
{
    $php = isset($ctx['cron_php']) ? $ctx['cron_php'] : PHP_BINARY;
    return array(
        'probe_now' => '* * * * * ' . $php . ' ' . __FILE__ . ' --cron-probe >/dev/null 2>&1',
        'central_runner_after_T02' => '* * * * * cd ' . hc_home() . '/wagw/current && ' . $php . ' artisan schedule:run >/dev/null 2>&1',
    );
}

function hc_render_human(array $results, $report)
{
    $icon = array('PASS' => '[ OK ]', 'WARN' => '[WARN]', 'FAIL' => '[FAIL]', 'INFO' => '[INFO]', 'SKIP' => '[SKIP]');
    $out = "WAGW host check " . HC_VERSION . "  (" . gmdate('Y-m-d H:i') . " UTC)\n";
    $section = null;
    foreach ($results as $x) {
        if ($x['section'] !== $section) {
            $section = $x['section'];
            $out .= "\n== " . strtoupper($section) . " ==\n";
        }
        $out .= sprintf("%s %-30s %s\n", $icon[$x['status']], $x['check'], $x['value']);
        if ($x['note'] !== '') {
            $out .= str_repeat(' ', 39) . '-> ' . $x['note'] . "\n";
        }
    }
    if ($report) {
        $s = $report['summary'];
        $out .= "\n== SUMMARY ==\n";
        $out .= sprintf("%d pass, %d warn, %d fail, %d skipped. Verdict: %s\n", $s['PASS'], $s['WARN'], $s['FAIL'], $s['SKIP'], $report['verdict']);
        $out .= "\n== IMPACT ON THE ARCHITECTURE ==\n";
        foreach ($report['impact'] as $line) {
            $out .= " - " . $line . "\n";
        }
        $out .= "\n== CRON LINES ==\n";
        foreach ($report['cron_lines'] as $k => $line) {
            $out .= " " . $k . ":\n   " . $line . "\n";
        }
    }
    return $out;
}
