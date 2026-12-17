<?php

declare(strict_types=1);

namespace WHMCS\Module\Addon\Wagw\Admin;

use Throwable;
use WHMCS\Module\Addon\Wagw\Config;
use WHMCS\Module\Addon\Wagw\Dispatch\Client;
use WHMCS\Module\Addon\Wagw\Dispatch\Response;
use WHMCS\Module\Addon\Wagw\Outbox\Outbox;
use WHMCS\Module\Addon\Wagw\Sso\SsoToken;

/**
 * Builds and renders the addon admin page (addonmodules.php?module=wagw): config status, Test Connection,
 * outbox figures, unread count with an Open Inbox shortcut and the paginated integration log (FR-3, FR-19).
 * With an SSO secret set, Open Inbox opens ?action=sso in a new tab, where ssoLaunch() mints a fresh 60 s token
 * and auto-submits it by POST to the central /sso/whmcs (FR-16, ADR-009).
 *
 * wagw_output() calls render(); tests call it with a fake transport.
 */
final class AdminPage
{
    public const LOG_PER_PAGE = 25;

    public const TEMPLATE = __DIR__.'/../../templates/admin.tpl';

    /**
     * @param array<string, mixed> $vars  the $vars WHMCS passes to wagw_output()
     * @param array<string, mixed> $query request parameters ($_GET): action=test, page, level
     */
    public static function render(array $vars, array $query, ?callable $transport = null, ?callable $clock = null): string
    {
        return self::renderTemplate(self::build($vars, $query, $transport, $clock));
    }

    /**
     * @param array<string, mixed> $vars
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed> the view model used by templates/admin.tpl
     */
    public static function build(array $vars, array $query, ?callable $transport = null, ?callable $clock = null): array
    {
        $config = Config::fromArray($vars);
        $moduleLink = is_string($vars['modulelink'] ?? null) && $vars['modulelink'] !== '' ? $vars['modulelink'] : 'addonmodules.php?module='.Config::MODULE;
        $errors = $config->errors();

        $view = [
            'module_link' => $moduleLink,
            'version' => Config::ADDON_VERSION,
            'config_errors' => $errors,
            'capture_enabled' => $config->captureEnabled(),
            'installation_id' => $config->installationId(),
            'central_url' => $config->centralUrl(),
            'schema_ok' => false,
            'outbox' => null,
            'test' => null,
            'stats' => null,
            'log' => null,
            'log_level' => null,
            'sso_enabled' => SsoToken::enabled($config),
            'sso_link' => $moduleLink.(str_contains($moduleLink, '?') ? '&' : '?').http_build_query(['action' => 'sso']),
        ];

        try {
            $view['schema_ok'] = Outbox::schemaExists();
        } catch (Throwable $e) {
            $view['schema_ok'] = false;
        }

        if ($view['schema_ok']) {
            $counts = Outbox::counts();
            $view['outbox'] = [
                'pending' => $counts['pending'],
                'accepted' => $counts['accepted'],
                'rejected' => $counts['rejected'],
                'stale_pending' => Outbox::stalePendingCount(),
                'oldest_pending_at' => Outbox::oldestPendingAt(),
            ];
        }

        $client = null;
        if ($errors === []) {
            $client = Client::fromConfig($config, $transport, $clock);
        }

        if (($query['action'] ?? null) === 'test') {
            $view['test'] = $client === null
                ? ['ok' => false, 'title' => 'Fix the configuration first', 'detail' => implode(' ', $errors)]
                : self::connectionTest($client, $clock);
            if ($view['schema_ok']) {
                Outbox::log($view['test']['ok'] ? 'info' : 'warning', 'Connection test: '.($view['test']['ok'] ? 'ok' : $view['test']['title']), [
                    'code' => $view['test']['code'] ?? null,
                    'clock_skew_seconds' => $view['test']['clock_skew_seconds'] ?? null,
                ]);
            }
        }

        if ($client !== null) {
            $view['stats'] = self::stats($client, $config);
        }

        if ($view['schema_ok']) {
            $level = is_string($query['level'] ?? null) && in_array($query['level'], Outbox::LEVELS, true) ? $query['level'] : null;
            $page = isset($query['page']) && is_scalar($query['page']) && ctype_digit((string) $query['page']) ? (int) $query['page'] : 1;
            $view['log'] = Outbox::logPage($page, self::LOG_PER_PAGE, $level);
            $view['log_level'] = $level;
        }

        return $view;
    }

