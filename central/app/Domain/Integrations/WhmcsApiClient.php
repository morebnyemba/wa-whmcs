<?php

namespace App\Domain\Integrations;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Read-only WHMCS External API client (§5.4 central.integrations, §8.3, ADR-008).
 *
 * - One POST per call to {whmcs_base_url}/includes/api.php with the installation's API identifier and
 *   secret (encrypted columns), responsetype=json [VERIFY endpoint and command names on the live docs].
 * - Explicit timeouts on every call: connect WAGW_WHMCS_CONNECT_TIMEOUT (default 5 s), total
 *   WAGW_WHMCS_TIMEOUT (default 10 s), read through config('wagw.whmcs.*') with those defaults.
 * - Only §8.2 allowlisted client fields are taken from a response; everything else is dropped.
 * - Errors are WhmcsApiException with a fixed, secret-free code; WHMCS's own error text is never surfaced
 *   or logged (it can echo request data). Logs carry the installation id and the code only.
 * - Results are cached (CACHE_SECONDS); cache keys never contain the search term in clear.
 *
 * T-19 customer panel reads (FR-12, §7.4): clientPanel() combines GetClientsProducts, GetClientsDomains and
 * GetInvoices (status Unpaid) into an allowlisted summary cached PANEL_CACHE_SECONDS under
 * whmcs:{installation}:client:{id}:panel. Failures are never cached. Money becomes integer minor units +
 * ISO 4217 code, parsed from WHMCS's decimal strings without floats. The credential needs only these read
 * commands (docs/runbooks/whmcs-api-role.md).
 */
class WhmcsApiClient
{
    public const API_PATH = '/includes/api.php';

    public const CONNECT_TIMEOUT = 5;

    public const TIMEOUT = 10;

    public const CACHE_SECONDS = 300;

    public const MAX_SEARCH_RESULTS = 25;

    public const PANEL_CACHE_SECONDS = 300;

    /** Rows asked for per panel list; a 'more' flag says when WHMCS has more. */
    public const PANEL_LIMIT = 50;

    /** The External API commands the read-only API role must allow (and nothing else). */
    public const READ_COMMANDS = ['GetClients', 'GetClientsDetails', 'GetClientsProducts', 'GetClientsDomains', 'GetInvoices'];

    /** ISO 4217 minor-unit exponents that are not 2. */
    private const CURRENCY_EXPONENTS = [
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0, 'KMF' => 0, 'KRW' => 0,
        'PYG' => 0, 'RWF' => 0, 'UGX' => 0, 'UYI' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0, 'XOF' => 0,
        'XPF' => 0, 'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
    ];

    public function isConfigured(Installation $installation): bool
    {
        return $installation->isActive()
            && (string) $installation->whmcs_base_url !== ''
            && (string) $installation->whmcs_api_identifier_enc !== ''
            && (string) $installation->whmcs_api_secret_enc !== '';
    }

    /**
     * Calls one External API action and returns the decoded JSON (result = success).
     *
     * @param  array<string, scalar>  $params
     * @return array<string, mixed>
     *
     * @throws WhmcsApiException
     */
    public function call(Installation $installation, string $action, array $params = []): array
    {
        if (! $this->isConfigured($installation)) {
            throw new WhmcsApiException('not_configured');
        }

        $url = rtrim((string) $installation->whmcs_base_url, '/').self::API_PATH;
        $form = array_merge($params, [
            'identifier' => (string) $installation->whmcs_api_identifier_enc,
            'secret' => (string) $installation->whmcs_api_secret_enc,
            'action' => $action,
            'responsetype' => 'json',
        ]);

        // One quick retry for a dropped connection or a 502/503/504 from a proxy (0.2.7): on-demand reads
        // ("Sync now", panel Refresh) should not fail on a single blip. Never retried: auth or API errors.
        $response = null;
        for ($try = 1; $try <= 2; $try++) {
            try {
                $response = Http::asForm()->acceptJson()
                    ->connectTimeout((int) config('wagw.whmcs.connect_timeout', self::CONNECT_TIMEOUT))
                    ->timeout((int) config('wagw.whmcs.timeout', self::TIMEOUT))
                    ->post($url, $form);
            } catch (ConnectionException) {
                if ($try === 1) {
                    usleep(300000);

                    continue;
                }
                throw $this->fail($installation, $action, 'unreachable');
            } catch (Throwable) {
                throw $this->fail($installation, $action, 'request_failed');
            }
            if ($try === 1 && in_array($response->status(), [502, 503, 504], true)) {
                usleep(300000);

                continue;
            }
            break;
        }

        $json = $response->json();
        if (! is_array($json)) {
            // An HTML page instead of JSON is almost always a hosting bot check or firewall page.
            $looksHtml = stripos(ltrim(substr($response->body(), 0, 512)), '<') === 0;
            throw $this->fail($installation, $action, $looksHtml ? 'blocked' : ($response->successful() ? 'invalid_response' : 'http_'.$response->status()));
        }
        if (($json['result'] ?? null) !== 'success') {
            throw $this->fail($installation, $action, self::apiErrorCode($json['message'] ?? null));
        }
        if (! $response->successful()) {
            throw $this->fail($installation, $action, 'http_'.$response->status());
        }

        return $json;
    }

