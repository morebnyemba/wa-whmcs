<?php

declare(strict_types=1);

namespace WHMCS\Module\Addon\Wagw\Dispatch;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Schema\Blueprint;
use Throwable;
use WHMCS\Database\Capsule;
use WHMCS\Module\Addon\Wagw\Capture\EventMapper;
use WHMCS\Module\Addon\Wagw\Config;
use WHMCS\Module\Addon\Wagw\Documents\InvoicePdf;
use WHMCS\Module\Addon\Wagw\Outbox\Outbox;

/**
 * Outbox dispatcher (ARCHITECTURE.md §9.2, ADR-004, FR-2). Run from cron/dispatch.php every minute and
 * from WHMCS's AfterCronJob hook as a fallback.
 *
 * One run:
 *   1. single runner: GET_LOCK on MySQL/MariaDB (a lease row in mod_wagw_state on other drivers); a second
 *      run exits at once with status 'locked'. The AfterCronJob fallback also skips when the dedicated cron
 *      finished a run in the last FALLBACK_IDLE_SECONDS.
 *   2. client backfill: one page of BACKFILL_PAGE_SIZE clients recorded as client.upserted (needs
 *      capture_enabled only; local database work, no network).
 *   3. dispatch: claim due pending rows; before posting a batch, upload the invoice PDF of each invoice event
 *      in it (ADR-015, at most once per event, stopping PDF_RESERVE_SECONDS before the deadline), then in batches of Config::dispatchBatchSize() (max 50), POST
 *      /api/v1/events, apply per-event results (accepted|duplicate -> accepted, rejected -> rejected,
 *      missing -> retry). A failed request keeps the whole batch pending with Outbox backoff
 *      (1 min doubling to 60 min, never gives up) and ends the dispatch loop. No new batch starts after
 *      the time budget (40 s). Sending requires Config::isValid().
 *   4. heartbeat with the outbox backlog (skipped when central was unreachable during this run).
 *   5. prune accepted/rejected rows (30 days) and log rows (90 days), at most once per PRUNE_INTERVAL_SECONDS.
 *
 * Nothing here throws to the caller of runSafely(); failures go to mod_wagw_log. Repeated delivery
 * failures are logged when the error code changes and then at most once per ERROR_LOG_INTERVAL_SECONDS.
 */
final class Dispatcher
{
    public const BUDGET_SECONDS = 40;

    public const BACKFILL_PAGE_SIZE = 200;

    public const LOCK_LEASE_SECONDS = 120;

    public const FALLBACK_IDLE_SECONDS = 120;

    public const PRUNE_INTERVAL_SECONDS = 3600;

    public const ERROR_LOG_INTERVAL_SECONDS = 3600;

    public const STATE_TABLE = 'mod_wagw_state';

    public const SOURCE_CRON = 'cron';

    public const SOURCE_HOOK = 'after_cron_job';

    public const STATUS_OK = 'ok';

    public const STATUS_LOCKED = 'locked';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_ERROR = 'error';

    public const BACKFILL_RUNNING = 'running';

    public const BACKFILL_DONE = 'done';

    /** mod_wagw_state keys. */
    public const KEY_LOCK = 'dispatch_lock';

    public const KEY_LAST_RUN_AT = 'last_run_at';

    public const KEY_LAST_CRON_RUN_AT = 'last_cron_run_at';

    public const KEY_LAST_PRUNE_AT = 'last_prune_at';

    public const KEY_LAST_ERROR = 'last_error_code';

    public const KEY_LAST_ERROR_LOGGED_AT = 'last_error_logged_at';

    public const KEY_CONFIG_WARNED_AT = 'config_warned_at';

    public const KEY_BACKFILL_STATUS = 'backfill_status';

    /** ADR-015: mod_wagw_state rows "pdf:<sha1 of event_key>" mark events whose PDF central has. */
    public const PDF_STATE_PREFIX = 'pdf:';

