<?php
/**
 * WhatsApp Gateway: browser installer and upgrader for the WHMCS addon (no FTP or Terminal needed).
 * Developed by Slyker Tech Web Services (https://slykertech.net).
 *
 * 1. Upload this one file to the WHMCS root folder (the folder with init.php and configuration.php).
 * 2. Open https://<your WHMCS>/wagw-addon-setup.php in your browser.
 * 3. It writes a setup key to your home folder (outside the web root). Open it with cPanel > File Manager and
 *    paste it in: only someone with access to the hosting account can run it.
 * 4. It downloads the addon from the latest GitHub Release of WAGW_REPO, checks it against the release's SHA256SUMS,
 *    installs or replaces modules/addons/wagw, and deletes itself. Upload it again later to upgrade.
 *
 * Settings live in the WHMCS database, so replacing the folder keeps them; WHMCS runs the addon's upgrade step
 * itself when it sees the new version. Written for PHP 7.0+ syntax so an old PHP gets a readable page.
 */

define('WAGW_REPO', 'morebnyemba/wa-whmcs');
define('WAGW_MAX_KEY_ATTEMPTS', 20);
define('WAGW_ADDON_PREFIX', 'modules/addons/wagw/');

error_reporting(E_ALL);
ini_set('display_errors', '0');
@set_time_limit(120);
@ignore_user_abort(true);
umask(022);

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
$NONCE = bin2hex(random_bytes(12));
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-$NONCE'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

/* ------------------------------------------------------------------ paths and session */

function wagw_root() { return rtrim(str_replace('\\', '/', __DIR__), '/'); }
function wagw_addon_dir() { return wagw_root() . '/modules/addons/wagw'; }

function wagw_home()
{
    $candidates = array();
    if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
        $pw = @posix_getpwuid(posix_geteuid());
        if (is_array($pw) && !empty($pw['dir'])) { $candidates[] = $pw['dir']; }
    }
    if (getenv('HOME')) { $candidates[] = getenv('HOME'); }
    if (preg_match('#^(/home\d*/[^/]+)/#', wagw_root() . '/', $m)) { $candidates[] = $m[1]; }
    $candidates[] = dirname(wagw_root());
    foreach ($candidates as $c) {
        if ($c !== '' && is_dir($c) && is_writable($c)) { return rtrim(str_replace('\\', '/', $c), '/'); }
    }
    return rtrim(str_replace('\\', '/', dirname(wagw_root())), '/');
}

/**
 * Where the setup key may live, in order: next to this installer, as a PHP file that exits before printing anything
 * (a browser gets an empty 404; File Manager shows the key), else the home folder. The installer's own folder comes
 * first because it is where the user already is in File Manager; under CloudLinux CageFS the "home" PHP reports
 * is not always the folder the user sees.
 */
function wagw_key_candidates() { return array(wagw_root() . '/wagw-addon-setup.key.php', wagw_home() . '/wagw-addon-setup.key'); }

function wagw_read_key($path)
{
    $s = @file_get_contents($path);
    if ($s === false) { return null; }
    $s = trim(preg_replace('/^<\?php.*?\?>/s', '', $s));
    return preg_match('/^[0-9a-f]{32}$/', $s) ? $s : null;
}

/** Returns array(key path or null, list of errors). Every write is read back, so a failure is never silent. */
function wagw_ensure_key()
{
    // Use the first location that holds a key or can be written. A later location is only used when the earlier
    // ones fail, and stale keys there are removed, so an old key elsewhere (e.g. in a CageFS home) is never reused.
    $errors = array();
    $cands = wagw_key_candidates();
    foreach ($cands as $i => $p) {
        if (is_file($p) && wagw_read_key($p) !== null) {
            foreach (array_slice($cands, $i + 1) as $stale) { if (is_file($stale)) { @unlink($stale); } }
            return array($p, array());
        }
        $key = bin2hex(random_bytes(16));
        $isPhp = substr($p, -4) === '.php';
        $body = $isPhp ? "<?php http_response_code(404); exit; ?>\n" . $key . "\n" : $key . "\n";
        $old = umask(077);
        error_clear_last();
        $ok = @file_put_contents($p, $body);
        $e = error_get_last();
        umask($old);
        if ($ok !== false && wagw_read_key($p) === $key) {
            @chmod($p, $isPhp ? 0644 : 0600);
            foreach (array_slice($cands, $i + 1) as $stale) { if (is_file($stale)) { @unlink($stale); } }
            return array($p, array());
        }
        $errors[] = $p . ': ' . ($e ? $e['message'] : 'not written');
    }
    return array(null, $errors);
}