    /**
     * Client search via GetClients (search matches the start of email, first/last/full name or company
     * [VERIFY]). Cached CACHE_SECONDS per (installation, term).
     *
     * @return list<array{whmcs_client_id: int, first_name: string, last_name: string, company: ?string, email: string, status: string}>
     *
     * @throws WhmcsApiException
     */
    public function searchClients(Installation $installation, string $term, int $limit = self::MAX_SEARCH_RESULTS): array
    {
        $term = trim($term);
        $limit = max(1, min($limit, self::MAX_SEARCH_RESULTS));
        if ($term === '') {
            return [];
        }

        $key = sprintf('whmcs:%d:search:%s:%d', $installation->id, hash('sha256', mb_strtolower($term)), $limit);

        return Cache::remember($key, self::CACHE_SECONDS, function () use ($installation, $term, $limit) {
            $json = $this->call($installation, 'GetClients', ['search' => $term, 'limitstart' => 0, 'limitnum' => $limit]);
            $rows = $json['clients']['client'] ?? [];
            if (! is_array($rows)) {
                return [];
            }

            $out = [];
            foreach (array_slice(array_values($rows), 0, $limit) as $row) {
                if (! is_array($row) || ! is_numeric($row['id'] ?? null) || (int) $row['id'] < 1) {
                    continue;
                }
                $out[] = [
                    'whmcs_client_id' => (int) $row['id'],
                    'first_name' => self::str($row['firstname'] ?? null) ?? '',
                    'last_name' => self::str($row['lastname'] ?? null) ?? '',
                    'company' => self::str($row['companyname'] ?? null),
                    'email' => self::str($row['email'] ?? null) ?? '',
                    'status' => self::str($row['status'] ?? null) ?? '',
                ];
            }

            return $out;
        });
    }

    /**
     * One client via GetClientsDetails, mapped to the §8.2 client snapshot shape DirectoryUpserter takes
     * (no consent and no WhatsApp custom field: the API does not carry them; they stay 'unknown' / NULL
     * until the addon's next push). Null when WHMCS says the client does not exist.
     *
     * @return array{id: int, first_name: ?string, last_name: ?string, company: ?string, email: ?string, country: ?string, phone_raw: ?string, status: ?string}|null
     *
     * @throws WhmcsApiException
     */
    public function getClient(Installation $installation, int $whmcsClientId): ?array
    {
        try {
            $json = $this->call($installation, 'GetClientsDetails', ['clientid' => $whmcsClientId, 'stats' => 'false']);
        } catch (WhmcsApiException $e) {
            if ($e->reason === 'api_error') {
                return null; // "Client Not Found" is reported as result=error
            }
            throw $e;
        }

        $c = is_array($json['client'] ?? null) ? $json['client'] : $json;
        $id = $c['id'] ?? $c['userid'] ?? null;
        if (! is_numeric($id) || (int) $id !== $whmcsClientId) {
            return null;
        }

        return [
            'id' => $whmcsClientId,
            'first_name' => self::str($c['firstname'] ?? null),
            'last_name' => self::str($c['lastname'] ?? null),
            'company' => self::str($c['companyname'] ?? null),
            'email' => self::str($c['email'] ?? null),
            'country' => self::str($c['countrycode'] ?? $c['country'] ?? null),
            'phone_raw' => self::str($c['phonenumberformatted'] ?? $c['phonenumber'] ?? null),
            'status' => self::str($c['status'] ?? null),
        ];
    }