    public const KEY_PDF_UNAVAILABLE_LOGGED_AT = 'pdf_unavailable_logged_at';

    /** No new PDF is generated when less than this is left of the run's budget. */
    public const PDF_RESERVE_SECONDS = 12;

    public const PDF_STATE_RETENTION_DAYS = 30;

    public const KEY_BACKFILL_CURSOR = 'backfill_cursor';

    public const KEY_BACKFILL_RECORDED = 'backfill_recorded';

    public const KEY_BACKFILL_STARTED_AT = 'backfill_started_at';

    public const KEY_BACKFILL_COMPLETED_AT = 'backfill_completed_at';

    /** @var callable(): DateTimeImmutable */
    private $clock;

    private ?Client $client;

    private ?string $lockToken = null;

    private ?string $mysqlLockName = null;

    private InvoicePdf $pdf;

    /**
     * @param null|Client   $client signed client; built from $config when null and the config is valid
     * @param null|callable $clock  fn(): DateTimeImmutable, used for the budget, backoff and state; defaults to UTC now
     */
    public function __construct(private readonly Config $config, ?Client $client = null, ?callable $clock = null, ?InvoicePdf $pdf = null)
    {
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->client = $client;
        $this->pdf = $pdf ?? new InvoicePdf();
    }

    /**
     * Entry point for cron/dispatch.php and the AfterCronJob hook. Never throws.
     *
     * @return array<string, mixed> the run summary (see run()), or ['status' => 'error'|'skipped', 'reason' => ...]
     */
    public static function runSafely(string $source = self::SOURCE_CRON, int $budgetSeconds = self::BUDGET_SECONDS, ?Config $config = null, ?callable $transport = null, ?callable $clock = null): array
    {
        try {
            if (!Outbox::schemaExists()) {
                return ['status' => self::STATUS_SKIPPED, 'reason' => 'schema_missing'];
            }
            $config ??= Config::load();
            $client = $config->isValid() ? Client::fromConfig($config, $transport) : null;

            return (new self($config, $client, $clock))->run($budgetSeconds, $source);
        } catch (Throwable $e) {
            Outbox::log('error', 'Dispatcher failed', ['source' => $source, 'exception' => $e::class, 'error' => self::safeError($e)]);

            return ['status' => self::STATUS_ERROR, 'reason' => 'exception'];
        }
    }

    /**
     * One dispatcher run. May throw on database errors (runSafely() catches); the lock is always released.
     *
     * @return array{status:string, reason:?string, source:string, batches:int, sent:int, accepted:int, rejected:int, retried:int, backfilled:int, backfill_status:?string, heartbeat:?bool, pruned:?array{outbox:int, log:int}, error:?string}
     */
    public function run(int $budgetSeconds = self::BUDGET_SECONDS, string $source = self::SOURCE_CRON): array
    {
        $summary = [
            'status' => self::STATUS_OK,
            'reason' => null,
            'source' => $source,
            'batches' => 0,
            'sent' => 0,
            'accepted' => 0,
            'rejected' => 0,
            'retried' => 0,
            'backfilled' => 0,
            'backfill_status' => null,
            'heartbeat' => null,
            'pruned' => null,
            'error' => null,
        ];

        self::ensureStateSchema();
        $started = $this->now();

        if ($source === self::SOURCE_HOOK) {
            $lastCron = $this->stateTime(self::KEY_LAST_CRON_RUN_AT);
            if ($lastCron !== null && $started->getTimestamp() - $lastCron->getTimestamp() < self::FALLBACK_IDLE_SECONDS) {
                return ['status' => self::STATUS_SKIPPED, 'reason' => 'cron_active'] + $summary;
            }
        }

        if (!$this->acquireLock()) {
            return ['status' => self::STATUS_LOCKED, 'reason' => 'another_run_active'] + $summary;
        }

        try {
            $deadline = (float) $started->format('U.u') + max(0, $budgetSeconds);

            if ($this->config->captureEnabled()) {
                $backfill = $this->backfillPage();
                $summary['backfilled'] = $backfill['recorded'];
            }
            $summary['backfill_status'] = $this->state(self::KEY_BACKFILL_STATUS);

            if (!$this->config->isValid() || $this->client === null) {
                $this->warnInvalidConfig();
                $summary['status'] = self::STATUS_SKIPPED;
                $summary['reason'] = 'not_configured';
            } else {
                $networkError = $this->dispatch($deadline, $summary);
                $summary['heartbeat'] = $networkError ? null : $this->heartbeat();
            }

            $summary['pruned'] = $this->pruneIfDue();

            $this->setState(self::KEY_LAST_RUN_AT, $this->fmt($this->now()));
            if ($source === self::SOURCE_CRON) {
                $this->setState(self::KEY_LAST_CRON_RUN_AT, $this->fmt($this->now()));
            }
        } finally {
            $this->releaseLock();
        }

        return $summary;
    }