/** Facts that explain a failed write: which user PHP runs as versus who owns the files, and open_basedir. */
function wagw_write_diagnostics()
{
    $run = function_exists('posix_geteuid') ? posix_geteuid() : null;
    $runName = ($run !== null && function_exists('posix_getpwuid') && ($pw = @posix_getpwuid($run))) ? $pw['name'] : null;
    $owner = @fileowner(__FILE__);
    $ownerName = ($owner !== false && function_exists('posix_getpwuid') && ($pw = @posix_getpwuid($owner))) ? $pw['name'] : null;
    $out = array();
    $out[] = 'PHP runs as: ' . ($runName ?: ($run !== null ? 'uid ' . $run : 'unknown')) . '; this file belongs to: ' . ($ownerName ?: ($owner !== false ? 'uid ' . $owner : 'unknown'));
    if ($run !== null && $owner !== false && $run !== $owner) {
        $out[] = 'PHP is not running as your cPanel user, so it cannot write to your folders. Ask your host to run PHP as your user (LiteSpeed/LSAPI with suEXEC, or PHP-FPM), or switch the PHP handler in cPanel > MultiPHP Manager.';
    }
    $ob = (string) ini_get('open_basedir');
    if ($ob !== '') { $out[] = 'open_basedir: ' . $ob; }
    return $out;
}

function wagw_attempts_file()
{
    global $KEY_PATH;
    return ($KEY_PATH ? dirname($KEY_PATH) : wagw_home()) . '/wagw-addon-setup.attempts';
}

function wagw_is_https()
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') { return true; }
    return isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https';
}

session_name('WAGWADDONSETUP');
session_set_cookie_params(0, '/', '', wagw_is_https(), true);
session_start();
if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(16)); }

/* ------------------------------------------------------------------ helpers */

function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function wagw_fail($msg) { throw new RuntimeException($msg); }

function wagw_rrmdir($dir)
{
    if (is_link($dir)) { if (!@unlink($dir)) { @rmdir($dir); } return; }
    if (is_file($dir)) { @unlink($dir); return; }
    if (!is_dir($dir)) { return; }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $p = $f->getPathname();
        if (is_link($p) || $f->isFile()) { @unlink($p); } else { @rmdir($p); }
    }
    @rmdir($dir);
}

function wagw_http_get($url, $saveTo = null)
{
    if (!function_exists('curl_init')) { wagw_fail('The PHP curl extension is required.'); }
    $ch = curl_init($url);
    $fh = null;
    $opts = array(
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_USERAGENT => 'wagw-addon-setup',
        CURLOPT_HTTPHEADER => array('Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28'),
        CURLOPT_FAILONERROR => true,
    );
    if (defined('CURLOPT_PROTOCOLS')) { $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS; $opts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS; }
    if ($saveTo !== null) {
        $fh = fopen($saveTo, 'wb');
        if (!$fh) { wagw_fail("Cannot write $saveTo"); }
        $opts[CURLOPT_FILE] = $fh;
    } else {
        $opts[CURLOPT_RETURNTRANSFER] = true;
    }
    curl_setopt_array($ch, $opts);
    $res = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($fh) { fclose($fh); }
    if ($res === false) {
        if ($saveTo !== null) { @unlink($saveTo); }
        wagw_fail("Download failed: $url ($err)");
    }
    return $saveTo !== null ? true : (string) $res;
}

function wagw_latest_release()
{
    if (!empty($_SESSION['release']) && $_SESSION['release']['fetched'] > time() - 600) { return $_SESSION['release']; }
    $json = json_decode(wagw_http_get('https://api.github.com/repos/' . WAGW_REPO . '/releases/latest'), true);
    if (!is_array($json) || empty($json['assets'])) { wagw_fail('Could not read the latest release from GitHub.'); }
    $rel = array('tag' => (string) $json['tag_name'], 'zip' => null, 'zip_url' => null, 'sums_url' => null, 'fetched' => time());
    foreach ($json['assets'] as $a) {
        if (preg_match('/^wagw-whmcs-addon-[0-9A-Za-z._-]+\.zip$/', $a['name'])) { $rel['zip'] = $a['name']; $rel['zip_url'] = $a['browser_download_url']; }
        if ($a['name'] === 'SHA256SUMS') { $rel['sums_url'] = $a['browser_download_url']; }
    }
    if (!$rel['zip'] || !$rel['sums_url']) { wagw_fail('The latest release has no addon zip or no SHA256SUMS; refusing to install an unchecked package.'); }
    $_SESSION['release'] = $rel;
    return $rel;
}

