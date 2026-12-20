<?php
/**
 * WhatsApp Gateway: browser installer and upgrader for the central dashboard (cPanel, no Terminal needed).
 * Developed by Slyker Tech Web Services (https://slykertech.net).
 *
 * 1. Upload this one file to the subdomain's document root (e.g. ~/wagw-central.credible.host/).
 * 2. Open https://<subdomain>/wagw-setup.php in your browser.
 * 3. It writes a setup key to your home folder (outside the web root). Open it with cPanel > File Manager and
 *    paste it in: only someone with access to the hosting account can run the installer.
 * 4. Follow the steps. The app is installed to ~/wagw (outside the web root, as releases/, shared/, current),
 *    the web folder gets a small front controller, and this file deletes itself when it is done.
 *    Upload it again later to upgrade to the newest release.
 *
 * Downloads come from the GitHub Releases of WAGW_REPO and are checked against the release's SHA256SUMS.
 * Written for PHP 7.0+ syntax so an old PHP gets a readable "PHP 8.3+ needed" page instead of a parse error.
 */

define('WAGW_REPO', 'morebnyemba/wa-whmcs');
define('WAGW_KEEP_RELEASES', 3);
define('WAGW_MAX_KEY_ATTEMPTS', 20);
// Test-only: lets the database name `:sqlite:` make a SQLite trial install. Leave false on a real server.
define('WAGW_ALLOW_SQLITE', false);

error_reporting(E_ALL);
ini_set('display_errors', '0');
@set_time_limit(300);
@ignore_user_abort(true);
// The web server reads files as a different user from the account (cPanel), so web files must be world-readable
// (0644/0755). Only secrets are private: shared/.env and the setup key are written 0600.
umask(022);

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
$NONCE = bin2hex(random_bytes(12));
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-$NONCE'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

/* ------------------------------------------------------------------ paths and session */

function wagw_home()
{
    $candidates = array();
    if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
        $pw = @posix_getpwuid(posix_geteuid());
        if (is_array($pw) && !empty($pw['dir'])) { $candidates[] = $pw['dir']; }
    }
    if (getenv('HOME')) { $candidates[] = getenv('HOME'); }
    $docroot = wagw_docroot();
    if (preg_match('#^(/home\d*/[^/]+)/#', $docroot . '/', $m)) { $candidates[] = $m[1]; }
    $candidates[] = dirname($docroot);
    foreach ($candidates as $c) {
        if ($c !== '' && is_dir($c) && is_writable($c)) { return rtrim(str_replace('\\', '/', $c), '/'); }
    }
    return rtrim(str_replace('\\', '/', dirname($docroot)), '/');
}

function wagw_docroot()
{
    return rtrim(str_replace('\\', '/', __DIR__), '/');
}

/**
 * Where the setup key may live, in order: next to this installer, as a PHP file that exits before printing anything
 * (a browser gets an empty 404; File Manager shows the key), else the home folder. The installer's own folder comes
 * first because it is where the user already is in File Manager; under CloudLinux CageFS the "home" PHP reports
 * is not always the folder the user sees.
 */
function wagw_key_candidates() { return array(wagw_docroot() . '/wagw-setup.key.php', wagw_home() . '/wagw-setup.key'); }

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
    return ($KEY_PATH ? dirname($KEY_PATH) : wagw_home()) . '/wagw-setup.attempts';
}

function wagw_is_https()
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') { return true; }
    return isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https';
}

session_name('WAGWSETUP');
session_set_cookie_params(0, '/', '', wagw_is_https(), true);
session_start();
if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(16)); }

/* ------------------------------------------------------------------ small helpers */

function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

function wagw_post($k, $d = '') { return isset($_POST[$k]) ? trim((string) $_POST[$k]) : $d; }

function wagw_app_dir()
{
    return isset($_SESSION['app_dir']) ? $_SESSION['app_dir'] : wagw_home() . '/wagw';
}

function wagw_fail($msg) { throw new RuntimeException($msg); }

function wagw_is_windows() { return DIRECTORY_SEPARATOR === '\\'; }

function wagw_mkdir($dir)
{
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) { wagw_fail("Cannot create folder $dir"); }
}

function wagw_rrmdir($dir)
{
    // A link (or a Windows junction) is removed itself: never walk into it and delete what it points to.
    if (is_link($dir) || (wagw_is_windows() && @readlink($dir) !== false)) { if (!@unlink($dir)) { @rmdir($dir); } return; }
    if (is_file($dir)) { @unlink($dir); return; }
    if (!is_dir($dir)) { return; }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $p = $f->getPathname();
        if (is_link($p) || $f->isFile()) { @unlink($p); } else { @rmdir($p); }
    }
    @rmdir($dir);
}

/** Folders 0755 and files 0644 under $dir, so the web server can read them. Links are left alone. */
function wagw_fix_perms($dir)
{
    @chmod($dir, 0755);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        $p = $f->getPathname();
        if (is_link($p)) { continue; }
        @chmod($p, $f->isDir() ? 0755 : 0644);
    }
}

/** Asks the live site for a page and a stylesheet, so a broken web-server setup is reported, not hidden. */
function wagw_self_test($url)
{
    $out = array();
    $checks = array('/up' => 'the app answers', '/assets/app.css' => 'styles load', '/login' => 'addresses without index.php work');
    foreach ($checks as $path => $what) {
        $ch = curl_init(rtrim($url, '/') . $path);
        curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10, CURLOPT_USERAGENT => 'wagw-setup'));
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $err = curl_error($ch);
        curl_close($ch);
        // A stylesheet must really be CSS: an HTML page with 200 means the app answered in its place.
        $ok = $code === 200 && (substr($path, -4) !== '.css' || stripos($type, 'css') !== false);
        $out[] = array($ok, $path, $what, $code ? "HTTP $code" . ($type !== '' ? " ($type)" : '') : $err);
    }
    return $out;
}

/** Directory link: a symlink; on Windows (local testing only) falls back to a junction. */
function wagw_link_dir($target, $link)
{
    if (@symlink($target, $link)) { return; }
    if (wagw_is_windows()) {
        $abs = $target;
        if (!preg_match('#^([A-Za-z]:|/)#', $abs)) { $abs = dirname($link) . '/' . $target; }
        @exec('cmd /c mklink /J ' . escapeshellarg(str_replace('/', '\\', $link)) . ' ' . escapeshellarg(str_replace('/', '\\', $abs)), $o, $rc);
        if (is_dir($link)) { return; }
    }
    wagw_fail("Cannot create the link $link -> $target (symlink() disabled or not allowed on this host)");
}

/** File link: a symlink; on Windows falls back to a hard link. */
function wagw_link_file($target, $link)
{
    if (@symlink($target, $link)) { return; }
    if (wagw_is_windows() && @link($target, $link)) { return; }
    wagw_fail("Cannot create the link $link -> $target");
}

/** Atomically points $app/current at releases/<name>. */
function wagw_switch_current($app, $name)
{
    $tmp = $app . '/current.tmp';
    wagw_rrmdir($tmp);
    wagw_link_dir('releases/' . $name, $tmp);
    if (!@rename($tmp, $app . '/current')) {
        if (wagw_is_windows()) { wagw_rrmdir($app . '/current'); if (@rename($tmp, $app . '/current')) { return; } }
        wagw_fail('Cannot switch ' . $app . '/current');
    }
}