    /**
     * Restart the client backfill from the first client (for an admin "resync directory" action).
     */
    public static function startBackfill(?DateTimeImmutable $now = null): void
    {
        self::ensureStateSchema();
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $ts = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        self::writeState(self::KEY_BACKFILL_STATUS, self::BACKFILL_RUNNING, $ts);
        self::writeState(self::KEY_BACKFILL_CURSOR, '0', $ts);
        self::writeState(self::KEY_BACKFILL_RECORDED, '0', $ts);
        self::writeState(self::KEY_BACKFILL_STARTED_AT, $ts, $ts);
        self::writeState(self::KEY_BACKFILL_COMPLETED_AT, '', $ts);
    }

    /**
     * @return array{status:?string, cursor:int, recorded:int, started_at:?string, completed_at:?string}
     */
    public static function backfillState(): array
    {
        self::ensureStateSchema();
        $get = static fn (string $k): ?string => self::readState($k);

        return [
            'status' => $get(self::KEY_BACKFILL_STATUS),
            'cursor' => (int) ($get(self::KEY_BACKFILL_CURSOR) ?? 0),
            'recorded' => (int) ($get(self::KEY_BACKFILL_RECORDED) ?? 0),
            'started_at' => ($v = $get(self::KEY_BACKFILL_STARTED_AT)) === '' ? null : $v,
            'completed_at' => ($v = $get(self::KEY_BACKFILL_COMPLETED_AT)) === '' ? null : $v,
        ];
    }

    /**
     * One backfill page: the next BACKFILL_PAGE_SIZE clients by id after the cursor, each recorded as
     * client.upserted (insert-ignore, so unchanged snapshots already in the outbox are not duplicated).
     * Starts automatically on the first run; once done it stays done until startBackfill().
     *
     * @return array{clients:int, recorded:int, done:bool}
     */
    public function backfillPage(): array
    {
        $status = $this->state(self::KEY_BACKFILL_STATUS);
        if ($status === null) {
            self::startBackfill($this->now());
            $status = self::BACKFILL_RUNNING;
        }
        if ($status !== self::BACKFILL_RUNNING) {
            return ['clients' => 0, 'recorded' => 0, 'done' => true];
        }

        $cursor = (int) ($this->state(self::KEY_BACKFILL_CURSOR) ?? 0);
        $ids = Capsule::table('tblclients')
            ->where('id', '>', $cursor)
            ->orderBy('id')
            ->limit(self::BACKFILL_PAGE_SIZE)
            ->pluck('id');

        $mapper = new EventMapper($this->config, null, $this->clock);
        $now = $this->now();
        $recorded = 0;
        $clients = 0;
        foreach ($ids as $id) {
            $id = (int) $id;
            $clients++;
            $cursor = max($cursor, $id);
            try {
                $event = $mapper->clientUpserted($id);
                if ($event !== null && Outbox::record($event['event_key'], $event['event_type'], $event['payload'], $now)) {
                    $recorded++;
                }
            } catch (Throwable $e) {
                Outbox::log('error', 'Client backfill failed for a client', ['client_id' => $id, 'exception' => $e::class, 'error' => self::safeError($e)]);
            }
        }

        $ts = $this->fmt($now);
        $total = (int) ($this->state(self::KEY_BACKFILL_RECORDED) ?? 0) + $recorded;
        self::writeState(self::KEY_BACKFILL_CURSOR, (string) $cursor, $ts);
        self::writeState(self::KEY_BACKFILL_RECORDED, (string) $total, $ts);

        $done = $clients < self::BACKFILL_PAGE_SIZE;
        if ($done) {
            self::writeState(self::KEY_BACKFILL_STATUS, self::BACKFILL_DONE, $ts);
            self::writeState(self::KEY_BACKFILL_COMPLETED_AT, $ts, $ts);
            Outbox::log('info', 'Client backfill completed', ['events_recorded' => $total, 'last_client_id' => $cursor]);
        }

        return ['clients' => $clients, 'recorded' => $recorded, 'done' => $done];
    }