function wagw_version_in($dir)
{
    $cfg = $dir . '/lib/Config.php';
    if (!is_file($cfg)) { return null; }
    return preg_match("/ADDON_VERSION\s*=\s*'([^']+)'/", (string) file_get_contents($cfg), $m) ? $m[1] : null;
}

function wagw_admin_path()
{
    // WHMCS lets the admin folder be renamed with $customadminpath in configuration.php.
    $conf = (string) @file_get_contents(wagw_root() . '/configuration.php');
    if (preg_match('/\$customadminpath\s*=\s*[\'"]([A-Za-z0-9_-]+)[\'"]/', $conf, $m)) { return $m[1]; }
    return 'admin';
}

function wagw_is_whmcs_root()
{
    return is_file(wagw_root() . '/init.php') && is_file(wagw_root() . '/configuration.php') && is_dir(wagw_root() . '/modules/addons');
}

/* ------------------------------------------------------------------ checks */

function wagw_preflight()
{
    $rows = array();
    $add = function ($ok, $label, $detail, $fatal = true) use (&$rows) { $rows[] = array($ok ? 'ok' : ($fatal ? 'fail' : 'warn'), $label, $detail); };
    $add(wagw_is_whmcs_root(), 'Uploaded to the WHMCS root', wagw_is_whmcs_root() ? wagw_root() : wagw_root() . ' has no init.php, configuration.php or modules/addons: upload this file next to WHMCS\'s init.php');
    $add(PHP_VERSION_ID >= 80200, 'PHP 8.2 or newer', 'running ' . PHP_VERSION);
    $missing = array();
    foreach (array('zip', 'curl', 'json', 'pdo') as $e) { if (!extension_loaded($e)) { $missing[] = $e; } }
    $add(!$missing, 'PHP extensions', $missing ? 'missing: ' . implode(', ', $missing) : 'zip, curl, json, pdo present');
    $add(is_dir(wagw_root() . '/modules/addons') && is_writable(wagw_root() . '/modules/addons'), 'modules/addons writable', wagw_root() . '/modules/addons');
    $add(is_writable(wagw_home()), 'Home folder writable (setup key)', wagw_home());
    $add(wagw_is_https(), 'Opened over https', wagw_is_https() ? 'yes' : 'no', false);
    return $rows;
}

function wagw_rows_ok(array $rows)
{
    foreach ($rows as $r) { if ($r[0] === 'fail') { return false; } }
    return true;
}

/* ------------------------------------------------------------------ install */