function wagw_current_release($app)
{
    $c = $app . '/current';
    if (is_link($c)) { return basename((string) readlink($c)); }
    if (is_dir($c)) { $r = realpath($c); return $r ? basename($r) : null; }
    return null;
}

function wagw_http_get($url, $saveTo = null, $accept = 'application/vnd.github+json')
{
    if (!function_exists('curl_init')) { wagw_fail('The PHP curl extension is required.'); }
    $ch = curl_init($url);
    $fh = null;
    $opts = array(
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 240,
        CURLOPT_USERAGENT => 'wagw-setup',
        CURLOPT_HTTPHEADER => array('Accept: ' . $accept, 'X-GitHub-Api-Version: 2022-11-28'),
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
    $rel = array('tag' => (string) $json['tag_name'], 'pkg' => null, 'pkg_url' => null, 'sums_url' => null, 'fetched' => time());
    foreach ($json['assets'] as $a) {
        if (preg_match('/^wagw-central-[0-9A-Za-z._-]+\.tar\.gz$/', $a['name'])) { $rel['pkg'] = $a['name']; $rel['pkg_url'] = $a['browser_download_url']; }
        if ($a['name'] === 'SHA256SUMS') { $rel['sums_url'] = $a['browser_download_url']; }
    }
    if (!$rel['pkg'] || !$rel['sums_url']) { wagw_fail('The latest release has no central package or no SHA256SUMS; refusing to install an unchecked package.'); }
    $_SESSION['release'] = $rel;
    return $rel;
}

function wagw_env_quote($value)
{
    $value = (string) $value;
    if ($value === '') { return ''; }
    if (strpos($value, "'") === false) { return "'" . $value . "'"; }
    return '"' . str_replace(array('\\', '"', '$'), array('\\\\', '\\"', '\\$'), $value) . '"';
}

function wagw_write_env($example, $target, array $values)
{
    if (file_exists($target)) { wagw_fail("$target already exists; refusing to overwrite it."); }
    $out = array();
    foreach (file($example, FILE_IGNORE_NEW_LINES) as $line) {
        if (preg_match('/^([A-Z][A-Z0-9_]*)=/', $line, $m) && array_key_exists($m[1], $values)) {
            $line = $m[1] . '=' . wagw_env_quote($values[$m[1]]);
        }
        $out[] = $line;
    }
    $old = umask(077);
    $ok = file_put_contents($target, implode(PHP_EOL, $out) . PHP_EOL);
    umask($old);
    if ($ok === false) { wagw_fail("Cannot write $target"); }
    @chmod($target, 0600);
}

/** Boots the Laravel app in $rel and runs artisan commands in-process (no exec() needed). Returns output text. */
function wagw_artisan($rel, array $commands, $after = null)
{
    $prev = getcwd();
    chdir($rel);
    require $rel . '/vendor/autoload.php';
    $app = require $rel . '/bootstrap/app.php';
    $kernel = $app->make('Illuminate\Contracts\Console\Kernel');
    $kernel->bootstrap();
    $log = '';
    foreach ($commands as $c) {
        $code = $kernel->call($c[0], isset($c[1]) ? $c[1] : array());
        $log .= '$ php artisan ' . $c[0] . "\n" . trim($kernel->output()) . "\n";
        if ($code !== 0 && empty($c[2])) { chdir($prev); wagw_fail("php artisan {$c[0]} failed:\n" . $log); }
    }
    if ($after) { $log .= call_user_func($after, $app); }
    chdir($prev);
    return $log;
}

/* ------------------------------------------------------------------ checks */

function wagw_preflight()
{
    $rows = array();
    $add = function ($ok, $label, $detail, $fatal = true) use (&$rows) { $rows[] = array($ok ? 'ok' : ($fatal ? 'fail' : 'warn'), $label, $detail); };
    $add(PHP_VERSION_ID >= 80300, 'PHP 8.3 or newer', 'running ' . PHP_VERSION . ' (cPanel > MultiPHP Manager to change)');
    $exts = array('ctype', 'curl', 'dom', 'fileinfo', 'filter', 'hash', 'mbstring', 'openssl', 'pdo', 'session', 'tokenizer', 'xml', 'pdo_mysql', 'phar', 'zlib');
    $missing = array();
    foreach ($exts as $e) { if (!extension_loaded($e)) { $missing[] = $e; } }
    $add(!$missing, 'PHP extensions', $missing ? 'missing: ' . implode(', ', $missing) . ' (cPanel > Select PHP Version / MultiPHP INI)' : 'all present');
    $add(defined('PASSWORD_ARGON2ID'), 'Argon2id password hashing', defined('PASSWORD_ARGON2ID') ? 'available' : 'PHP was built without Argon2 (ask your host)');
    $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    $add(!in_array('symlink', $disabled, true), 'symlink() allowed', in_array('symlink', $disabled, true) ? 'disabled in php.ini (ask your host to allow it)' : 'yes');
    $home = wagw_home();
    $add(is_writable($home), 'Home folder writable', $home);
    $add(is_writable(wagw_docroot()), 'Web folder writable', wagw_docroot());
    $mem = (string) ini_get('memory_limit');
    $bytes = (int) $mem * (stripos($mem, 'G') !== false ? 1073741824 : (stripos($mem, 'M') !== false ? 1048576 : 1));
    $add($mem === '-1' || $bytes >= 128 * 1048576, 'memory_limit', $mem . ' (128M or more recommended)', false);
    $add(wagw_is_https(), 'Opened over https', wagw_is_https() ? 'yes' : 'no: the database password will cross the network unencrypted. Run AutoSSL first if you can.', false);
    $free = @disk_free_space($home);
    $add($free === false || $free > 200 * 1048576, 'Free disk space', $free === false ? 'unknown' : round($free / 1048576) . ' MB (200 MB needed)');
    return $rows;
}

function wagw_rows_ok(array $rows)
{
    foreach ($rows as $r) { if ($r[0] === 'fail') { return false; } }
    return true;
}

/* ------------------------------------------------------------------ docroot front controller */

function wagw_publish_docroot($app)
{
    $doc = wagw_docroot();
    $pub = $app . '/current/public';
    $notes = array();
    if (realpath($doc) === realpath($pub)) { return array('The document root already points at the app.'); }

    // index.php: a tiny shim that runs the real front controller from the current release.
    $index = $doc . '/index.php';
    if (is_file($index) && strpos((string) file_get_contents($index), 'wagw-setup front controller') === false) {
        rename($index, $index . '.before-wagw-' . date('YmdHis'));
        $notes[] = 'Your old index.php was renamed to index.php.before-wagw-*.';
    }
    file_put_contents($index, "<?php\n// WhatsApp Gateway: wagw-setup front controller. The app lives outside the web root, in $app.\n"
        . "require " . var_export($pub . '/index.php', true) . ";\n");
    @chmod($index, 0644);

    // .htaccess: Laravel's rules in a marked block; anything cPanel put there (PHP handler lines) is kept.
    $ht = $doc . '/.htaccess';
    $rules = is_file($pub . '/.htaccess') ? trim((string) file_get_contents($pub . '/.htaccess')) : '';
    $existing = is_file($ht) ? (string) file_get_contents($ht) : '';
    $existing = preg_replace('/# BEGIN wagw.*?# END wagw\R?/s', '', $existing);
    file_put_contents($ht, "# BEGIN wagw (written by wagw-setup.php; replaced on upgrade)\n<IfModule mod_rewrite.c>\nRewriteEngine On\n"
        . "RewriteRule ^wagw-setup\\.key$ - [F,L]\n</IfModule>\n" . $rules . "\n# END wagw\n" . ltrim($existing));
    @chmod($ht, 0644);

    // Everything else in public/ (assets, favicon, robots.txt) is COPIED, not linked: many shared hosts (LiteSpeed
    // with symlink protection) refuse to serve files through links. .wagw-public lists what we own, so upgrades
    // replace our copies and never touch the user's own files.
    $manifest = $doc . '/.wagw-public';
    $owned = is_file($manifest) ? array_filter(array_map('trim', file($manifest))) : array();
    $published = array();
    foreach (scandir($pub) as $entry) {
        if ($entry === '.' || $entry === '..' || $entry === 'index.php' || $entry === '.htaccess') { continue; }
        $src = $pub . '/' . $entry;
        $dst = $doc . '/' . $entry;
        $isOurLink = is_link($dst) || (wagw_is_windows() && @readlink($dst) !== false);
        if (!$isOurLink && file_exists($dst) && !in_array($entry, $owned, true)) {
            $notes[] = "Left your existing $entry in place (the app's copy was not published).";
            continue;
        }
        $tmp = $dst . '.wagw-new';
        wagw_rrmdir($tmp);
        wagw_copy_tree($src, $tmp);
        wagw_rrmdir($dst);
        if (!@rename($tmp, $dst)) { wagw_fail("Cannot put $entry in the web folder"); }
        $published[] = $entry;
    }
    foreach (array_diff($owned, $published) as $gone) {
        if ($gone !== '' && strpos($gone, '/') === false && strpos($gone, '..') === false) { wagw_rrmdir($doc . '/' . $gone); }
    }
    file_put_contents($manifest, implode("\n", $published) . "\n");
    @chmod($manifest, 0644);
    return $notes;
}

/** Copies a file or folder tree (following links in the source), web-readable: folders 0755, files 0644. */
function wagw_copy_tree($src, $dst)
{
    if (is_dir($src)) {
        if (!is_dir($dst) && !@mkdir($dst, 0755, true)) { wagw_fail("Cannot create $dst"); }
        foreach (scandir($src) as $e) {
            if ($e === '.' || $e === '..') { continue; }
            wagw_copy_tree($src . '/' . $e, $dst . '/' . $e);
        }
        @chmod($dst, 0755);
        return;
    }
    if (!@copy($src, $dst)) { wagw_fail("Cannot copy $src to $dst"); }
    @chmod($dst, 0644);
}

/* ------------------------------------------------------------------ steps */

function wagw_step_configure()
{
    $c = array(
        'url' => rtrim(wagw_post('url'), '/'),
        'app_dir' => rtrim(str_replace('\\', '/', wagw_post('app_dir')), '/'),
        'db_host' => wagw_post('db_host', 'localhost'), 'db_port' => wagw_post('db_port', '3306'),
        'db_name' => wagw_post('db_name'), 'db_user' => wagw_post('db_user'), 'db_pass' => (string) (isset($_POST['db_pass']) ? $_POST['db_pass'] : ''),
        'admin_name' => wagw_post('admin_name'), 'admin_email' => strtolower(wagw_post('admin_email')),
        'admin_pass' => (string) (isset($_POST['admin_pass']) ? $_POST['admin_pass'] : ''),
        'admin_pass2' => (string) (isset($_POST['admin_pass2']) ? $_POST['admin_pass2'] : ''),
        'alert_email' => strtolower(wagw_post('alert_email')),
    );
    $_SESSION['form'] = array_diff_key($c, array('db_pass' => 1, 'admin_pass' => 1, 'admin_pass2' => 1));
    if (!preg_match('#^https?://[^/\s]+$#', $c['url'])) { wagw_fail('The dashboard URL must look like https://wagw-central.example.com (no path).'); }
    if ($c['app_dir'] === '' || strpos($c['app_dir'] . '/', wagw_docroot() . '/') === 0 || strpos($c['app_dir'], '/public_html') !== false) {
        wagw_fail('The app folder must be outside the web root and outside public_html.');
    }
    foreach (array('db_name' => 'database name', 'db_user' => 'database user', 'admin_email' => 'admin email') as $k => $label) {
        if ($c[$k] === '') { wagw_fail("The $label is required."); }
    }
    if (!filter_var($c['admin_email'], FILTER_VALIDATE_EMAIL)) { wagw_fail('The admin email is not valid.'); }
    if ($c['alert_email'] !== '' && !filter_var($c['alert_email'], FILTER_VALIDATE_EMAIL)) { wagw_fail('The alert email is not valid.'); }
    if (strlen($c['admin_pass']) < 12) { wagw_fail('The admin password must be at least 12 characters.'); }
    if ($c['admin_pass'] !== $c['admin_pass2']) { wagw_fail('The admin passwords do not match.'); }
    if (file_exists($c['app_dir'] . '/shared/.env')) { wagw_fail($c['app_dir'] . ' is already installed: use Upgrade instead.'); }

    $c['driver'] = (WAGW_ALLOW_SQLITE && $c['db_name'] === ':sqlite:') ? 'sqlite' : 'mysql';
    if ($c['driver'] === 'mysql') try {
        $pdo = new PDO('mysql:host=' . $c['db_host'] . ';port=' . (int) $c['db_port'] . ';dbname=' . $c['db_name'] . ';charset=utf8mb4',
            $c['db_user'], $c['db_pass'], array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10));
        $pdo->query('SELECT 1');
    } catch (Exception $e) {
        wagw_fail('Cannot connect to the database: check the name, user and password, and that the user has ALL PRIVILEGES on it (cPanel > MySQL Databases).');
    }
    $_SESSION['app_dir'] = $c['app_dir'];
    $_SESSION['cfg'] = $c;
    $_SESSION['mode'] = 'install';
    return 'Database connection OK.';
}