    /**
     * Create mod_wagw_state (key/value) when missing. Safe to call repeatedly.
     */
    public static function ensureStateSchema(): void
    {
        $schema = Capsule::schema();
        if ($schema->hasTable(self::STATE_TABLE)) {
            return;
        }
        $schema->create(self::STATE_TABLE, static function (Blueprint $t): void {
            $t->string('name', 64)->primary();
            $t->string('value', 255)->default('');
            $t->dateTime('updated_at');
        });
    }

    // ------------------------------------------------------------------ dispatch

    /**
     * @param array<string, mixed> $summary updated in place
     *
     * @return bool true when central was unreachable (network error) during this run
     */
    private function dispatch(float $deadline, array &$summary): bool
    {
        $batchSize = min(Config::MAX_BATCH_SIZE, $this->config->dispatchBatchSize());
        $failure = null;

        while ((float) $this->now()->format('U.u') < $deadline) {
            $rows = Outbox::claimBatch($batchSize, $this->now());
            if ($rows === []) {
                break;
            }
            $summary['batches']++;
            $summary['sent'] += count($rows);

            $this->sendInvoicePdfs($rows, $deadline);
            $response = $this->client->postEvents(array_map(static fn (array $r): array => $r['payload'], $rows));
            $keys = array_map(static fn (array $r): string => $r['event_key'], $rows);

            $results = $response->ok() ? $response->get('results') : null;
            if (!is_array($results)) {
                $code = $response->ok() ? 'invalid_response' : (string) $response->errorCode();
                $summary['retried'] += Outbox::markRetry($keys, self::errorText($code, $response), $this->now());
                $failure = ['code' => $code, 'status' => $response->status, 'message' => $response->ok() ? 'Response has no results array' : (string) $response->errorMessage(), 'request_id' => $response->requestId()];
                break;
            }

            $applied = $this->applyResults($rows, $results);
            $summary['accepted'] += $applied['accepted'];
            $summary['rejected'] += $applied['rejected'];
            $summary['retried'] += $applied['retried'];
        }

        if ($failure !== null) {
            $summary['error'] = $failure['code'];
            $this->noteFailure($failure);

            return $failure['code'] === 'network_error';
        }
        if ($summary['batches'] > 0) {
            $this->noteRecovery();
        }

        return false;
    }