    public static function panelCacheKey(int $installationId, int $whmcsClientId): string
    {
        return sprintf('whmcs:%d:client:%d:panel', $installationId, $whmcsClientId);
    }

    /**
     * Services, domains and unpaid invoices of one client, cached PANEL_CACHE_SECONDS. $refresh skips the
     * cache (manual refresh button, or a newer event for the client). Only allowlisted fields are kept:
     * never passwords, usernames, server details, notes or payment data.
     *
     * @return array{services: list<array{id: int, product: string, domain: ?string, status: ?string, billing_cycle: ?string, next_due_date: ?string}>, services_more: bool, domains: list<array{id: int, domain: string, status: ?string, expiry_date: ?string, next_due_date: ?string}>, domains_more: bool, invoices: list<array{id: int, number: string, date: ?string, due_date: ?string, status: ?string, total: ?array{minor: int, currency: string, formatted: string}}>, invoices_more: bool, unpaid_totals: list<array{minor: int, currency: string, formatted: string}>, fetched_at: string, cached: bool}
     *
     * @throws WhmcsApiException
     */
    public function clientPanel(Installation $installation, int $whmcsClientId, bool $refresh = false): array
    {
        $key = self::panelCacheKey((int) $installation->id, $whmcsClientId);
        if (! $refresh) {
            $hit = Cache::get($key);
            if (is_array($hit)) {
                return ['cached' => true] + $hit;
            }
        }

        $panel = $this->fetchPanel($installation, $whmcsClientId);
        Cache::put($key, $panel, self::PANEL_CACHE_SECONDS);

        return ['cached' => false] + $panel;
    }

    public function forgetClientPanel(int $installationId, int $whmcsClientId): void
    {
        Cache::forget(self::panelCacheKey($installationId, $whmcsClientId));
    }

    /**
     * WHMCS admin area link to the client summary (clientssummary.php [VERIFY]); the admin folder name comes
     * from config wagw.whmcs.admin_path (WHMCS allows renaming it).
     */
    public static function profileUrl(Installation $installation, int $whmcsClientId): ?string
    {
        $base = rtrim((string) $installation->whmcs_base_url, '/');
        if (! preg_match('#^https?://#i', $base)) {
            return null;
        }
        $admin = trim((string) config('wagw.whmcs.admin_path', 'admin'), '/');

        return $base.'/'.($admin === '' ? '' : $admin.'/').'clientssummary.php?userid='.$whmcsClientId;
    }

    /**
     * Decimal string ("12.50", "-3", "1,234.5") to integer minor units without floats; null when unparsable.
     */
    public static function toMinor(mixed $amount, string $currency): ?int
    {
        if (is_float($amount)) {
            $amount = sprintf('%.6F', $amount); // only if WHMCS ever sends a JSON number; parsed as text below
        }
        if (! is_int($amount) && ! is_string($amount)) {
            return null;
        }
        $amount = str_replace([',', ' '], '', trim((string) $amount));
        if (! preg_match('/^(-?)(\d+)(?:\.(\d*))?$/', $amount, $m)) {
            return null;
        }
        $exp = self::exponent($currency);
        $fraction = $m[3] ?? '';
        $kept = str_pad(substr($fraction, 0, $exp), $exp, '0');
        $minor = (int) ltrim($m[2].$kept, '0');
        if (strlen($fraction) > $exp && (int) $fraction[$exp] >= 5) {
            $minor++; // round half up on the first dropped digit
        }

        return $m[1] === '-' ? -$minor : $minor;
    }