function wagw_step_download()
{
    $app = wagw_app_dir();
    $rel = wagw_latest_release();
    wagw_mkdir($app . '/downloads');
    $pkg = $app . '/downloads/' . $rel['pkg'];
    $sums = $app . '/downloads/SHA256SUMS';
    wagw_http_get($rel['sums_url'], $sums, 'application/octet-stream');
    wagw_http_get($rel['pkg_url'], $pkg, 'application/octet-stream');
    $expected = null;
    foreach (file($sums, FILE_IGNORE_NEW_LINES) as $line) {
        if (preg_match('/^([0-9a-fA-F]{64})\s+\*?(\S+)$/', trim($line), $m) && $m[2] === $rel['pkg']) { $expected = strtolower($m[1]); }
    }
    if (!$expected) { @unlink($pkg); wagw_fail('SHA256SUMS has no entry for ' . $rel['pkg']); }
    $got = hash_file('sha256', $pkg);
    if (!hash_equals($expected, $got)) { @unlink($pkg); wagw_fail('Checksum mismatch for ' . $rel['pkg'] . ': the download was removed. Try again.'); }
    $_SESSION['pkg'] = $pkg;
    return $rel['pkg'] . ' (' . $rel['tag'] . ') downloaded, SHA-256 verified.';
}