    /**
     * ADR-015: uploads the invoice PDF of each invoice event in the batch before the events themselves, so the
     * dashboard has it when it plans the notification. Best effort: a missing PDF only means the dashboard
     * sends the text version after its wait. Never logs anything from the invoice but its id.
     *
     * @param list<array{id:int, event_key:string, event_type:string, payload:array<string,mixed>, attempts:int}> $rows
     */
    private function sendInvoicePdfs(array $rows, float $deadline): void
    {
        if (!$this->config->invoicePdfEnabled() || $this->client === null) {
            return;
        }
        $done = [];
        foreach ($rows as $row) {
            if (!in_array($row['event_type'], InvoicePdf::EVENT_TYPES, true)) {
                continue;
            }
            $invoiceId = InvoicePdf::invoiceIdOf($row['payload']);
            $key = self::PDF_STATE_PREFIX.sha1($row['event_key']);
            if ($invoiceId === null || isset($done[$invoiceId]) || $this->state($key) !== null) {
                continue;
            }
            if ((float) $this->now()->format('U.u') > $deadline - self::PDF_RESERVE_SECONDS) {
                return; // the next run picks up where this one stopped (events already sent fall back to text)
            }
            if (!$this->pdf->available()) {
                $this->logPdfUnavailable();

                return;
            }

            $pdf = $this->pdf->generate($invoiceId);
            if ($pdf === null) {
                Outbox::log('warning', 'Invoice PDF could not be generated', ['invoice_id' => $invoiceId, 'event_type' => $row['event_type']]);
                $this->setState($key, 'failed');

                continue;
            }
            $response = $this->client->postInvoicePdf($invoiceId, InvoicePdf::invoiceNumberOf($row['payload']), $pdf);
            if ($response->ok()) {
                $done[$invoiceId] = true;
                $this->setState($key, 'sent');

                continue;
            }
            Outbox::log('warning', 'Invoice PDF upload failed', ['invoice_id' => $invoiceId, 'code' => $response->errorCode(), 'status' => $response->status, 'request_id' => $response->requestId()]);
            if ($response->status === 0 || $response->isRetryable()) {
                return; // central unreachable or busy: the batch post will report it; retried next run
            }
            $this->setState($key, 'refused');
        }
    }

    private function logPdfUnavailable(): void
    {
        $last = $this->stateTime(self::KEY_PDF_UNAVAILABLE_LOGGED_AT);
        if ($last !== null && $this->now()->getTimestamp() - $last->getTimestamp() < 86400) {
            return;
        }
        $this->setState(self::KEY_PDF_UNAVAILABLE_LOGGED_AT, $this->fmt($this->now()));
        Outbox::log('warning', 'WHMCS pdfInvoice() is not available, so invoice PDFs are not sent. Invoice notifications fall back to text.', []);
    }

    /**
     * @param list<array{id:int, event_key:string, event_type:string, payload:array<string,mixed>, attempts:int}> $rows
     * @param array<mixed>                                                                                         $results
     *
     * @return array{accepted:int, rejected:int, retried:int}
     */
    private function applyResults(array $rows, array $results): array
    {
        $byKey = [];
        foreach ($results as $result) {
            if (is_array($result) && is_string($result['event_key'] ?? null) && is_string($result['result'] ?? null)) {
                $byKey[$result['event_key']] = $result;
            }
        }

        $accepted = [];
        $missing = [];
        $rejected = 0;
        $now = $this->now();
        foreach ($rows as $row) {
            $result = $byKey[$row['event_key']] ?? null;
            $outcome = $result['result'] ?? null;
            if ($outcome === 'accepted' || $outcome === 'duplicate') {
                $accepted[] = $row['event_key'];
            } elseif ($outcome === 'rejected') {
                $reason = is_string($result['reason'] ?? null) && $result['reason'] !== '' ? $result['reason'] : 'rejected';
                $rejected += Outbox::markRejected($row['event_key'], 'rejected: '.$reason, $now);
                Outbox::log('warning', 'Event rejected by central', ['event_key' => $row['event_key'], 'event_type' => $row['event_type'], 'reason' => $reason]);
            } else {
                $missing[] = $row['event_key'];
            }
        }

        $retried = 0;
        if ($missing !== []) {
            $retried = Outbox::markRetry($missing, 'missing_result: central returned no result for this event', $now);
            Outbox::log('warning', 'Central returned no result for some events', ['count' => count($missing), 'first_event_key' => $missing[0]]);
        }

        return ['accepted' => Outbox::markAccepted($accepted, $now), 'rejected' => $rejected, 'retried' => $retried];
    }