    /** @return array{minor: int, currency: string, formatted: string} */
    public static function money(int $minor, string $currency, string $prefix = '', string $suffix = ''): array
    {
        $exp = self::exponent($currency);
        $abs = (string) abs($minor);
        if ($exp > 0) {
            $abs = str_pad($abs, $exp + 1, '0', STR_PAD_LEFT);
            $number = number_format((int) substr($abs, 0, -$exp)).'.'.substr($abs, -$exp);
        } else {
            $number = number_format((int) $abs);
        }
        $text = ($minor < 0 ? '-' : '').($prefix !== '' || $suffix !== '' ? trim($prefix.$number.$suffix) : $number.' '.$currency);

        return ['minor' => $minor, 'currency' => $currency, 'formatted' => $text];
    }

    /** @return array<string, mixed> */
    private function fetchPanel(Installation $installation, int $whmcsClientId): array
    {
        // Sequential on purpose: a down WHMCS fails on the first call (one timeout, not three).
        $products = $this->call($installation, 'GetClientsProducts', ['clientid' => $whmcsClientId, 'limitstart' => 0, 'limitnum' => self::PANEL_LIMIT]);
        $domains = $this->call($installation, 'GetClientsDomains', ['clientid' => $whmcsClientId, 'limitstart' => 0, 'limitnum' => self::PANEL_LIMIT]);
        $invoices = $this->call($installation, 'GetInvoices', ['userid' => $whmcsClientId, 'status' => 'Unpaid', 'limitstart' => 0, 'limitnum' => self::PANEL_LIMIT, 'orderby' => 'duedate', 'order' => 'asc']);

        $services = [];
        foreach (self::rows($products, 'products', 'product') as $row) {
            if (! self::validId($row['id'] ?? null)) {
                continue;
            }
            $services[] = [
                'id' => (int) $row['id'],
                'product' => self::str($row['name'] ?? null) ?? self::str($row['translated_name'] ?? null) ?? 'Product',
                'domain' => self::str($row['domain'] ?? null),
                'status' => self::str($row['status'] ?? null),
                'billing_cycle' => self::str($row['billingcycle'] ?? null),
                'next_due_date' => self::date($row['nextduedate'] ?? null),
            ];
        }

        $domainRows = [];
        foreach (self::rows($domains, 'domains', 'domain') as $row) {
            $name = self::str($row['domainname'] ?? $row['domain'] ?? null);
            if (! self::validId($row['id'] ?? null) || $name === null) {
                continue;
            }
            $domainRows[] = [
                'id' => (int) $row['id'],
                'domain' => $name,
                'status' => self::str($row['status'] ?? null),
                'expiry_date' => self::date($row['expirydate'] ?? null),
                'next_due_date' => self::date($row['nextduedate'] ?? null),
            ];
        }

        $unpaid = [];
        $totals = [];
        foreach (self::rows($invoices, 'invoices', 'invoice') as $row) {
            if (! self::validId($row['id'] ?? null)) {
                continue;
            }
            $currency = strtoupper((string) (self::str($row['currencycode'] ?? null) ?? ''));
            $money = null;
            if (preg_match('/^[A-Z]{3}$/', $currency)) {
                $minor = self::toMinor($row['total'] ?? null, $currency);
                if ($minor !== null) {
                    $prefix = self::str($row['currencyprefix'] ?? null) ?? '';
                    $suffix = self::str($row['currencysuffix'] ?? null) ?? '';
                    $money = self::money($minor, $currency, $prefix, $suffix === '' ? '' : ' '.$suffix);
                    $totals[$currency] ??= ['minor' => 0, 'prefix' => $prefix, 'suffix' => $suffix === '' ? '' : ' '.$suffix];
                    $totals[$currency]['minor'] += $minor;
                }
            }
            $unpaid[] = [
                'id' => (int) $row['id'],
                'number' => self::str($row['invoicenum'] ?? null) ?? (string) (int) $row['id'],
                'date' => self::date($row['date'] ?? null),
                'due_date' => self::date($row['duedate'] ?? null),
                'status' => self::str($row['status'] ?? null),
                'total' => $money,
            ];
        }
        ksort($totals);

        return [
            'services' => $services,
            'services_more' => self::more($products, count($services)),
            'domains' => $domainRows,
            'domains_more' => self::more($domains, count($domainRows)),
            'invoices' => $unpaid,
            'invoices_more' => self::more($invoices, count($unpaid)),
            'unpaid_totals' => array_values(array_map(
                fn (string $code, array $t) => self::money($t['minor'], $code, $t['prefix'], $t['suffix']),
                array_keys($totals), $totals,
            )),
            'fetched_at' => now()->toIso8601String(),
        ];
    }