    /**
     * GET /api/v1/status and turn the answer into something an admin can act on.
     *
     * @return array{ok:bool, title:string, detail:string, code?:?string, installation_name?:string, installation_status?:string, clock_skew_seconds?:?int, clock_skew_warning?:bool, server_time_iso?:string}
     */
    public static function connectionTest(Client $client, ?callable $clock = null): array
    {
        try {
            $response = $client->status();
        } catch (Throwable $e) {
            return ['ok' => false, 'code' => 'client_error', 'title' => 'The request could not be built', 'detail' => $e->getMessage()];
        }

        if ($response->ok() && $response->get('ok') === true) {
            $skew = $response->get('clock_skew_seconds');
            $skew = is_int($skew) ? $skew : null;
            $warn = (bool) $response->get('clock_skew_warning', false);
            $name = (string) $response->get('installation.name', '');
            $detail = 'Connected as "'.$name.'".';
            if ($skew !== null) {
                $detail .= ' Clock skew: '.self::formatSkew($skew).'.';
            }
            if ($warn) {
                $detail .= ' The clock difference is large; requests are refused beyond '.(int) $response->get('clock_skew_max_seconds', 300).' s. Check NTP on the WHMCS server.';
            }

            return [
                'ok' => true,
                'code' => null,
                'title' => 'Connection OK',
                'detail' => $detail,
                'installation_name' => $name,
                'installation_status' => (string) $response->get('installation.status', ''),
                'clock_skew_seconds' => $skew,
                'clock_skew_warning' => $warn,
                'server_time_iso' => (string) $response->get('server_time_iso', ''),
            ];
        }

        if ($response->ok()) {
            // 2xx JSON that is not a central status answer: the URL points at some other application.
            return [
                'ok' => false,
                'code' => 'invalid_response',
                'title' => 'Unexpected response',
                'detail' => 'The server answered HTTP '.$response->status.' but not as the central app. Check the Central URL.',
            ];
        }

        return self::explainError($response, $clock);
    }

    /**
     * @return array{ok:bool, title:string, detail:string, code:?string, clock_skew_seconds?:?int}
     */
    public static function explainError(Response $response, ?callable $clock = null): array
    {
        $code = $response->errorCode();
        $message = (string) $response->errorMessage();
        $requestId = $response->requestId();
        $suffix = $requestId !== null ? ' (request ID '.$requestId.')' : '';

        $page = $response->interceptedBy();
        if ($page !== null) {
            return ['ok' => false, 'code' => $code, 'title' => 'Blocked by the dashboard\'s hosting',
                'detail' => 'A web page'.($page !== '' ? ' ("'.$page.'")' : '').' answered instead of the central app, so a firewall or bot'
                    .' protection on the dashboard\'s hosting is intercepting this WHMCS server\'s calls. Ask the host to exclude'
                    .' /api/v1/ (and /webhooks/meta) on the dashboard subdomain from bot protection and browser-verification'
                    .' challenges. Until then events are retried and the heartbeat cannot arrive.'];
        }

        $result = match ($code) {
            'network_error' => ['Could not reach the central app', 'Check the Central URL, DNS, the firewall and the TLS certificate. Details: '.$message],
            'unknown_installation' => ['Unknown installation ID', 'The central app does not recognise this Installation ID. Copy it again from Settings > Installations.'],
            'invalid_signature' => ['Signature rejected', 'The signing secret does not match the one in the central app (it may have been rotated). Paste the current secret.'],
            'installation_disabled' => ['Installation disabled', 'This installation is disabled in the central app. A super admin can enable it in Settings > Installations.'],
            'nonce_reused' => ['Request replay detected', 'The central app saw this request nonce before. Run the test again.'],
            'throttled' => ['Rate limited', 'Too many requests. Try again in '.($response->retryAfterSeconds() ?? 60).' seconds.'],
            'payload_too_large' => ['Request too large', $message],
            'http_404' => ['Endpoint not found', 'The Central URL does not point at the central app root (HTTP 404).'],
            'invalid_response' => ['Unexpected response', 'The central app answered HTTP '.$response->status.' without valid JSON. Check the Central URL.'],
            'stale_timestamp' => ['Clock skew too large', ''],
            default => ['Central returned an error', 'HTTP '.$response->status.($code !== null ? ' '.$code : '').': '.$message],
        };

        $out = ['ok' => false, 'code' => $code, 'title' => $result[0], 'detail' => $result[1]];

        if ($code === 'stale_timestamp') {
            $serverTime = $response->get('error.server_time');
            $now = $clock !== null ? (int) $clock() : time();
            if (is_int($serverTime)) {
                $skew = $now - $serverTime;
                $out['clock_skew_seconds'] = $skew;
                $out['detail'] = 'The WHMCS clock differs from the central app by '.self::formatSkew($skew).'; at most 300 s is allowed. Fix the server time (NTP).';
            } else {
                $out['detail'] = 'The WHMCS clock differs from the central app by more than 300 s. Fix the server time (NTP).';
            }
        }

        $out['detail'] .= $suffix;

        return $out;
    }