function wagw_install()
{
    $rel = wagw_latest_release();
    $addons = wagw_root() . '/modules/addons';
    $stamp = date('YmdHis');
    $zipPath = wagw_home() . '/' . $rel['zip'];
    $sums = wagw_home() . '/wagw-addon-SHA256SUMS';
    $log = array();

    wagw_http_get($rel['sums_url'], $sums);
    wagw_http_get($rel['zip_url'], $zipPath);
    $expected = null;
    foreach (file($sums, FILE_IGNORE_NEW_LINES) as $line) {
        if (preg_match('/^([0-9a-fA-F]{64})\s+\*?(\S+)$/', trim($line), $m) && $m[2] === $rel['zip']) { $expected = strtolower($m[1]); }
    }
    @unlink($sums);
    if (!$expected) { @unlink($zipPath); wagw_fail('SHA256SUMS has no entry for ' . $rel['zip']); }
    if (!hash_equals($expected, hash_file('sha256', $zipPath))) { @unlink($zipPath); wagw_fail('Checksum mismatch for ' . $rel['zip'] . ': the download was removed. Try again.'); }
    $log[] = $rel['zip'] . ' (' . $rel['tag'] . ') downloaded, SHA-256 verified.';

    // Unpack only modules/addons/wagw/* into a staging folder, entry by entry (no paths outside it).
    $new = $addons . '/.wagw-new-' . $stamp;
    wagw_rrmdir($new);
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) { @unlink($zipPath); wagw_fail('Cannot open ' . $rel['zip']); }
    $count = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));
        if (strpos($name, WAGW_ADDON_PREFIX) !== 0 || substr($name, -1) === '/') { continue; }
        $rest = substr($name, strlen(WAGW_ADDON_PREFIX));
        if ($rest === '' || strpos($rest, '..') !== false || $rest[0] === '/' || preg_match('#(^|/)\.#', $rest) && !preg_match('#(^|/)\.htaccess$#', $rest)) { continue; }
        $target = $new . '/' . $rest;
        if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0755, true)) { $zip->close(); wagw_rrmdir($new); wagw_fail('Cannot create ' . dirname($target)); }
        $data = $zip->getFromIndex($i);
        if ($data === false || file_put_contents($target, $data) === false) { $zip->close(); wagw_rrmdir($new); wagw_fail("Cannot write $target"); }
        $count++;
    }
    $zip->close();
    @unlink($zipPath);
    if (!is_file($new . '/wagw.php') || !is_file($new . '/hooks.php')) { wagw_rrmdir($new); wagw_fail('The zip does not contain modules/addons/wagw/wagw.php.'); }
    $log[] = "$count files unpacked.";

    // Swap folders: the old one is renamed aside first, so WHMCS never sees a half-written module.
    $live = $addons . '/wagw';
    $from = wagw_version_in($live);
    $old = null;
    if (is_dir($live)) {
        $old = $addons . '/.wagw-old-' . $stamp;
        if (!@rename($live, $old)) { wagw_rrmdir($new); wagw_fail("Cannot move the current $live aside (permissions?)."); }
    }
    if (!@rename($new, $live)) {
        if ($old) { @rename($old, $live); }
        wagw_rrmdir($new);
        wagw_fail("Cannot move the new addon into $live; the previous version was put back.");
    }
    if ($old) { wagw_rrmdir($old); }
    if (function_exists('opcache_reset')) { @opcache_reset(); }
    $to = wagw_version_in($live);
    $log[] = $from ? "Upgraded modules/addons/wagw from $from to $to." : "Installed modules/addons/wagw $to.";
    return array('log' => implode("\n", $log), 'from' => $from, 'to' => $to);
}

/* ------------------------------------------------------------------ cron job */

/** Quotes a shell word only when it needs it, so the cron line stays readable. */
function wagw_sh($s)
{
    return preg_match('#^[A-Za-z0-9_./:@+=,-]+$#', (string) $s) ? (string) $s : escapeshellarg((string) $s);
}

/** True when PHP may run commands here (proc_open exists and is not in disable_functions). */
function wagw_can_exec()
{
    if (DIRECTORY_SEPARATOR === '\\' || !function_exists('proc_open')) { return false; }
    $off = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
    return !in_array('proc_open', $off, true);
}

/** The first of these files that exists and can be run, or null. Errors (open_basedir) count as "not there". */
function wagw_find_bin(array $paths)
{
    foreach ($paths as $p) { if (@is_file($p) && @is_executable($p)) { return $p; } }
    return null;
}

/**
 * The command-line PHP of the same version as this page. PHP_BINARY is the web handler (lsphp, php-fpm) here, so
 * look next to it and in the usual CloudLinux alt-php and cPanel EasyApache folders.
 */
function wagw_php_cli()
{
    $v = PHP_MAJOR_VERSION . PHP_MINOR_VERSION;
    $paths = array();
    if (PHP_SAPI === 'cli') { $paths[] = PHP_BINARY; }
    $paths[] = PHP_BINDIR . '/php';
    $paths[] = '/opt/alt/php' . $v . '/usr/bin/php';
    $paths[] = '/opt/cpanel/ea-php' . $v . '/root/usr/bin/php';
    $found = wagw_find_bin($paths);
    return $found ?: '/opt/alt/php' . $v . '/usr/bin/php';
}

