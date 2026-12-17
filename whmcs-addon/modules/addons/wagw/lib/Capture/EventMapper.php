<?php

declare(strict_types=1);

namespace WHMCS\Module\Addon\Wagw\Capture;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use WHMCS\Database\Capsule;
use WHMCS\Module\Addon\Wagw\Config;
use WHMCS\Module\Addon\Wagw\Outbox\Outbox;

/**
 * Turns a WHMCS hook call into zero or more allowlisted wagw.event.v1 envelopes (ARCHITECTURE.md §8.2,
 * ADR-004, §3.4) and, through capture(), writes them to the outbox.
 *
 * Rules:
 *  - Hooks never wait on the network: capture() only reads the WHMCS database and inserts into
 *    mod_wagw_outbox (insert-ignore on event_key). The dispatcher (T-08) sends later.
 *  - Everything comes from the WHMCS database by ID; hook parameters are used only for IDs, the
 *    reminder type and the email template name. EmailPreSend merge fields are never read, so values
 *    such as service_password can never enter a payload. allowlist() is a final guard on every envelope.
 *  - Money is {minor:int, currency, formatted}, converted from WHMCS decimal strings by string math
 *    (toMinor()); no float arithmetic anywhere.
 *  - capture() never throws: a failure is written to mod_wagw_log and WHMCS carries on.
 *
 * [VERIFY on staging] items are listed in INVOICE_REMINDER_TYPES and the registrar/EmailPreSend readers.
 */
final class EventMapper
{
    public const SCHEMA_VERSION = 1;

    /** Hooks registered by hooks.php => the event types they can produce. */
    public const HOOKS = [
        'ClientAdd' => ['client.created', 'client.upserted'],
        'ClientEdit' => ['client.upserted'],
        'InvoiceCreated' => ['invoice.created'],
        'InvoicePaymentReminder' => ['invoice.reminder', 'invoice.overdue'],
        'InvoicePaid' => ['invoice.paid'],
        'EmailPreSend' => ['payment.failed', 'domain.expiry_reminder'],
        'AfterModuleCreate' => ['service.activated'],
        'AfterModuleSuspend' => ['service.suspended'],
        'AfterModuleUnsuspend' => ['service.unsuspended'],
        'AfterModuleTerminate' => ['service.terminated'],
        'AfterRegistrarRegistration' => ['domain.registered'],
        'AfterRegistrarRenewal' => ['domain.renewed'],
        'TicketAdminReply' => ['ticket.replied'],
    ];

    private const MODULE_HOOK_TYPES = [
        'AfterModuleCreate' => 'service.activated',
        'AfterModuleSuspend' => 'service.suspended',
        'AfterModuleUnsuspend' => 'service.unsuspended',
        'AfterModuleTerminate' => 'service.terminated',
    ];

    /** Service events whose key carries the date, because they can legitimately repeat (§8.2). */
    private const DATED_SERVICE_TYPES = ['service.suspended', 'service.unsuspended'];

    /**
     * InvoicePaymentReminder 'type' values. The WHMCS hook reference (checked 2026-12-16) lists the
     * parameter but not its values. These are the values WHMCS core is known to pass; [VERIFY on staging].
     * Every value seen is written to mod_wagw_log ("InvoicePaymentReminder type observed") so the
     * staging run records the real values. Unknown values fall back to: contains "overdue" => overdue,
     * otherwise compare the invoice due date with today (past due => overdue, else reminder).
     */
    public const INVOICE_REMINDER_TYPES = [
        'reminder' => 'invoice.reminder',
        'firstoverdue' => 'invoice.overdue',
        'secondoverdue' => 'invoice.overdue',
        'thirdoverdue' => 'invoice.overdue',
    ];

    /** Used when the addon setting is empty (§8.2 defaults, [VERIFY names]). */
    public const DEFAULT_PAYMENT_FAILED_TEMPLATES = ['Credit Card Payment Failed'];

    public const DEFAULT_DOMAIN_REMINDER_TEMPLATES = ['Upcoming Domain Renewal Notice', 'Domain Expiry Notice'];

    /** Subject allowlist, identical to central EventSchema::SECTION_FIELDS. */
    public const SUBJECT_FIELDS = [
        'invoice' => ['id', 'number', 'total', 'balance', 'due_date', 'reminder_type'],
        'service' => ['id', 'product_name', 'domain', 'next_due_date'],
        'domain' => ['id', 'name', 'expiry_date'],
        'ticket' => ['id', 'tid', 'subject', 'department'],
        'payment' => ['invoice_id', 'reference', 'amount'],
    ];