function wagw_step_extract()
{
    $app = wagw_app_dir();
    $pkg = $_SESSION['pkg'];
    $name = date('YmdHis');
    $tmp = $app . '/releases/.extract-' . $name;
    wagw_mkdir($app . '/releases');
    wagw_rrmdir($tmp);
    wagw_mkdir($tmp);
    try {
        $phar = new PharData($pkg);
        $phar->extractTo($tmp, null, true);
    } catch (Exception $e) {
        wagw_rrmdir($tmp);
        wagw_fail('Could not unpack the package: ' . $e->getMessage());
    }
    $root = glob($tmp . '/wagw-central-*', GLOB_ONLYDIR);
    if (!$root || !is_dir($root[0] . '/central/vendor')) { wagw_rrmdir($tmp); wagw_fail('The package does not contain central/ with its vendor folder.'); }
    $rel = $app . '/releases/' . $name;
    if (!@rename($root[0] . '/central', $rel)) { wagw_fail("Cannot move the release into $rel"); }
    @copy($root[0] . '/VERSION', $rel . '/VERSION');
    wagw_rrmdir($tmp);
    wagw_fix_perms($rel);
    // The web server must be able to pass through to current/public; shared/ (settings, logs) stays private.
    @chmod($app, 0755);
    @chmod($app . '/releases', 0755);

    // shared/: .env and storage survive upgrades; the release links to them.
    foreach (array('storage/app/media', 'storage/backups', 'storage/logs', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views') as $d) {
        wagw_mkdir($app . '/shared/' . $d);
    }
    @chmod($app . '/shared', 0750);
    if ($_SESSION['mode'] === 'install') {
        $c = $_SESSION['cfg'];
        if ($c['driver'] === 'sqlite') { touch($app . '/shared/database.sqlite'); }
        $host = parse_url($c['url'], PHP_URL_HOST);
        wagw_write_env($rel . '/.env.example', $app . '/shared/.env', array(
            'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
            'APP_URL' => $c['url'],
            'DB_CONNECTION' => $c['driver'], 'DB_HOST' => $c['db_host'], 'DB_PORT' => $c['db_port'],
            'DB_DATABASE' => $c['driver'] === 'sqlite' ? $app . '/shared/database.sqlite' : $c['db_name'], 'DB_USERNAME' => $c['db_user'], 'DB_PASSWORD' => $c['db_pass'],
            'MAIL_FROM_ADDRESS' => 'no-reply@' . $host,
            'WAGW_ALERT_EMAIL' => $c['alert_email'] !== '' ? $c['alert_email'] : $c['admin_email'],
            'WAGW_META_VERIFY_TOKEN' => bin2hex(random_bytes(24)),
            'WAGW_BACKUP_PASSPHRASE' => bin2hex(random_bytes(32)),
        ));
        $_SESSION['cfg']['db_pass'] = null; // now only in shared/.env
    }
    @unlink($rel . '/.env');
    wagw_link_file($app . '/shared/.env', $rel . '/.env');
    wagw_rrmdir($rel . '/storage');
    wagw_link_dir($app . '/shared/storage', $rel . '/storage');
    wagw_mkdir($rel . '/bootstrap/cache');
    foreach (glob($rel . '/bootstrap/cache/*.php') ?: array() as $f) { @unlink($f); }
    $_SESSION['rel'] = $name;
    @unlink($pkg);
    return "Unpacked to $rel, linked to shared/.env and shared/storage.";
}

function wagw_step_prepare_upgrade()
{
    // Separate request from the migration so only one Laravel app is booted per request.
    $app = wagw_app_dir();
    $cur = $app . '/current';
    if (!is_dir($cur)) { return 'No running release to back up.'; }
    return wagw_artisan(realpath($cur), array(array('wagw:backup', array(), true), array('down', array('--retry' => 15), true)));
}

function wagw_step_migrate()
{
    $app = wagw_app_dir();
    $rel = $app . '/releases/' . $_SESSION['rel'];
    $after = null;
    if ($_SESSION['mode'] === 'install') {
        $c = $_SESSION['cfg'];
        $after = function ($laravel) use ($c) {
            $accounts = $laravel->make('App\Domain\Admin\AdminAccounts');
            $admin = $accounts->save(
                array('email' => $c['admin_email'], 'name' => $c['admin_name'] !== '' ? $c['admin_name'] : strstr($c['admin_email'], '@', true),
                      'role' => 'super_admin', 'status' => 'active', 'password' => $c['admin_pass']),
                null,
                array()
            );
            return 'Created super admin ' . $admin->email . "\n";
        };
    }
    $log = wagw_artisan($rel, array(
        array('migrate', array('--force' => true, '--no-interaction' => true)),
        array('config:cache'), array('route:cache'), array('view:cache'),
    ), $after);
    if (isset($_SESSION['cfg'])) { $_SESSION['cfg']['admin_pass'] = null; $_SESSION['cfg']['admin_pass2'] = null; }
    return $log;
}

function wagw_step_switch()
{
    $app = wagw_app_dir();
    wagw_switch_current($app, $_SESSION['rel']);
    $notes = wagw_publish_docroot($app);
    $log = "current -> releases/{$_SESSION['rel']}\n";
    if ($_SESSION['mode'] === 'upgrade') {
        $log .= wagw_artisan($app . '/releases/' . $_SESSION['rel'], array(array('up', array(), true)));
        // keep the newest releases; never the current one
        $all = glob($app . '/releases/*', GLOB_ONLYDIR) ?: array();
        rsort($all);
        foreach (array_slice($all, WAGW_KEEP_RELEASES) as $old) {
            if (basename($old) !== $_SESSION['rel']) { wagw_rrmdir($old); $log .= 'removed old release ' . basename($old) . "\n"; }
        }
    }
    $log .= $notes ? implode("\n", $notes) . "\n" : '';

    $log .= wagw_self_test_log($app);
    $log .= wagw_cron_log($app, !isset($_POST['cron_form']) || !empty($_POST['cron_auto']),
        isset($_POST['cron_form']) ? !empty($_POST['cron_isolated']) : wagw_site_isolated());
    return $log;
}

/** Sets up the cron job, keeps the result for the finish page and returns a line for the log. */
function wagw_cron_log($app, $auto, $isolated)
{
    try {
        $_SESSION['cron'] = wagw_setup_cron(realpath($app) ?: $app, $auto, $isolated);
    } catch (Throwable $e) {
        $_SESSION['cron'] = array('line' => '', 'status' => 'manual', 'message' => 'Cron setup failed: ' . $e->getMessage(), 'isolated' => $isolated);
    }
    return "\nCron: " . $_SESSION['cron']['message'] . "\n";
}

/** Runs the self-test against APP_URL and returns a readable report. */
function wagw_self_test_log($app)
{
    $log = '';
    // Self-test through the public URL, so a web-server problem shows up here instead of as a 404 later.
    $url = isset($_SESSION['cfg']['url']) ? $_SESSION['cfg']['url'] : null;
    if (!$url && preg_match('/^APP_URL=[\'"]?([^\'"\s]+)/m', (string) @file_get_contents($app . '/shared/.env'), $m)) { $url = $m[1]; }
    if ($url) {
        $failed = false;
        $log .= "\nChecking $url:\n";
        foreach (wagw_self_test($url) as $t) {
            $log .= ($t[0] ? '  OK    ' : '  FAIL  ') . $t[1] . ' (' . $t[2] . '): ' . $t[3] . "\n";
            $failed = $failed || !$t[0];
        }
        if ($failed) {
            $log .= "\nSome checks failed. If the site's DNS or https is not set up yet, that is expected; otherwise:\n"
                . "- /login failing while /up works means the web server is not reading .htaccess in the web folder.\n"
                . "- /assets/app.css failing means the web server is not serving the app's public files from the web folder;\n"
                . "  try Refresh web folder, or in cPanel > Domains set this subdomain's Document Root to " . $app . "/current/public\n";
        }
    }
    return $log;
}

/** Re-publishes the web folder for the running release and re-checks it, without a new release. */
function wagw_step_republish()
{
    $app = $_SESSION['app_dir'];
    if (!is_dir($app . '/current')) { wagw_fail('No running release in ' . $app); }
    $notes = wagw_publish_docroot($app);
    return "Web folder refreshed from " . $app . "/current/public\n" . ($notes ? implode("\n", $notes) . "\n" : '') . wagw_self_test_log($app)
        . wagw_cron_log($app, true, wagw_site_isolated());
}

/**
 * Forgotten password: resets a dashboard admin's password in the running release, clears the sign-in lockout and
 * ends their sessions. Uses AdminAccounts::resetPassword when the release has it, else the same steps by hand.
 */
function wagw_step_reset_password()
{
    $app = $_SESSION['app_dir'];
    $email = strtolower(wagw_post('reset_email'));
    $pass = isset($_POST['reset_pass']) ? (string) $_POST['reset_pass'] : '';
    $pass2 = isset($_POST['reset_pass2']) ? (string) $_POST['reset_pass2'] : '';
    $react = !empty($_POST['reset_activate']);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { wagw_fail('Enter the admin\'s email address.'); }
    if (strlen($pass) < 12) { wagw_fail('The new password must be at least 12 characters.'); }
    if ($pass !== $pass2) { wagw_fail('The new passwords do not match.'); }
    if (!is_dir($app . '/current')) { wagw_fail('No running release in ' . $app); }

    return wagw_artisan(realpath($app . '/current'), array(), function ($laravel) use ($email, $pass, $react) {
        $admin = call_user_func(array('App\Domain\Admin\Admin', 'query'))->where('email', $email)->first();
        if (!$admin) { wagw_fail("No dashboard admin has the email $email."); }
        $accounts = $laravel->make('App\Domain\Admin\AdminAccounts');
        if (method_exists($accounts, 'resetPassword')) {
            $accounts->resetPassword($admin, $pass, $react, 'web-installer');
        } else {
            $data = array('password' => $pass);
            if ($react) { $data['status'] = 'active'; }
            $accounts->save($data, $admin);
            \Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $admin->id)->delete();
            \Illuminate\Support\Facades\RateLimiter::clear('login-lock:' . sha1($email));
        }
        $admin = $admin->fresh();
        return "Password reset for $email. Sign-in lockout cleared; any open sessions were signed out.\n"
            . ($admin->status === 'active' ? '' : "Note: this account is disabled. Tick \"Also enable the account\" to turn it back on.\n");
    });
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
 * True when this page runs inside CloudLinux website isolation (Isolates): the site then sees its own copy of the
 * home folder (~/.cagefs/websites/<id>/home), which cron and Terminal do not see. Read from the mount table.
 */
function wagw_site_isolated()
{
    $m = @file_get_contents('/proc/self/mountinfo');
    return is_string($m) && strpos($m, '.cagefs/websites/') !== false;
}

/** The dashboard's host name, from the configured URL or APP_URL, for cagefs_enter_site. */
function wagw_site_domain($app)
{
    $url = isset($_SESSION['cfg']['url']) ? $_SESSION['cfg']['url'] : null;
    if (!$url && preg_match('/^APP_URL=[\'"]?([^\'"\s]+)/m', (string) @file_get_contents($app . '/shared/.env'), $m)) { $url = $m[1]; }
    $host = $url ? parse_url($url, PHP_URL_HOST) : (isset($_SERVER['SERVER_NAME']) ? $_SERVER['SERVER_NAME'] : '');
    $host = strtolower((string) $host);
    return preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $host) ? $host : null;
}