/** Runs a shell command with optional input; returns array(exit code, output). Never more than 20 seconds. */
function wagw_exec($cmd, $stdin = null)
{
    $p = @proc_open($cmd, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    if (!is_resource($p)) { return array(-1, 'could not start: ' . $cmd); }
    if ($stdin !== null) { fwrite($pipes[0], $stdin); }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = '';
    $until = microtime(true) + 20;
    while (true) {
        $out .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        $st = proc_get_status($p);
        if (!$st['running']) { $out .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]); break; }
        if (microtime(true) > $until) { proc_terminate($p); fclose($pipes[1]); fclose($pipes[2]); proc_close($p); return array(-1, 'timed out: ' . $cmd); }
        usleep(50000);
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($p);
    return array($st['exitcode'] >= 0 ? $st['exitcode'] : $code, $out);
}

/**
 * The crontab text with $line in place of any line carrying $marker or recognised by $isOld(); comments and other
 * jobs are kept as they are. Returns array(new crontab text, the job lines it replaced).
 */
function wagw_cron_merge($current, $line, $marker, $isOld)
{
    $keep = array();
    $removed = array();
    foreach (preg_split('/\r?\n/', rtrim((string) $current, "\r\n")) as $l) {
        $t = trim($l);
        if ($t !== '' && $t[0] !== '#' && (strpos($l, $marker) !== false || call_user_func($isOld, $l))) { $removed[] = $t; continue; }
        if ($l !== '' || $keep) { $keep[] = $l; }
    }
    $keep[] = $line;
    return array(implode("\n", $keep) . "\n", $removed);
}

/**
 * Adds $line (ending in the comment $marker) to this account's crontab. Lines with the marker, and older lines that
 * $isOld() recognises as running the same job, are replaced, so running the installer again never adds a second
 * copy. Returns array('status' => added|updated|present|manual, 'message' => text).
 */
function wagw_cron_install($line, $marker, $isOld)
{
    if (!wagw_can_exec()) { return array('status' => 'manual', 'message' => 'This server does not let PHP run commands, so add the cron job yourself.'); }
    $crontab = wagw_find_bin(array('/usr/bin/crontab', '/bin/crontab', '/usr/local/bin/crontab'));
    if (!$crontab) { return array('status' => 'manual', 'message' => 'The crontab program is not visible to PHP here, so add the cron job yourself.'); }
    list($code, $out) = wagw_exec(wagw_sh($crontab) . ' -l');
    if ($code !== 0 && stripos($out, 'no crontab') === false) {
        return array('status' => 'manual', 'message' => 'Could not read the cron jobs (' . trim(substr($out, 0, 200)) . '), so add the cron job yourself.');
    }
    list($text, $removed) = wagw_cron_merge($code === 0 ? $out : '', $line, $marker, $isOld);
    if ($removed === array($line)) { return array('status' => 'present', 'message' => 'The cron job was already in place.'); }
    list($code, $out) = wagw_exec(wagw_sh($crontab) . ' -', $text);
    if ($code !== 0) { return array('status' => 'manual', 'message' => 'Could not save the cron jobs (' . trim(substr($out, 0, 200)) . '), so add the cron job yourself.'); }
    list($code, $out) = wagw_exec(wagw_sh($crontab) . ' -l');
    if ($code !== 0 || strpos($out, $line) === false) { return array('status' => 'manual', 'message' => 'The cron job did not stick after saving, so add it yourself.'); }
    return $removed
        ? array('status' => 'updated', 'message' => 'Cron job updated; it replaced: ' . implode(' | ', $removed))
        : array('status' => 'added', 'message' => 'Cron job added (runs every minute).');
}

/**
 * Works out the dispatcher's cron line for this WHMCS folder and, when $auto, adds it to the crontab. The addon lives
 * in the WHMCS web folder, which cron sees as it is even on an isolated site, so no cagefs_enter_site is needed.
 * The marker names the WHMCS folder, so two WHMCS installs in one account each keep their own line.
 */
function wagw_setup_cron($auto)
{
    $script = wagw_addon_dir() . '/cron/dispatch.php';
    $marker = '# wagw-addon ' . wagw_root();
    $line = str_replace('%', '\%', '* * * * * ' . wagw_sh(wagw_php_cli()) . ' -q ' . wagw_sh($script) . ' >/dev/null 2>&1 ' . $marker);
    if (!$auto) { return array('line' => $line, 'status' => 'manual', 'message' => 'Add the cron job yourself.'); }
    try {
        $r = wagw_cron_install($line, $marker, function ($l) use ($script) { return strpos($l, $script) !== false; });
    } catch (Throwable $e) {
        $r = array('status' => 'manual', 'message' => 'Cron setup failed: ' . $e->getMessage());
    }
    $r['line'] = $line;
    return $r;
}