    private function heartbeat(): bool
    {
        $response = $this->client->heartbeat(Config::ADDON_VERSION, Outbox::backlog());
        if (!$response->ok()) {
            Outbox::log('warning', 'Heartbeat failed', ['code' => $response->errorCode(), 'status' => $response->status, 'request_id' => $response->requestId()]);

            return false;
        }

        return true;
    }

    /** @return null|array{outbox:int, log:int} */
    private function pruneIfDue(): ?array
    {
        $now = $this->now();
        $last = $this->stateTime(self::KEY_LAST_PRUNE_AT);
        if ($last !== null && $now->getTimestamp() - $last->getTimestamp() < self::PRUNE_INTERVAL_SECONDS) {
            return null;
        }
        $pruned = Outbox::prune($now);
        Capsule::table(self::STATE_TABLE)->where('name', 'like', self::PDF_STATE_PREFIX.'%')
            ->where('updated_at', '<', $this->fmt($now->modify('-'.self::PDF_STATE_RETENTION_DAYS.' days')))->delete();
        $this->setState(self::KEY_LAST_PRUNE_AT, $this->fmt($now));
        if ($pruned['outbox'] > 0 || $pruned['log'] > 0) {
            Outbox::log('info', 'Pruned old rows', $pruned, $now);
        }

        return $pruned;
    }

    /** @param array{code:string, status:int, message:string, request_id:?string} $failure */
    private function noteFailure(array $failure): void
    {
        $now = $this->now();
        $lastCode = $this->state(self::KEY_LAST_ERROR);
        $lastLogged = $this->stateTime(self::KEY_LAST_ERROR_LOGGED_AT);
        $due = $lastCode !== $failure['code'] || $lastLogged === null
            || $now->getTimestamp() - $lastLogged->getTimestamp() >= self::ERROR_LOG_INTERVAL_SECONDS;

        $this->setState(self::KEY_LAST_ERROR, $failure['code']);
        if (!$due) {
            return;
        }
        $this->setState(self::KEY_LAST_ERROR_LOGGED_AT, $this->fmt($now));
        $level = in_array($failure['code'], ['network_error', 'invalid_response'], true) || $failure['status'] === 429 || $failure['status'] >= 500 ? 'warning' : 'error';
        Outbox::log($level, 'Event delivery failed; events stay pending and will be retried', [
            'code' => $failure['code'],
            'status' => $failure['status'],
            'error' => substr($failure['message'], 0, 200),
            'request_id' => $failure['request_id'],
            'backlog' => Outbox::backlog(),
        ], $now);
    }

    private function noteRecovery(): void
    {
        $last = $this->state(self::KEY_LAST_ERROR);
        if ($last === null || $last === '') {
            return;
        }
        $this->setState(self::KEY_LAST_ERROR, '');
        $this->setState(self::KEY_LAST_ERROR_LOGGED_AT, '');
        Outbox::log('info', 'Event delivery recovered', ['previous_error' => $last]);
    }

    private function warnInvalidConfig(): void
    {
        $now = $this->now();
        $last = $this->stateTime(self::KEY_CONFIG_WARNED_AT);
        if ($last !== null && $now->getTimestamp() - $last->getTimestamp() < self::ERROR_LOG_INTERVAL_SECONDS) {
            return;
        }
        $this->setState(self::KEY_CONFIG_WARNED_AT, $this->fmt($now));
        Outbox::log('warning', 'Dispatcher is not sending: the addon configuration is incomplete or invalid', [
            'errors' => $this->config->errors(),
            'backlog' => Outbox::backlog(),
        ], $now);
    }