/**
 * Works out the exact cron line for the app in $app and, when $auto, adds it to the crontab.
 * On an isolated site the job runs through cagefs_enter_site, so it sees the same files the website does.
 * Returns array('line', 'status', 'message', 'isolated').
 */
function wagw_setup_cron($app, $auto, $isolated)
{
    $php = wagw_php_cli();
    // wagw:cron (0.2.13), not schedule:run: it needs neither ext-dom nor proc_open, which shared hosts often lack.
    $job = wagw_sh($php) . ' ' . wagw_sh($app . '/current/artisan') . ' wagw:cron';
    $canAuto = $auto;
    $note = '';
    if ($isolated) {
        $domain = wagw_site_domain($app);
        $enter = wagw_find_bin(array('/usr/sbin/cagefs_enter_site', '/usr/bin/cagefs_enter_site', '/bin/cagefs_enter_site', '/sbin/cagefs_enter_site'));
        $job = wagw_sh($enter ?: 'cagefs_enter_site') . ' ' . wagw_sh($domain ?: 'YOUR-DASHBOARD-DOMAIN') . ' ' . $job;
        if (!$domain) { $canAuto = false; $note = 'The dashboard domain could not be read; put it in place of YOUR-DASHBOARD-DOMAIN. '; }
        elseif (!$enter) { $canAuto = false; $note = 'This site is isolated but cagefs_enter_site is not visible to PHP, so add the job yourself. '; }
    }
    $line = '* * * * * ' . str_replace('%', '\%', $job) . ' >/dev/null 2>&1 # wagw-central';
    if (!$canAuto) {
        return array('line' => $line, 'status' => 'manual', 'message' => $note ?: 'Add the cron job yourself.', 'isolated' => $isolated);
    }
    $r = wagw_cron_install($line, '# wagw-central', function ($l) use ($app) {
        return (strpos($l, 'schedule:run') !== false || strpos($l, 'wagw:cron') !== false)
            && (strpos($l, $app . '/current') !== false || strpos($l, '/wagw/current') !== false);
    });
    $r['line'] = $line;
    $r['isolated'] = $isolated;
    return $r;
}