/* ------------------------------------------------------------------ controller */

$error = null;
$result = null;

list($KEY_PATH, $KEY_ERRORS) = wagw_ensure_key();

$action = isset($_POST['action']) ? (string) $_POST['action'] : '';
if ($action !== '' && (!isset($_POST['csrf']) || !hash_equals($_SESSION['csrf'], (string) $_POST['csrf']))) {
    $error = 'The form expired. Please try again.';
    $action = '';
}

if ($action === 'unlock') {
    $attempts = (int) @file_get_contents(wagw_attempts_file());
    $given = isset($_POST['key']) ? trim((string) $_POST['key']) : '';
    if ($attempts >= WAGW_MAX_KEY_ATTEMPTS) {
        $error = 'Too many wrong keys. Delete wagw-addon-setup.attempts from your home folder (File Manager) to try again.';
    } elseif ($KEY_PATH !== null && ($k = wagw_read_key($KEY_PATH)) !== null && hash_equals($k, $given)) {
        session_regenerate_id(true);
        $_SESSION['unlocked'] = true;
        @unlink(wagw_attempts_file());
    } else {
        @file_put_contents(wagw_attempts_file(), (string) ($attempts + 1));
        $error = 'That key does not match the one in ' . basename($KEY_PATH) . '.';
    }
}