    /**
     * WHMCS wraps lists as {"products": {"product": [...]}} and returns "" or a missing key when empty.
     *
     * @param  array<string, mixed>  $json
     * @return list<array<string, mixed>>
     */
    private static function rows(array $json, string $outer, string $inner): array
    {
        $rows = $json[$outer][$inner] ?? [];
        if (! is_array($rows)) {
            return [];
        }
        if (isset($rows['id'])) {
            $rows = [$rows]; // a single row sometimes comes unwrapped [VERIFY]
        }

        return array_slice(array_values(array_filter($rows, 'is_array')), 0, self::PANEL_LIMIT);
    }

    /** @param  array<string, mixed>  $json */
    private static function more(array $json, int $shown): bool
    {
        $total = $json['totalresults'] ?? null;

        return is_numeric($total) && (int) $total > $shown;
    }

    private static function validId(mixed $id): bool
    {
        return is_numeric($id) && (int) $id > 0;
    }

    /** WHMCS uses 0000-00-00 for "no date". */
    private static function date(mixed $value): ?string
    {
        $value = self::str($value);
        if ($value === null || ! preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $m) || $m[1] === '0000-00-00') {
            return null;
        }

        return $m[1];
    }

    private static function exponent(string $currency): int
    {
        return self::CURRENCY_EXPONENTS[strtoupper($currency)] ?? 2;
    }

    /**
     * Maps WHMCS's error text to a fixed code; the text itself is never kept (it can echo request data).
     * auth_failed: wrong identifier/secret; ip_not_allowed: the dashboard's IP is not in WHMCS's API IP
     * allowlist; permission_denied: the API role lacks the command; api_error: anything else (including
     * "Client Not Found").
     */
    public static function apiErrorCode(mixed $message): string
    {
        $text = is_string($message) ? strtolower($message) : '';

        return match (true) {
            str_contains($text, 'invalid ip') => 'ip_not_allowed',
            str_contains($text, 'authentication failed'), str_contains($text, 'invalid identifier'),
            str_contains($text, 'invalid secret') => 'auth_failed',
            str_contains($text, 'permission') => 'permission_denied',
            default => 'api_error',
        };
    }

    /** Plain-language explanation of a WhmcsApiException reason, for admins (never contains secrets). */
    public static function explain(string $reason): string
    {
        return match (true) {
            $reason === 'not_configured' => 'The WHMCS API identifier and secret are not set for this installation (Settings > Installations).',
            $reason === 'auth_failed' => 'WHMCS rejected the API identifier or secret. Create new API credentials in WHMCS and save them in Settings > Installations.',
            $reason === 'ip_not_allowed' => 'WHMCS refused this dashboard\'s IP address. Add the dashboard server\'s IP under WHMCS Setup > General Settings > Security > API IP Access Restriction.',
            $reason === 'permission_denied' => 'The WHMCS API role is missing a permission. Allow GetClients, GetClientsDetails, GetClientsProducts, GetClientsDomains and GetInvoices.',
            $reason === 'blocked' => 'WHMCS answered with a web page instead of the API: a hosting firewall or bot check is blocking includes/api.php. Allow the dashboard server\'s IP for that path.',
            $reason === 'unreachable' => 'WHMCS could not be reached (connection failed or timed out). Check the WHMCS URL and try again.',
            str_starts_with($reason, 'http_') => 'WHMCS answered with HTTP '.substr($reason, 5).'. Check the WHMCS URL and that includes/api.php is reachable.',
            $reason === 'invalid_response' => 'WHMCS answered, but not with API data. Check the WHMCS URL.',
            default => 'WHMCS returned an error.',
        };
    }

    private function fail(Installation $installation, string $action, string $code): WhmcsApiException
    {
        Log::warning('WHMCS API call failed', ['installation_id' => $installation->id, 'action' => $action, 'code' => $code]);

        return new WhmcsApiException($code);
    }

    private static function str(mixed $value): ?string
    {
        if ($value === null || ! is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