/* ------------------------------------------------------------------ controller */

$flash = null;
$error = null;
$output = null;
$installed = file_exists(wagw_app_dir() . '/shared/.env') || file_exists(wagw_home() . '/wagw/shared/.env');

// Setup key: created on the first visit, outside the web root.
list($KEY_PATH, $KEY_ERRORS) = wagw_ensure_key();

$action = isset($_POST['action']) ? (string) $_POST['action'] : '';
if ($action !== '' && (!isset($_POST['csrf']) || !hash_equals($_SESSION['csrf'], (string) $_POST['csrf']))) {
    $error = 'The form expired. Please try again.';
    $action = '';
}

if ($action === 'unlock') {
    $attempts = (int) @file_get_contents(wagw_attempts_file());
    if ($attempts >= WAGW_MAX_KEY_ATTEMPTS) {
        $error = 'Too many wrong keys. Delete wagw-setup.attempts from your home folder (File Manager) to try again.';
    } elseif ($KEY_PATH !== null && ($k = wagw_read_key($KEY_PATH)) !== null && hash_equals($k, wagw_post('key'))) {
        session_regenerate_id(true);
        $_SESSION['unlocked'] = true;
        @unlink(wagw_attempts_file());
    } else {
        @file_put_contents(wagw_attempts_file(), (string) ($attempts + 1));
        $error = 'That key does not match the one in ' . basename($KEY_PATH) . '.';
    }
}

$unlocked = !empty($_SESSION['unlocked']);
$step = isset($_SESSION['step']) ? $_SESSION['step'] : 'checks';

$plan = array(
    'install' => array('configure' => 'Settings', 'download' => 'Download', 'extract' => 'Unpack', 'migrate' => 'Database and admin', 'switch' => 'Go live'),
    'upgrade' => array('download' => 'Download', 'extract' => 'Unpack', 'prepare' => 'Backup and maintenance mode', 'migrate' => 'Database', 'switch' => 'Go live'),
);