$unlocked = !empty($_SESSION['unlocked']);
$selfDeleted = false;
if ($unlocked && $action === 'install') {
    try {
        if (!wagw_rows_ok(wagw_preflight())) { wagw_fail('The server checks failed; fix them and reload.'); }
        $result = wagw_install();
        $result['cron'] = wagw_setup_cron(!empty($_POST['cron_auto']));
        if ($KEY_PATH) { @unlink($KEY_PATH); }
        $selfDeleted = @unlink(__FILE__);
        $_SESSION = array();
        session_destroy();
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$csrf = h(isset($_SESSION['csrf']) ? $_SESSION['csrf'] : '');
$adminUrl = wagw_admin_path() . '/configaddonmods.php';
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="author" content="Slyker Tech Web Services">
<title>WhatsApp Gateway addon setup</title>
<style>
:root{--blue:#1d4ed8;--blue-d:#1e40af;--ink:#0f172a;--muted:#64748b;--line:#e2e8f0;--bg:#f8fafc;--ok:#15803d;--warn:#b45309;--bad:#b91c1c}
*{box-sizing:border-box}body{margin:0;font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:var(--ink);background:var(--bg)}
.wrap{max-width:760px;margin:0 auto;padding:32px 20px}
header{display:flex;align-items:center;gap:12px;margin-bottom:24px}
.logo{width:40px;height:40px;border-radius:10px;background:var(--blue);display:grid;place-items:center;color:#fff;font-weight:700}
h1{font-size:22px;margin:0}h2{font-size:18px;margin:0 0 12px}.sub{color:var(--muted);margin:0}
.card{background:#fff;border:1px solid var(--line);border-radius:12px;padding:24px;margin-bottom:16px}
table{width:100%;border-collapse:collapse;font-size:14px}td{padding:8px 6px;border-top:1px solid var(--line);vertical-align:top}
.b{display:inline-block;min-width:44px;text-align:center;font-size:12px;font-weight:600;border-radius:6px;padding:2px 6px}
.b.ok{background:#dcfce7;color:var(--ok)}.b.warn{background:#ffedd5;color:var(--warn)}.b.fail{background:#fee2e2;color:var(--bad)}
label{display:block;font-weight:600;font-size:14px;margin:14px 0 4px}.hint{color:var(--muted);font-size:13px}
input{width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;font:inherit}input:focus{outline:3px solid #bfdbfe;border-color:var(--blue)}
button,.btn{display:inline-block;text-decoration:none;background:var(--blue);color:#fff;border:0;border-radius:8px;padding:11px 18px;font:inherit;font-weight:600;cursor:pointer;min-height:44px}
button:hover,.btn:hover{background:var(--blue-d)}button.secondary{background:#fff;color:var(--blue);border:1px solid var(--blue)}
textarea{width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;font:13px/1.5 ui-monospace,Consolas,monospace;resize:vertical}
label.check{display:flex;gap:8px;align-items:flex-start;font-weight:400}label.check input{width:auto;margin-top:5px}
.okline{color:var(--ok);font-weight:600}.warnline{color:var(--warn);font-weight:600}
.msg{border-radius:8px;padding:12px 14px;margin-bottom:16px;white-space:pre-wrap}.msg.ok{background:#f0fdf4;border:1px solid #bbf7d0}.msg.bad{background:#fef2f2;border:1px solid #fecaca;color:var(--bad)}
code{background:#f1f5f9;padding:1px 5px;border-radius:4px;font-size:14px;overflow-wrap:anywhere}
ol li{margin-bottom:8px}footer{color:var(--muted);font-size:13px;text-align:center;margin-top:24px}footer a{color:var(--blue)}
</style>
</head>
<body>
<div class="wrap">
<header><div class="logo" aria-hidden="true">W</div><div><h1>WhatsApp Gateway addon setup</h1><p class="sub">Installs or upgrades the WHMCS addon</p></div></header>

<?php if ($error): ?><div class="msg bad" role="alert"><?= h($error) ?></div><?php endif; ?>

<?php if ($result): ?>
  <div class="msg ok" role="status"><?= h($result['log']) ?></div>
  <div class="card">
    <h2><?= $result['from'] ? 'Addon upgraded' : 'Addon installed' ?></h2>
    <p><?= $selfDeleted ? 'This installer and its setup key have been deleted.' : '<strong>Delete wagw-addon-setup.php from the WHMCS folder now</strong> (File Manager); it could not delete itself.' ?></p>
    <h2>Cron job</h2>
    <p class="<?= $result['cron']['status'] === 'manual' ? 'warnline' : 'okline' ?>"><?= h($result['cron']['message']) ?></p>
    <?php if ($result['cron']['status'] === 'manual'): ?><p>Add it in <strong>cPanel &gt; Cron Jobs</strong>: choose <strong>Once Per Minute</strong> and paste this as the command (everything after the five stars), or paste the whole line with <code>crontab -e</code> in Terminal:</p><?php else: ?><p>For reference, this is the line in your crontab. If cPanel &gt; Cron Jobs shows an older line for the same dispatch.php, delete it.</p><?php endif; ?>
    <textarea id="cron-line" readonly rows="3" spellcheck="false"><?= h($result['cron']['line']) ?></textarea>
    <p><button type="button" class="secondary" data-copy="cron-line">Copy</button></p>
    <p class="hint">It sends queued WHMCS events and the heartbeat. Once the addon is configured, the dashboard's Monitoring page shows this installation's heartbeat within two minutes.</p>
    <?php if ($result['from']): ?>
      <p>Your settings are kept. Open the addon once in the WHMCS admin area so WHMCS runs its upgrade step.</p>
      <p><a class="btn" href="<?= h($adminUrl) ?>">Open Addon Modules</a></p>
    <?php else: ?>
    <h2>Next steps (WHMCS_SETUP.md has the detail)</h2>
    <ol>
      <li>Add the client custom fields <strong>WhatsApp number</strong> (text) and <strong>WhatsApp updates</strong> (tick box), if you have not yet.</li>
      <li>In <a href="<?= h($adminUrl) ?>">System Settings &gt; Addon Modules</a>, find <strong>WhatsApp Gateway</strong>, click <strong>Activate</strong>, then <strong>Configure</strong>: paste the Central URL (<code>https://wagw-central.credible.host</code>), the installation ID and the secrets from the dashboard's Settings &gt; Installations, and the two custom field IDs. Tick Access Control for your admin role.</li>
      <li>Open <strong>Addons &gt; WhatsApp Gateway</strong> and click <strong>Test Connection</strong>.</li>
      <li>Check the cron job above is in place; until the addon is configured, it just reports <code>not_configured</code>.</li>
    </ol>
    <?php endif; ?>
  </div>

<?php elseif (!$unlocked): ?>
  <div class="card">
    <h2>Unlock the installer</h2>
    <?php if ($KEY_PATH === null): ?>
      <div class="msg bad" role="alert">The installer could not create its setup key, so it cannot be unlocked.<?php foreach (array_merge($KEY_ERRORS, wagw_write_diagnostics()) as $line): ?>

<?= h($line) ?><?php endforeach; ?></div>
      <p>Fix the cause above, then reload this page.</p>
    <?php elseif (substr($KEY_PATH, -4) === '.php'): ?>
    <p>To prove you control this hosting account, open <strong>cPanel &gt; File Manager</strong>, go to the folder this installer is in
      (<code><?= h(dirname($KEY_PATH)) ?></code>) and open <code><?= h(basename($KEY_PATH)) ?></code> with <strong>Edit</strong> or <strong>View</strong>.
      The key is the line of 32 letters and digits under the first line. Paste it here.
      <span class="hint">Click <strong>Reload</strong> in File Manager if you don't see the file. Opened in a browser it shows nothing, so the key stays private.</span></p>
    <?php else: ?>
    <p>To prove you control this hosting account, open <strong>cPanel &gt; File Manager</strong>, click <strong>Home</strong> (top left) and open
      <code><?= h(basename($KEY_PATH)) ?></code> (in <code><?= h(dirname($KEY_PATH)) ?></code>). Click <strong>Reload</strong> if you don't see it. Paste its contents here.</p>
    <?php endif; ?>
    <?php if ($KEY_PATH !== null): ?>
    <form method="post" autocomplete="off">
      <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="unlock">
      <label for="key">Setup key</label><input id="key" name="key" required spellcheck="false" autofocus>
      <p><button type="submit">Unlock</button></p>
    </form>
    <?php endif; ?>
  </div>

<?php else: $rows = wagw_preflight(); $rel = null; $relErr = null;
      try { $rel = wagw_latest_release(); } catch (Throwable $e) { $relErr = $e->getMessage(); }
      $installed = wagw_version_in(wagw_addon_dir()); ?>
  <div class="card">
    <h2>Server checks</h2>
    <table><?php foreach ($rows as $r): ?><tr><td><span class="b <?= $r[0] ?>"><?= strtoupper($r[0]) ?></span></td><td><?= h($r[1]) ?></td><td><?= h($r[2]) ?></td></tr><?php endforeach; ?>
      <tr><td><span class="b <?= $rel ? 'ok' : 'fail' ?>"><?= $rel ? 'OK' : 'FAIL' ?></span></td><td>Latest release</td><td><?= $rel ? h($rel['tag'] . ' (' . $rel['zip'] . ')') : h($relErr) ?></td></tr>
      <tr><td><span class="b ok">INFO</span></td><td>Installed addon</td><td><?= $installed ? h($installed) : 'not installed' ?></td></tr>
    </table>
  </div>
  <?php if (wagw_rows_ok($rows) && $rel): ?>
  <div class="card">
    <h2><?= $installed ? 'Upgrade the addon' : 'Install the addon' ?></h2>
    <p><?= $installed
        ? 'Replaces modules/addons/wagw with ' . h($rel['tag']) . '. Settings are stored in WHMCS, so they are kept; events already queued in the outbox stay queued.'
        : 'Installs modules/addons/wagw from ' . h($rel['tag']) . '. You activate and configure it in WHMCS afterwards.' ?></p>
    <form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="install">
      <label class="check"><input type="checkbox" name="cron_auto" value="1" checked> Add the cron job for me <span class="hint">(runs the dispatcher every minute; replaces an older line for the same file)</span></label>
      <p><button type="submit"><?= $installed ? 'Upgrade to ' . h($rel['tag']) : 'Install ' . h($rel['tag']) ?></button></p></form>
  </div>
  <?php endif; ?>
<?php endif; ?>

<footer>Developed by <a href="https://slykertech.net" rel="noopener">Slyker Tech Web Services</a></footer>
</div>
<script nonce="<?= h($NONCE) ?>">
document.querySelectorAll('[data-copy]').forEach(function (b) {
  b.addEventListener('click', function () {
    var t = document.getElementById(b.getAttribute('data-copy'));
    var done = function () { b.textContent = 'Copied'; };
    if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(t.value).then(done, function () { t.select(); }); }
    else { t.select(); try { if (document.execCommand('copy')) { done(); } } catch (e) {} }
  });
});
</script>
</body>
</html>