    /**
     * @return array{ok:bool, unread_conversations?:int, unread_messages?:int, unmatched_conversations?:int, unmatched_unread_conversations?:int, inbox_url:string, error?:string}
     */
    public static function stats(Client $client, Config $config): array
    {
        $fallbackInbox = $config->centralUrl().'/inbox';
        try {
            $response = $client->stats();
        } catch (Throwable $e) {
            return ['ok' => false, 'inbox_url' => $fallbackInbox, 'error' => 'client_error'];
        }
        if (!$response->ok() || $response->get('ok') !== true) {
            return ['ok' => false, 'inbox_url' => $fallbackInbox, 'error' => (string) $response->errorCode()];
        }

        $inbox = $response->get('inbox_url');
        // Only follow an inbox URL on the configured central host; anything else falls back.
        if (!is_string($inbox) || !self::sameOrigin($inbox, $config->centralUrl())) {
            $inbox = $fallbackInbox;
        }

        return [
            'ok' => true,
            'unread_conversations' => (int) $response->get('unread_conversations', 0),
            'unread_messages' => (int) $response->get('unread_messages', 0),
            'unmatched_conversations' => (int) $response->get('unmatched_conversations', 0),
            'unmatched_unread_conversations' => (int) $response->get('unmatched_unread_conversations', 0),
            'inbox_url' => $inbox,
        ];
    }

    /**
     * The ?action=sso page: mints a token for the signed-in WHMCS admin and auto-submits it by POST to the
     * central /sso/whmcs (the token goes in the form body, never in a URL). A button covers browsers that
     * block the script. Minted on each load, so the 60 s lifetime starts when the admin clicks Open Inbox.
     *
     * @param array<string, mixed> $vars the $vars WHMCS passes to wagw_output()
     */
    public static function ssoLaunch(array $vars, ?int $adminId, ?callable $clock = null, ?callable $random = null): string
    {
        $e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $config = Config::fromArray($vars);

        if (!SsoToken::enabled($config)) {
            return '<div class="alert alert-warning" id="wagw-sso-error">Single sign-on is not set up. Enter the SSO secret from the central app in the addon settings, or sign in to the inbox directly at '
                .$e($config->centralUrl() !== '' ? $config->centralUrl().'/login' : 'the central app').'.</div>';
        }
        if ($adminId === null || $adminId < 1) {
            return '<div class="alert alert-danger" id="wagw-sso-error">No signed-in WHMCS admin was found. Sign in to WHMCS again and retry.</div>';
        }

        try {
            $token = SsoToken::fromConfig($config, $clock, $random)->mint($adminId);
        } catch (Throwable $t) {
            Outbox::log('error', 'SSO token could not be minted', ['error' => substr($t->getMessage(), 0, 200)]);

            return '<div class="alert alert-danger" id="wagw-sso-error">The sign-in token could not be created. See the integration log.</div>';
        }
        Outbox::log('info', 'SSO launch', ['whmcs_admin_id' => $adminId]);

        return '<div class="wagw-sso">'
            .'<form method="post" action="'.$e(SsoToken::endpoint($config)).'" id="wagw-sso-form">'
            .'<input type="hidden" name="'.$e(SsoToken::FIELD).'" value="'.$e($token).'">'
            .'<p>Opening the WhatsApp inbox&hellip;</p>'
            .'<button type="submit" class="btn btn-success">Continue to the inbox</button>'
            .'</form>'
            .'<script>document.getElementById("wagw-sso-form").submit();</script>'
            .'</div>';
    }

    /** @param array<string, mixed> $view */
    public static function renderTemplate(array $view): string
    {
        $e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $link = static function (array $params) use ($view): string {
            $base = (string) $view['module_link'];

            return $base.(str_contains($base, '?') ? '&' : '?').http_build_query($params);
        };

        ob_start();
        try {
            include self::TEMPLATE;
        } catch (Throwable $t) {
            ob_end_clean();
            throw $t;
        }

        return (string) ob_get_clean();
    }

    private static function formatSkew(int $skew): string
    {
        if ($skew === 0) {
            return '0 s';
        }

        return abs($skew).' s ('.($skew > 0 ? 'WHMCS ahead' : 'WHMCS behind').')';
    }

    private static function sameOrigin(string $url, string $base): bool
    {
        $a = parse_url($url);
        $b = parse_url($base);
        if (!is_array($a) || !is_array($b)) {
            return false;
        }

        return strtolower($a['scheme'] ?? '') === 'https'
            && strtolower($a['host'] ?? '') === strtolower($b['host'] ?? '')
            && ($a['port'] ?? 443) === ($b['port'] ?? 443);
    }
}