    private const MONEY_FIELDS = ['minor', 'currency', 'formatted'];

    /** ISO 4217 minor-unit exponents that are not 2. */
    private const CURRENCY_EXPONENTS = [
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0, 'KMF' => 0, 'KRW' => 0,
        'PYG' => 0, 'RWF' => 0, 'UGX' => 0, 'UYI' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0, 'XOF' => 0, 'XPF' => 0,
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
    ];

    private readonly ClientSnapshot $snapshot;

    /** @var callable(): DateTimeImmutable */
    private $clock;

    public function __construct(private readonly Config $config, ?ClientSnapshot $snapshot = null, ?callable $clock = null)
    {
        $this->snapshot = $snapshot ?? new ClientSnapshot($config);
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * Hook entry point used by hooks.php. Never throws. Returns how many new outbox rows were inserted.
     *
     * @param array<string, mixed> $vars the hook parameters (never modified)
     */
    public static function capture(string $hook, array $vars, ?Config $config = null, ?callable $clock = null): int
    {
        try {
            if (!isset(self::HOOKS[$hook])) {
                return 0;
            }
            $config ??= Config::load();
            if (!$config->captureEnabled() || !Outbox::schemaExists()) {
                return 0;
            }
            $mapper = new self($config, null, $clock);
            $events = $mapper->map($hook, $vars);
            $now = $mapper->now();
        } catch (Throwable $e) {
            self::logFailure($hook, $e);

            return 0;
        }

        $inserted = 0;
        foreach ($events as $event) {
            try {
                if (Outbox::record($event['event_key'], $event['event_type'], $event['payload'], $now)) {
                    $inserted++;
                }
            } catch (Throwable $e) {
                self::logFailure($hook, $e, $event['event_type']);
            }
        }

        return $inserted;
    }

    /**
     * Map one hook call to events. May throw (database errors, bad data); capture() catches.
     *
     * @param array<string, mixed> $vars
     *
     * @return list<array{event_key:string, event_type:string, payload:array<string, mixed>}>
     */
    public function map(string $hook, array $vars): array
    {
        return match ($hook) {
            'ClientAdd' => $this->clientAdd($vars),
            'ClientEdit' => $this->clientEdit($vars),
            'InvoiceCreated' => $this->invoiceCreated($vars),
            'InvoicePaymentReminder' => $this->invoicePaymentReminder($vars),
            'InvoicePaid' => $this->invoicePaid($vars),
            'EmailPreSend' => $this->emailPreSend($vars),
            'AfterModuleCreate', 'AfterModuleSuspend', 'AfterModuleUnsuspend', 'AfterModuleTerminate' => $this->moduleEvent($hook, $vars),
            'AfterRegistrarRegistration' => $this->registrarRegistration($vars),
            'AfterRegistrarRenewal' => $this->registrarRenewal($vars),
            'TicketAdminReply' => $this->ticketAdminReply($vars),
            default => [],
        };
    }

    /**
     * ClientAdd: client.created and client.upserted. Params: client_id / userid.
     * 'user_id' is deliberately not read: since WHMCS 8 it is the tblusers login ID, not the client ID.
     */
    public function clientAdd(array $vars): array
    {
        $userId = self::intVar($vars, 'client_id', 'userid');
        $client = $this->snapshot->forClient($userId);
        if ($client === null) {
            return [];
        }

        return [
            $this->event('client.created', 'client.created:'.$userId, $client, []),
            $this->upsertedFor($client),
        ];
    }

    /** ClientEdit: client.upserted. Params: userid. */
    public function clientEdit(array $vars): array
    {
        $event = $this->clientUpserted(self::intVar($vars, 'userid', 'client_id'));

        return $event === null ? [] : [$event];
    }

    /**
     * client.upserted for one client (also used by the T-08 backfill), or null when the client is missing.
     *
     * @return array{event_key:string, event_type:string, payload:array<string, mixed>}|null
     */
    public function clientUpserted(int $userId): ?array
    {
        $client = $this->snapshot->forClient($userId);

        return $client === null ? null : $this->upsertedFor($client);
    }

    /** InvoiceCreated (fires when the invoice leaves Draft). Params: invoiceid, status. */
    public function invoiceCreated(array $vars): array
    {
        $invoiceId = self::intVar($vars, 'invoiceid');
        $invoice = $this->invoiceRow($invoiceId);
        if ($invoice === null || strcasecmp((string) $invoice->status, 'Draft') === 0) {
            return [];
        }
        $client = $this->snapshot->forClient((int) $invoice->userid);
        if ($client === null) {
            return [];
        }

        return [$this->event('invoice.created', 'invoice.created:'.$invoiceId, $client, [
            'invoice' => $this->invoiceSection($invoice, $client['id']),
        ])];
    }

    /** InvoicePaymentReminder: invoice.reminder or invoice.overdue by 'type'. Params: invoiceid, type. */
    public function invoicePaymentReminder(array $vars): array
    {
        $invoiceId = self::intVar($vars, 'invoiceid');
        $type = is_scalar($vars['type'] ?? null) ? trim((string) $vars['type']) : '';
        $invoice = $this->invoiceRow($invoiceId);
        if ($invoice === null) {
            return [];
        }
        $eventType = self::classifyReminder($type, self::dateOrNull($invoice->duedate ?? null), $this->today());
        Outbox::log('info', 'InvoicePaymentReminder type observed', [
            'type' => $type, 'invoice_id' => $invoiceId, 'classified_as' => $eventType,
            'known_type' => isset(self::INVOICE_REMINDER_TYPES[strtolower($type)]),
        ], $this->now());

        $client = $this->snapshot->forClient((int) $invoice->userid);
        if ($client === null) {
            return [];
        }
        $keyType = $type === '' ? 'unknown' : $type;
        $key = $eventType === 'invoice.reminder'
            ? 'invoice.reminder:'.$invoiceId.':'.$keyType.':'.$this->today()
            : 'invoice.overdue:'.$invoiceId.':'.$keyType;
        $section = $this->invoiceSection($invoice, $client['id']);
        $section['reminder_type'] = $type;

        return [$this->event($eventType, $key, $client, ['invoice' => $section])];
    }

    /**
     * Map a reminder type to an event type (see INVOICE_REMINDER_TYPES).
     */
    public static function classifyReminder(string $type, ?string $dueDate, string $today): string
    {
        $t = strtolower(trim($type));
        if (isset(self::INVOICE_REMINDER_TYPES[$t])) {
            return self::INVOICE_REMINDER_TYPES[$t];
        }
        if (str_contains($t, 'overdue')) {
            return 'invoice.overdue';
        }
        if ($dueDate !== null && strcmp($dueDate, $today) < 0) {
            return 'invoice.overdue';
        }

        return 'invoice.reminder';
    }

    /** InvoicePaid. Params: invoiceid. Adds the latest incoming transaction as the payment, when there is one. */
    public function invoicePaid(array $vars): array
    {
        $invoiceId = self::intVar($vars, 'invoiceid');
        $invoice = $this->invoiceRow($invoiceId);
        if ($invoice === null) {
            return [];
        }
        $client = $this->snapshot->forClient((int) $invoice->userid);
        if ($client === null) {
            return [];
        }
        $subject = ['invoice' => $this->invoiceSection($invoice, $client['id'])];

        $tx = Capsule::table('tblaccounts')
            ->where('invoiceid', $invoiceId)
            ->where('amountin', '>', 0)
            ->orderBy('id', 'desc')
            ->first(['transid', 'amountin']);
        if ($tx !== null) {
            $subject['payment'] = [
                'invoice_id' => $invoiceId,
                'reference' => self::stringOrNull($tx->transid ?? null),
                'amount' => $this->money(self::decimalString($tx->amountin), $client['id']),
            ];
        }

        return [$this->event('invoice.paid', 'invoice.paid:'.$invoiceId, $client, $subject)];
    }

    /**
     * EmailPreSend, read-only: payment.failed and domain.expiry_reminder by template name.
     * Reads only messagename and relid. Merge fields are never read and nothing is returned to WHMCS.
     */
    public function emailPreSend(array $vars): array
    {
        $name = is_scalar($vars['messagename'] ?? null) ? trim((string) $vars['messagename']) : '';
        $relId = self::intVar($vars, 'relid');
        if ($name === '' || $relId < 1) {
            return [];
        }

        if (self::nameIn($name, $this->paymentFailedTemplates())) {
            // [VERIFY] relid of "Credit Card Payment Failed" is the invoice ID.
            $invoice = $this->invoiceRow($relId);
            if ($invoice === null) {
                return [];
            }
            $client = $this->snapshot->forClient((int) $invoice->userid);
            if ($client === null) {
                return [];
            }
            $invoiceSection = $this->invoiceSection($invoice, $client['id']);

            return [$this->event('payment.failed', 'payment.failed:'.$relId.':'.$this->today(), $client, [
                'payment' => ['invoice_id' => $relId, 'reference' => null, 'amount' => $invoiceSection['balance']],
                'invoice' => $invoiceSection,
            ])];
        }

        if (self::nameIn($name, $this->domainReminderTemplates())) {
            // [VERIFY] relid of the domain reminder emails is the domain ID (tbldomains.id).
            $domain = $this->domainRow($relId);
            if ($domain === null) {
                return [];
            }
            $client = $this->snapshot->forClient((int) $domain->userid);
            if ($client === null) {
                return [];
            }

            return [$this->event('domain.expiry_reminder', 'domain.expiry_reminder:'.$relId.':'.$name.':'.$this->today(), $client, [
                'domain' => $this->domainSection($domain),
            ])];
        }

        return [];
    }

    /** AfterModuleCreate/Suspend/Unsuspend/Terminate. Params: params (common module parameters: serviceid, userid, addonId). */
    public function moduleEvent(string $hook, array $vars): array
    {
        $type = self::MODULE_HOOK_TYPES[$hook] ?? null;
        $params = is_array($vars['params'] ?? null) ? $vars['params'] : $vars;
        // Product addons provisioned through a module carry addonId; they are not the service itself.
        if ($type === null || self::intVar($params, 'addonId', 'addonid') > 0) {
            return [];
        }
        $serviceId = self::intVar($params, 'serviceid', 'accountid');
        $service = $serviceId > 0
            ? Capsule::table('tblhosting')->where('id', $serviceId)->first(['id', 'userid', 'packageid', 'domain', 'nextduedate'])
            : null;
        if ($service === null) {
            return [];
        }
        $client = $this->snapshot->forClient((int) $service->userid);
        if ($client === null) {
            return [];
        }
        $productName = Capsule::table('tblproducts')->where('id', (int) $service->packageid)->value('name');
        $key = $type.':'.$serviceId.(in_array($type, self::DATED_SERVICE_TYPES, true) ? ':'.$this->today() : '');

        return [$this->event($type, $key, $client, ['service' => [
            'id' => $serviceId,
            'product_name' => trim((string) ($productName ?? '')),
            'domain' => self::stringOrNull($service->domain ?? null),
            'next_due_date' => self::dateOrNull($service->nextduedate ?? null),
        ]])];
    }

    /** AfterRegistrarRegistration. [VERIFY params] domain ID read from params.domainid (or domainid). */
    public function registrarRegistration(array $vars): array
    {
        $domain = $this->domainRow(self::registrarDomainId($vars));
        if ($domain === null) {
            return [];
        }
        $client = $this->snapshot->forClient((int) $domain->userid);
        if ($client === null) {
            return [];
        }

        return [$this->event('domain.registered', 'domain.registered:'.(int) $domain->id, $client, [
            'domain' => $this->domainSection($domain),
        ])];
    }

    /**
     * AfterRegistrarRenewal. [VERIFY params] as above. The key uses tbldomains.expirydate at hook time
     * (falls back to today's date when it is empty).
     */
    public function registrarRenewal(array $vars): array
    {
        $domain = $this->domainRow(self::registrarDomainId($vars));
        if ($domain === null) {
            return [];
        }
        $client = $this->snapshot->forClient((int) $domain->userid);
        if ($client === null) {
            return [];
        }
        $section = $this->domainSection($domain);

        return [$this->event('domain.renewed', 'domain.renewed:'.(int) $domain->id.':'.($section['expiry_date'] ?? $this->today()), $client, [
            'domain' => $section,
        ])];
    }

    /** TicketAdminReply. Params: ticketid, replyid, deptname, subject. The reply message is never read. */
    public function ticketAdminReply(array $vars): array
    {
        $ticketId = self::intVar($vars, 'ticketid');
        $replyId = self::intVar($vars, 'replyid');
        $ticket = $ticketId > 0 ? Capsule::table('tbltickets')->where('id', $ticketId)->first(['id', 'tid', 'userid', 'title', 'did']) : null;
        if ($ticket === null || $replyId < 1) {
            return [];
        }
        // Guest tickets (userid 0) have no client to notify.
        $client = $this->snapshot->forClient((int) $ticket->userid);
        if ($client === null) {
            return [];
        }
        $department = Capsule::table('tblticketdepartments')->where('id', (int) $ticket->did)->value('name');
        if ($department === null || trim((string) $department) === '') {
            $department = is_scalar($vars['deptname'] ?? null) ? (string) $vars['deptname'] : '';
        }

        return [$this->event('ticket.replied', 'ticket.replied:'.$ticketId.':'.$replyId, $client, ['ticket' => [
            'id' => $ticketId,
            'tid' => trim((string) ($ticket->tid ?? '')),
            'subject' => trim((string) ($ticket->title ?? '')),
            'department' => trim((string) $department),
        ]])];
    }

    /**
     * Decimal string to integer minor units by string math, rounding half away from zero beyond $exponent digits.
     *
     * @throws InvalidArgumentException for anything that is not a plain decimal number or would overflow
     */
    public static function toMinor(string $amount, int $exponent = 2): int
    {
        if ($exponent < 0 || $exponent > 4) {
            throw new InvalidArgumentException('Unsupported currency exponent.');
        }
        if (preg_match('/^\s*([+-]?)(\d*)(?:\.(\d*))?\s*$/', $amount, $m) !== 1 || ($m[2] === '' && ($m[3] ?? '') === '')) {
            throw new InvalidArgumentException('Not a decimal amount.');
        }
        $negative = $m[1] === '-';
        $int = ltrim($m[2], '0');
        $frac = $m[3] ?? '';
        $kept = str_pad(substr($frac, 0, $exponent), $exponent, '0');
        $roundUp = strlen($frac) > $exponent && $frac[$exponent] >= '5';

        $digits = ltrim($int.$kept, '0');
        if ($digits === '') {
            $digits = '0';
        }
        if ($roundUp) {
            $digits = self::incrementDigits($digits);
        }
        if (strlen($digits) > 18) {
            throw new InvalidArgumentException('Amount too large.');
        }
        $minor = (int) $digits;

        return $negative ? -$minor : $minor;
    }

    /**
     * Render minor units with the WHMCS currency settings. Format codes (tblcurrencies.format):
     * 1 = 1234.56, 2 = 1,234.56, 3 = 1.234,56, 4 = 1,234 (whole units, rounded half up).
     */
    public static function formatMinor(int $minor, int $exponent, string $prefix = '', string $suffix = '', int $format = 1): string
    {
        $negative = $minor < 0;
        $digits = ltrim((string) $minor, '-');
        [$thousands, $decimal] = match ($format) {
            2 => [',', '.'],
            3 => ['.', ','],
            4 => [',', ''],
            default => ['', '.'],
        };

        if ($format === 4 && $exponent > 0) {
            $digits = str_pad($digits, $exponent + 1, '0', STR_PAD_LEFT);
            $whole = substr($digits, 0, -$exponent);
            if ($digits[strlen($digits) - $exponent] >= '5') {
                $whole = self::incrementDigits($whole);
            }
            $digits = $whole;
            $exponent = 0;
        }

        $digits = str_pad($digits, $exponent + 1, '0', STR_PAD_LEFT);
        $whole = $exponent > 0 ? substr($digits, 0, -$exponent) : $digits;
        $frac = $exponent > 0 ? substr($digits, -$exponent) : '';
        if ($thousands !== '') {
            $whole = ltrim(strrev(implode($thousands, str_split(strrev($whole), 3))), $thousands);
        }
        $number = $whole.($frac !== '' ? $decimal.$frac : '');

        return ($negative ? '-' : '').$prefix.$number.$suffix;
    }

    public static function currencyExponent(string $code): int
    {
        return self::CURRENCY_EXPONENTS[strtoupper($code)] ?? 2;
    }

    /**
     * Final guard: keep only the keys §8.2 allows in the envelope, client and subject sections.
     *
     * @param array<string, mixed> $envelope
     *
     * @return array<string, mixed>
     */
    public static function allowlist(array $envelope): array
    {
        $out = [];
        foreach (['event_key', 'event_type', 'schema_version', 'occurred_at'] as $k) {
            if (array_key_exists($k, $envelope)) {
                $out[$k] = $envelope[$k];
            }
        }

        $client = is_array($envelope['client'] ?? null) ? $envelope['client'] : [];
        $out['client'] = [];
        foreach (ClientSnapshot::FIELDS as $k) {
            if (array_key_exists($k, $client)) {
                $out['client'][$k] = $client[$k];
            }
        }

        $subject = is_array($envelope['subject'] ?? null) ? $envelope['subject'] : [];
        $out['subject'] = [];
        foreach (self::SUBJECT_FIELDS as $section => $fields) {
            if (!is_array($subject[$section] ?? null)) {
                continue;
            }
            $clean = [];
            foreach ($fields as $f) {
                if (!array_key_exists($f, $subject[$section])) {
                    continue;
                }
                $v = $subject[$section][$f];
                if (is_array($v)) {
                    $v = array_intersect_key($v, array_flip(self::MONEY_FIELDS));
                }
                $clean[$f] = $v;
            }
            $out['subject'][$section] = $clean;
        }

        return $out;
    }

    public function now(): DateTimeImmutable
    {
        return ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
    }

    // ---------------------------------------------------------------- internals

    /** @return array{event_key:string, event_type:string, payload:array<string, mixed>} */
    private function event(string $type, string $key, array $client, array $subject): array
    {
        if (strlen($key) > Outbox::EVENT_KEY_MAX) {
            $key = $type.':'.sha1(substr($key, strlen($type) + 1));
        }
        $payload = self::allowlist([
            'event_key' => $key,
            'event_type' => $type,
            'schema_version' => self::SCHEMA_VERSION,
            'occurred_at' => $this->now()->format('Y-m-d\TH:i:s\Z'),
            'client' => $client,
            'subject' => $subject,
        ]);

        return ['event_key' => $key, 'event_type' => $type, 'payload' => $payload];
    }

    private function upsertedFor(array $client): array
    {
        return $this->event('client.upserted', 'client.upserted:'.$client['id'].':'.ClientSnapshot::hash($client), $client, []);
    }

    private function today(): string
    {
        return $this->now()->format('Y-m-d');
    }

    private function invoiceRow(int $invoiceId): ?object
    {
        if ($invoiceId < 1) {
            return null;
        }

        return Capsule::table('tblinvoices')->where('id', $invoiceId)->first(['id', 'userid', 'invoicenum', 'duedate', 'total', 'status']);
    }

    /** @return array{id:int, number:string, total:array, balance:array, due_date?:string} */
    private function invoiceSection(object $invoice, int $userId): array
    {
        $currency = $this->currencyFor($userId);
        $exp = self::currencyExponent($currency['code']);
        $total = self::toMinor(self::decimalString($invoice->total ?? '0'), $exp);

        $paid = 0;
        $rows = Capsule::table('tblaccounts')->where('invoiceid', (int) $invoice->id)->get(['amountin', 'amountout']);
        foreach ($rows as $row) {
            $paid += self::toMinor(self::decimalString($row->amountin ?? '0'), $exp) - self::toMinor(self::decimalString($row->amountout ?? '0'), $exp);
        }
        $balance = max(0, $total - $paid);

        $number = trim((string) ($invoice->invoicenum ?? ''));
        $section = [
            'id' => (int) $invoice->id,
            'number' => $number !== '' ? $number : (string) (int) $invoice->id,
            'total' => self::moneyArray($total, $currency),
            'balance' => self::moneyArray($balance, $currency),
        ];
        $due = self::dateOrNull($invoice->duedate ?? null);
        if ($due !== null) {
            $section['due_date'] = $due;
        }

        return $section;
    }

    private function money(string $decimal, int $userId): array
    {
        $currency = $this->currencyFor($userId);

        return self::moneyArray(self::toMinor($decimal, self::currencyExponent($currency['code'])), $currency);
    }

    /** @param array{code:string, prefix:string, suffix:string, format:int} $currency */
    private static function moneyArray(int $minor, array $currency): array
    {
        return [
            'minor' => $minor,
            'currency' => $currency['code'],
            'formatted' => self::formatMinor($minor, self::currencyExponent($currency['code']), $currency['prefix'], $currency['suffix'], $currency['format']),
        ];
    }

    /** @return array{code:string, prefix:string, suffix:string, format:int} */
    private function currencyFor(int $userId): array
    {
        $currencyId = (int) Capsule::table('tblclients')->where('id', $userId)->value('currency');
        $row = $currencyId > 0 ? Capsule::table('tblcurrencies')->where('id', $currencyId)->first(['code', 'prefix', 'suffix', 'format']) : null;
        $row ??= Capsule::table('tblcurrencies')->where('default', 1)->first(['code', 'prefix', 'suffix', 'format']);
        $row ??= Capsule::table('tblcurrencies')->orderBy('id')->first(['code', 'prefix', 'suffix', 'format']);
        if ($row === null) {
            throw new RuntimeException('No currency configured in tblcurrencies.');
        }
        $code = strtoupper(trim((string) $row->code));
        if (preg_match('/^[A-Z]{3}$/', $code) !== 1) {
            throw new RuntimeException('Currency code is not ISO 4217.');
        }

        return [
            'code' => $code,
            'prefix' => (string) ($row->prefix ?? ''),
            'suffix' => (string) ($row->suffix ?? ''),
            'format' => (int) ($row->format ?? 1),
        ];
    }

    private function domainRow(int $domainId): ?object
    {
        if ($domainId < 1) {
            return null;
        }

        return Capsule::table('tbldomains')->where('id', $domainId)->first(['id', 'userid', 'domain', 'expirydate']);
    }

    private function domainSection(object $domain): array
    {
        return [
            'id' => (int) $domain->id,
            'name' => trim((string) ($domain->domain ?? '')),
            'expiry_date' => self::dateOrNull($domain->expirydate ?? null),
        ];
    }

    private static function registrarDomainId(array $vars): int
    {
        $params = is_array($vars['params'] ?? null) ? $vars['params'] : [];
        $id = self::intVar($params, 'domainid');

        return $id > 0 ? $id : self::intVar($vars, 'domainid');
    }

    /** @return list<string> */
    private function paymentFailedTemplates(): array
    {
        $names = $this->config->paymentFailedTemplates();

        return $names !== [] ? $names : self::DEFAULT_PAYMENT_FAILED_TEMPLATES;
    }

    /** @return list<string> */
    private function domainReminderTemplates(): array
    {
        $names = $this->config->domainReminderTemplates();

        return $names !== [] ? $names : self::DEFAULT_DOMAIN_REMINDER_TEMPLATES;
    }

    /** @param list<string> $names */
    private static function nameIn(string $name, array $names): bool
    {
        foreach ($names as $candidate) {
            if (strcasecmp(trim($candidate), $name) === 0) {
                return true;
            }
        }

        return false;
    }

    /** First positive integer found under the given keys (int or digit string), else 0. */
    private static function intVar(array $vars, string ...$keys): int
    {
        foreach ($keys as $key) {
            $v = $vars[$key] ?? null;
            if (is_int($v) && $v > 0) {
                return $v;
            }
            if (is_string($v) && preg_match('/^\s*[1-9][0-9]{0,18}\s*$/', $v) === 1) {
                return (int) trim($v);
            }
        }

        return 0;
    }

    /**
     * Normalise a database decimal to a string at the boundary. MySQL returns DECIMAL as a string; some
     * drivers return int or float, which is turned into a fixed-point string once and never used in arithmetic.
     */
    private static function decimalString(mixed $v): string
    {
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            return sprintf('%.8F', $v);
        }
        $s = trim((string) ($v ?? ''));

        return $s === '' ? '0' : $s;
    }

    private static function dateOrNull(mixed $v): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $d = substr(trim($v), 0, 10);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null; // includes WHMCS's 0000-00-00
        }

        return $d;
    }

    private static function stringOrNull(mixed $v): ?string
    {
        if ($v === null || !is_scalar($v)) {
            return null;
        }
        $s = trim((string) $v);

        return $s === '' ? null : $s;
    }

    private static function incrementDigits(string $digits): string
    {
        $i = strlen($digits) - 1;
        while ($i >= 0) {
            if ($digits[$i] !== '9') {
                $digits[$i] = (string) ((int) $digits[$i] + 1);

                return $digits;
            }
            $digits[$i] = '0';
            $i--;
        }

        return '1'.$digits;
    }

    private static function logFailure(string $hook, Throwable $e, ?string $eventType = null): void
    {
        // SQL errors can echo bound values (PII): keep only the text before the SQL/connection detail.
        $message = preg_split('/\s*\((?:SQL|Connection):/', $e->getMessage())[0] ?? '';
        Outbox::log('error', 'Event capture failed', array_filter([
            'hook' => $hook,
            'event_type' => $eventType,
            'exception' => $e::class,
            'error' => substr($message, 0, 200),
        ], static fn ($v) => $v !== null));
    }
}