    private static function errorText(string $code, Response $response): string
    {
        $message = $response->ok() ? 'invalid response' : (string) $response->errorMessage();

        return substr($code.': '.$message, 0, 255);
    }

    // ------------------------------------------------------------------ single runner

    private function acquireLock(): bool
    {
        $connection = Capsule::connection();
        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            // GET_LOCK is server-wide: scope the name to this WHMCS database (max 64 chars).
            $name = 'wagw_dispatch_'.substr(sha1((string) $connection->getDatabaseName()), 0, 16);
            $row = $connection->selectOne('SELECT GET_LOCK(?, 0) AS l', [$name]);
            if ((int) ($row->l ?? 0) !== 1) {
                return false;
            }
            $this->mysqlLockName = $name;

            return true;
        }

        // Other drivers (tests, SQLite): an atomic conditional UPDATE on a lease row.
        $now = $this->now();
        $table = Capsule::table(self::STATE_TABLE);
        $table->insertOrIgnore(['name' => self::KEY_LOCK, 'value' => '', 'updated_at' => '1970-01-01 00:00:00']);
        $token = bin2hex(random_bytes(16));
        $cutoff = $this->fmt($now->modify('-'.self::LOCK_LEASE_SECONDS.' seconds'));
        $won = Capsule::table(self::STATE_TABLE)
            ->where('name', self::KEY_LOCK)
            ->where(static function ($q) use ($cutoff): void {
                $q->where('value', '')->orWhere('updated_at', '<', $cutoff);
            })
            ->update(['value' => $token, 'updated_at' => $this->fmt($now)]);
        if ($won !== 1) {
            return false;
        }
        $this->lockToken = $token;

        return true;
    }

    private function releaseLock(): void
    {
        try {
            if ($this->mysqlLockName !== null) {
                Capsule::connection()->selectOne('SELECT RELEASE_LOCK(?) AS r', [$this->mysqlLockName]);
                $this->mysqlLockName = null;
            }
            if ($this->lockToken !== null) {
                Capsule::table(self::STATE_TABLE)->where('name', self::KEY_LOCK)->where('value', $this->lockToken)->update(['value' => '']);
                $this->lockToken = null;
            }
        } catch (Throwable $e) {
            Outbox::log('warning', 'Could not release the dispatcher lock', ['exception' => $e::class]);
        }
    }

    // ------------------------------------------------------------------ state

    private function state(string $key): ?string
    {
        return self::readState($key);
    }

    private function stateTime(string $key): ?DateTimeImmutable
    {
        $v = $this->state($key);
        if ($v === null || $v === '') {
            return null;
        }
        $t = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $v, new DateTimeZone('UTC'));

        return $t === false ? null : $t;
    }

    private function setState(string $key, string $value): void
    {
        self::writeState($key, $value, $this->fmt($this->now()));
    }

    private static function readState(string $key): ?string
    {
        $v = Capsule::table(self::STATE_TABLE)->where('name', $key)->value('value');

        return $v === null ? null : (string) $v;
    }

    private static function writeState(string $key, string $value, string $ts): void
    {
        $value = substr($value, 0, 255);
        $updated = Capsule::table(self::STATE_TABLE)->where('name', $key)->update(['value' => $value, 'updated_at' => $ts]);
        if ($updated === 0 && !Capsule::table(self::STATE_TABLE)->where('name', $key)->exists()) {
            Capsule::table(self::STATE_TABLE)->insertOrIgnore(['name' => $key, 'value' => $value, 'updated_at' => $ts]);
        }
    }

    private function now(): DateTimeImmutable
    {
        return ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
    }

    private function fmt(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Exception message without SQL detail (it may contain data). */
    private static function safeError(Throwable $e): string
    {
        $message = $e->getMessage();
        $cut = strpos($message, '(SQL:');
        if ($cut === false) {
            $cut = strpos($message, '(Connection:');
        }

        return substr($cut === false ? $message : rtrim(substr($message, 0, $cut)), 0, 200);
    }
}