if ($unlocked && $action !== '' && $action !== 'unlock') {
    $lock = fopen(wagw_home() . '/wagw-setup.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        $error = 'Another step is still running. Wait a moment and reload.';
    } else {
        try {
            switch ($action) {
                case 'start-install': $_SESSION['mode'] = 'install'; $_SESSION['app_dir'] = wagw_home() . '/wagw'; $step = 'configure'; break;
                case 'start-upgrade':
                    $_SESSION['mode'] = 'upgrade';
                    $_SESSION['app_dir'] = wagw_post('app_dir', wagw_home() . '/wagw');
                    if (!file_exists($_SESSION['app_dir'] . '/shared/.env')) { wagw_fail('No install found in ' . $_SESSION['app_dir']); }
                    $step = 'download'; break;
                case 'configure': $flash = wagw_step_configure(); $step = 'download'; break;
                case 'download': $flash = wagw_step_download(); $step = 'extract'; break;
                case 'extract': $flash = wagw_step_extract(); $step = $_SESSION['mode'] === 'upgrade' ? 'prepare' : 'migrate'; break;
                case 'prepare': $output = wagw_step_prepare_upgrade(); $step = 'migrate'; break;
                case 'migrate': $output = wagw_step_migrate(); $step = 'switch'; break;
                case 'switch': $output = wagw_step_switch(); $step = 'done'; break;
                case 'reset-password':
                    $_SESSION['mode'] = 'reset';
                    $_SESSION['app_dir'] = wagw_post('app_dir', wagw_home() . '/wagw');
                    if (!file_exists($_SESSION['app_dir'] . '/shared/.env')) { wagw_fail('No install found in ' . $_SESSION['app_dir']); }
                    $output = wagw_step_reset_password(); $step = 'done'; break;
                case 'republish':
                    $_SESSION['mode'] = 'upgrade';
                    $_SESSION['app_dir'] = wagw_post('app_dir', wagw_home() . '/wagw');
                    if (!file_exists($_SESSION['app_dir'] . '/shared/.env')) { wagw_fail('No install found in ' . $_SESSION['app_dir']); }
                    $output = wagw_step_republish(); $step = 'done'; break;
                case 'restart': $step = 'checks'; unset($_SESSION['mode'], $_SESSION['rel'], $_SESSION['pkg'], $_SESSION['cfg']); break;
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
            if (in_array($action, array('migrate', 'switch'), true) && isset($_SESSION['mode']) && $_SESSION['mode'] === 'upgrade' && is_dir(wagw_app_dir() . '/current')) {
                try { wagw_artisan(realpath(wagw_app_dir() . '/current'), array(array('up', array(), true))); $error .= "\n\nThe previous release was taken out of maintenance mode again."; } catch (Throwable $e2) {}
            }
        }
        flock($lock, LOCK_UN);
    }
    $_SESSION['step'] = $step;
}

$done = $step === 'done';
if ($done) {
    // The installer must not stay reachable: remove the key and this file.
    $cfgUrl = isset($_SESSION['cfg']['url']) ? $_SESSION['cfg']['url'] : null;
    $mode = isset($_SESSION['mode']) ? $_SESSION['mode'] : 'install';
    $appDir = wagw_app_dir();
    $cron = isset($_SESSION['cron']) ? $_SESSION['cron'] : null;
    if ($KEY_PATH) { @unlink($KEY_PATH); }
    @unlink(wagw_home() . '/wagw-setup.lock');
    $selfDeleted = @unlink(__FILE__);
    $_SESSION = array();
    session_destroy();
}

/* ------------------------------------------------------------------ view */
$f = isset($_SESSION['form']) ? $_SESSION['form'] : array();
$fv = function ($k, $d = '') use ($f) { return h(isset($f[$k]) ? $f[$k] : $d); };
$defaultUrl = 'https://' . preg_replace('/[^A-Za-z0-9.:-]/', '', isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost');
$csrf = h(isset($_SESSION['csrf']) ? $_SESSION['csrf'] : '');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="author" content="Slyker Tech Web Services">
<title>WhatsApp Gateway setup</title>
<style>
:root{--blue:#1d4ed8;--blue-d:#1e40af;--ink:#0f172a;--muted:#64748b;--line:#e2e8f0;--bg:#f8fafc;--ok:#15803d;--warn:#b45309;--bad:#b91c1c}
*{box-sizing:border-box}body{margin:0;font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:var(--ink);background:var(--bg)}
.wrap{max-width:760px;margin:0 auto;padding:32px 20px}
header{display:flex;align-items:center;gap:12px;margin-bottom:24px}
.logo{width:40px;height:40px;border-radius:10px;background:var(--blue);display:grid;place-items:center;color:#fff;font-weight:700}
h1{font-size:22px;margin:0}h2{font-size:18px;margin:0 0 12px}.sub{color:var(--muted);margin:0}
.card{background:#fff;border:1px solid var(--line);border-radius:12px;padding:24px;margin-bottom:16px}
.steps{display:flex;flex-wrap:wrap;gap:8px;list-style:none;padding:0;margin:0 0 16px}
.steps li{font-size:13px;padding:4px 10px;border-radius:999px;background:#eef2ff;color:var(--muted)}
.steps li.now{background:var(--blue);color:#fff}.steps li.past{background:#dcfce7;color:var(--ok)}
table{width:100%;border-collapse:collapse;font-size:14px}td{padding:8px 6px;border-top:1px solid var(--line);vertical-align:top}
.b{display:inline-block;min-width:44px;text-align:center;font-size:12px;font-weight:600;border-radius:6px;padding:2px 6px}
.b.ok{background:#dcfce7;color:var(--ok)}.b.warn{background:#ffedd5;color:var(--warn)}.b.fail{background:#fee2e2;color:var(--bad)}
label{display:block;font-weight:600;font-size:14px;margin:14px 0 4px}.hint{font-weight:400;color:var(--muted);font-size:13px}
input{width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;font:inherit}input:focus{outline:3px solid #bfdbfe;border-color:var(--blue)}
.row{display:grid;grid-template-columns:1fr 1fr;gap:12px}@media(max-width:560px){.row{grid-template-columns:1fr}}
fieldset{border:0;padding:0;margin:0 0 8px}legend{font-weight:700;margin-top:12px}
button{background:var(--blue);color:#fff;border:0;border-radius:8px;padding:11px 18px;font:inherit;font-weight:600;cursor:pointer;min-height:44px}
button:hover{background:var(--blue-d)}button.secondary{background:#fff;color:var(--blue);border:1px solid var(--blue)}
.msg{border-radius:8px;padding:12px 14px;margin-bottom:16px;white-space:pre-wrap}.msg.ok{background:#f0fdf4;border:1px solid #bbf7d0}.msg.bad{background:#fef2f2;border:1px solid #fecaca;color:var(--bad)}
pre{background:#0f172a;color:#e2e8f0;padding:12px;border-radius:8px;overflow:auto;font-size:13px;max-height:320px}
code{background:#f1f5f9;padding:1px 5px;border-radius:4px;font-size:14px;overflow-wrap:anywhere}
textarea{width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;font:13px/1.5 ui-monospace,Consolas,monospace;resize:vertical}
label.check{display:flex;gap:8px;align-items:flex-start;font-weight:400}label.check input{width:auto;margin-top:5px}
.okline{color:var(--ok);font-weight:600}.warnline{color:var(--warn);font-weight:600}
ol li{margin-bottom:8px}footer{color:var(--muted);font-size:13px;text-align:center;margin-top:24px}footer a{color:var(--blue)}
</style>
</head>
<body>
<div class="wrap">
<header><div class="logo" aria-hidden="true">W</div><div><h1>WhatsApp Gateway setup</h1><p class="sub">Central dashboard installer and upgrader</p></div></header>

<?php if ($error): ?><div class="msg bad" role="alert"><?= h($error) ?></div><?php endif; ?>
<?php if ($flash): ?><div class="msg ok" role="status"><?= h($flash) ?></div><?php endif; ?>

<?php if ($done): ?>
  <div class="card">
    <h2><?= $mode === 'upgrade' ? 'Upgrade complete' : ($mode === 'reset' ? 'Password reset' : 'Installed') ?></h2>
    <?php if ($output): ?><pre><?= h($output) ?></pre><?php endif; ?>
    <p><?= $selfDeleted ? 'This installer and its setup key have been deleted.' : '<strong>Delete wagw-setup.php from the web folder now</strong> (File Manager); it could not delete itself.' ?></p>
    <?php if (!empty($cron['line'])): ?>
    <h2>Cron job</h2>
    <p class="<?= in_array($cron['status'], array('added', 'updated', 'present'), true) ? 'okline' : 'warnline' ?>"><?= h($cron['message']) ?></p>
    <?php if ($cron['status'] === 'manual'): ?><p>Add it in <strong>cPanel &gt; Cron Jobs</strong>: choose <strong>Once Per Minute</strong> and paste this as the command (everything after the five stars), or paste the whole line with <code>crontab -e</code> in Terminal:</p><?php else: ?><p>For reference, this is the line in your crontab. If your server shows two wagw lines in cPanel &gt; Cron Jobs, delete the older one.</p><?php endif; ?>
    <textarea id="cron-line" readonly rows="3" spellcheck="false"><?= h($cron['line']) ?></textarea>
    <p><button type="button" class="secondary" data-copy="cron-line">Copy</button></p>
    <?php if ($cron['isolated']): ?><p class="hint">This site uses CloudLinux website isolation, so the job runs through <code>cagefs_enter_site</code> and sees the same files as the website.</p><?php endif; ?>
    <p class="hint">Within two minutes the dashboard's Monitoring page should stop saying the runner is stalled.</p>
    <?php endif; ?>
    <?php if ($mode === 'install'): ?>
    <h2>Next steps</h2>
    <ol>
      <li><strong>Cron</strong>: see the cron job above; it must be in place for messages to send.</li>
      <li><strong>https</strong>: cPanel &gt; SSL/TLS Status &gt; Run AutoSSL, if not done yet.</li>
      <li><strong>Sign in</strong> at <a href="<?= h(($cfgUrl ?: $defaultUrl) . '/login') ?>"><?= h(($cfgUrl ?: $defaultUrl) . '/login') ?></a>.</li>
      <li><strong>Meta</strong>: put WAGW_META_ACCESS_TOKEN, WAGW_META_APP_SECRET and WAGW_META_WABA_ID in <code><?= h($appDir . '/shared/.env') ?></code> (File Manager &gt; Edit). Set the Meta webhook to <code><?= h(($cfgUrl ?: $defaultUrl) . '/webhooks/meta') ?></code> with the WAGW_META_VERIFY_TOKEN from the same file. After editing .env, upload this installer again and run Upgrade, or run <code>php artisan config:cache</code>, so the new values load.</li>
      <li>Add your WHMCS sites in Settings &gt; Installations, then follow WHMCS_SETUP.md.</li>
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

<?php else: ?>
  <?php $mode = isset($_SESSION['mode']) ? $_SESSION['mode'] : null; ?>
  <?php if ($mode): $keys = array_keys($plan[$mode]); $idx = array_search($step, $keys, true); ?>
    <ol class="steps"><?php foreach ($plan[$mode] as $k => $label): $i = array_search($k, $keys, true); ?>
      <li class="<?= $k === $step ? 'now' : ($idx !== false && $i < $idx ? 'past' : '') ?>"><?= h($label) ?></li><?php endforeach; ?></ol>
  <?php endif; ?>
  <?php if ($output): ?><div class="card"><h2>Output</h2><pre><?= h($output) ?></pre></div><?php endif; ?>

  <?php if ($step === 'checks'): $rows = wagw_preflight(); $rel = null; $relErr = null;
        try { $rel = wagw_latest_release(); } catch (Throwable $e) { $relErr = $e->getMessage(); } ?>
    <div class="card">
      <h2>Server checks</h2>
      <table><?php foreach ($rows as $r): ?><tr><td><span class="b <?= $r[0] ?>"><?= strtoupper($r[0]) ?></span></td><td><?= h($r[1]) ?></td><td><?= h($r[2]) ?></td></tr><?php endforeach; ?>
        <tr><td><span class="b <?= $rel ? 'ok' : 'fail' ?>"><?= $rel ? 'OK' : 'FAIL' ?></span></td><td>Latest release</td><td><?= $rel ? h($rel['tag'] . ' (' . $rel['pkg'] . ')') : h($relErr) ?></td></tr>
      </table>
    </div>
    <?php if (wagw_rows_ok($rows) && $rel): ?>
    <div class="card">
      <?php if ($installed): $cur = wagw_current_release(wagw_home() . '/wagw'); ?>
        <h2>Upgrade</h2>
        <p>An install was found in <code><?= h(wagw_home() . '/wagw') ?></code><?= $cur ? ' (release ' . h($cur) . ')' : '' ?>. Upgrading takes a backup, puts the site in maintenance mode for a minute, runs the database migrations and switches to <?= h($rel['tag']) ?>. Your settings and data are kept.</p>
        <form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="start-upgrade">
          <input type="hidden" name="app_dir" value="<?= h(wagw_home() . '/wagw') ?>"><button type="submit">Upgrade to <?= h($rel['tag']) ?></button></form>
        <p class="hint">Site up but styles or icons missing? Refresh the web folder only: it re-copies the app's public files
          and .htaccess from the running release (no download, no downtime) and re-checks the site.</p>
        <form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="republish">
          <input type="hidden" name="app_dir" value="<?= h(wagw_home() . '/wagw') ?>"><button class="secondary" type="submit">Refresh web folder</button></form>
      <?php else: ?>
        <h2>Ready to install</h2>
        <p>Before you continue, create a MySQL database and user in <strong>cPanel &gt; MySQL Databases</strong> and give the user ALL PRIVILEGES on the database.</p>
        <form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="start-install"><button type="submit">Start the install</button></form>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if ($installed && wagw_rows_ok($rows)): ?>
    <div class="card">
      <h2>Reset an admin's password</h2>
      <p>For a forgotten dashboard password. It also clears the sign-in lockout after failed attempts and signs that admin out everywhere.</p>
      <form method="post" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="reset-password">
        <input type="hidden" name="app_dir" value="<?= h(wagw_home() . '/wagw') ?>">
        <label for="reset_email">Admin email</label><input id="reset_email" name="reset_email" type="email" required>
        <div class="row"><div><label for="reset_pass">New password <span class="hint">12+ characters</span></label><input id="reset_pass" name="reset_pass" type="password" minlength="12" required autocomplete="new-password"></div>
        <div><label for="reset_pass2">Repeat new password</label><input id="reset_pass2" name="reset_pass2" type="password" minlength="12" required autocomplete="new-password"></div></div>
        <label><input type="checkbox" name="reset_activate" value="1" style="width:auto"> Also enable the account if it is disabled</label>
        <p><button class="secondary" type="submit">Reset password</button></p>
      </form>
    </div>
    <?php endif; ?>

  <?php elseif ($step === 'configure'): ?>
    <div class="card">
      <h2>Settings</h2>
      <form method="post" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="configure">
        <label for="url">Dashboard URL <span class="hint">https, no path</span></label>
        <input id="url" name="url" required value="<?= $fv('url', $defaultUrl) ?>">
        <label for="app_dir">App folder <span class="hint">outside the web root; releases, settings and storage go here</span></label>
        <input id="app_dir" name="app_dir" required value="<?= $fv('app_dir', wagw_home() . '/wagw') ?>">
        <fieldset><legend>Database (from cPanel &gt; MySQL Databases)</legend>
          <div class="row"><div><label for="db_name">Database name</label><input id="db_name" name="db_name" required value="<?= $fv('db_name') ?>" placeholder="cpuser_wagw"></div>
          <div><label for="db_user">Database user</label><input id="db_user" name="db_user" required value="<?= $fv('db_user') ?>" placeholder="cpuser_wagw"></div></div>
          <label for="db_pass">Database password</label><input id="db_pass" name="db_pass" type="password" autocomplete="new-password">
          <div class="row"><div><label for="db_host">Host</label><input id="db_host" name="db_host" value="<?= $fv('db_host', 'localhost') ?>"></div>
          <div><label for="db_port">Port</label><input id="db_port" name="db_port" value="<?= $fv('db_port', '3306') ?>" inputmode="numeric"></div></div>
        </fieldset>
        <fieldset><legend>First super admin</legend>
          <div class="row"><div><label for="admin_name">Name</label><input id="admin_name" name="admin_name" value="<?= $fv('admin_name') ?>"></div>
          <div><label for="admin_email">Email</label><input id="admin_email" name="admin_email" type="email" required value="<?= $fv('admin_email') ?>"></div></div>
          <div class="row"><div><label for="admin_pass">Password <span class="hint">12+ characters</span></label><input id="admin_pass" name="admin_pass" type="password" minlength="12" required autocomplete="new-password"></div>
          <div><label for="admin_pass2">Repeat password</label><input id="admin_pass2" name="admin_pass2" type="password" minlength="12" required autocomplete="new-password"></div></div>
          <label for="alert_email">Alert email <span class="hint">where operational alerts go; defaults to the admin email</span></label>
          <input id="alert_email" name="alert_email" type="email" value="<?= $fv('alert_email') ?>">
        </fieldset>
        <p><button type="submit">Test the database and continue</button></p>
      </form>
    </div>

  <?php elseif (isset($plan[$mode][$step])): ?>
    <?php $text = array(
        'download' => 'Downloads the latest release from GitHub and checks its SHA-256.',
        'extract' => $mode === 'install' ? 'Unpacks the release into the app folder and writes the settings file (shared/.env, permissions 600) with generated secrets.' : 'Unpacks the release next to the current one. The site keeps running.',
        'prepare' => 'Takes a database backup and puts the current site into maintenance mode.',
        'migrate' => $mode === 'install' ? 'Creates the database tables, caches the configuration and creates your admin account.' : 'Runs the database migrations and caches the configuration.',
        'switch' => 'Switches the site to the new release and sets up the web folder. This installer then deletes itself.',
    ); ?>
    <div class="card">
      <h2><?= h($plan[$mode][$step]) ?></h2>
      <p><?= h($text[$step]) ?></p>
      <form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="<?= h($step) ?>">
        <?php if ($step === 'switch'): ?>
          <input type="hidden" name="cron_form" value="1">
          <label class="check"><input type="checkbox" name="cron_auto" value="1" checked> Add the cron job for me <span class="hint">(it runs every minute; replaces an older wagw line)</span></label>
          <label class="check"><input type="checkbox" name="cron_isolated" value="1"<?= wagw_site_isolated() ? ' checked' : '' ?>> This site uses CloudLinux website isolation <span class="hint">(<?= wagw_site_isolated() ? 'detected' : 'not detected' ?>; the job then runs through cagefs_enter_site)</span></label>
        <?php endif; ?>
        <p><button type="submit"><?= $error ? 'Try again' : 'Continue' ?></button></p></form>
      <?php if ($error): ?><form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="restart"><p><button class="secondary" type="submit">Start over</button></p></form><?php endif; ?>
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
