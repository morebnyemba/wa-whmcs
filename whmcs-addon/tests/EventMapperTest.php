<?php

declare(strict_types=1);

namespace {
    // Minimal WHMCS add_hook() stub: records the handlers hooks.php registers.
    if (!function_exists('add_hook')) {
        function add_hook(string $hookPoint, int $priority, callable $function): void
        {
            $GLOBALS['wagw_test_hooks'][$hookPoint][] = $function;
        }
    }
}

namespace Wagw\Tests {

    use DateTimeImmutable;
    use DateTimeZone;
    use Illuminate\Database\Schema\Blueprint;
    use InvalidArgumentException;
    use PHPUnit\Framework\Attributes\DataProvider;
    use Wagw\Tests\Support\WhmcsTestCase;
    use WHMCS\Database\Capsule;
    use WHMCS\Module\Addon\Wagw\Capture\ClientSnapshot;
    use WHMCS\Module\Addon\Wagw\Capture\EventMapper;
    use WHMCS\Module\Addon\Wagw\Config;
    use WHMCS\Module\Addon\Wagw\Outbox\Outbox;

    final class EventMapperTest extends WhmcsTestCase
    {
        private const NOW = '2026-12-16T10:00:00Z';

        private const SECRET_PASSWORD = 'Sup3r-Secret-Hosting-Pw!';

        protected function setUp(): void
        {
            parent::setUp();
            Outbox::ensureSchema();
            $this->createWhmcsSchema();
            $this->seed();
        }

        // ------------------------------------------------------------------ fixtures

        private function clock(): callable
        {
            return static fn (): DateTimeImmutable => new DateTimeImmutable(self::NOW, new DateTimeZone('UTC'));
        }

        private function config(array $overrides = []): Config
        {
            return Config::fromArray($this->validVars(array_merge([
                'whatsapp_number_field_id' => '7',
                'whatsapp_consent_field_id' => '8',
            ], $overrides)));
        }

        private function mapper(array $overrides = []): EventMapper
        {
            return new EventMapper($this->config($overrides), null, $this->clock());
        }

        private function createWhmcsSchema(): void
        {
            $s = Capsule::schema();
            $s->create('tbladdonmodules', function (Blueprint $t): void {
                $t->string('module');
                $t->string('setting');
                $t->text('value')->nullable();
            });
            $s->create('tblclients', function (Blueprint $t): void {
                $t->increments('id');
                $t->string('firstname');
                $t->string('lastname');
                $t->string('companyname')->default('');
                $t->string('email');
                $t->string('country')->default('');
                $t->string('phonenumber')->default('');
                $t->string('status')->default('Active');
                $t->integer('currency')->default(0);
                $t->string('password')->default('');
                $t->text('notes')->nullable();
            });
            $s->create('tblcustomfieldsvalues', function (Blueprint $t): void {
                $t->integer('fieldid');
                $t->integer('relid');
                $t->text('value');
            });
            $s->create('tblcurrencies', function (Blueprint $t): void {
                $t->increments('id');
                $t->string('code');
                $t->string('prefix')->default('');
                $t->string('suffix')->default('');
                $t->integer('format')->default(1);
                $t->integer('default')->default(0);
            });
            // Amount columns are text so SQLite returns the exact decimal strings MySQL DECIMAL returns.
            $s->create('tblinvoices', function (Blueprint $t): void {
                $t->increments('id');
                $t->integer('userid');
                $t->string('invoicenum')->default('');
                $t->string('duedate');
                $t->string('total');
                $t->string('status')->default('Unpaid');
            });
            $s->create('tblaccounts', function (Blueprint $t): void {
                $t->increments('id');
                $t->integer('invoiceid');
                $t->string('transid')->default('');
                $t->string('amountin')->default('0.00');
                $t->string('amountout')->default('0.00');
            });
            $s->create('tblproducts', function (Blueprint $t): void {
                $t->increments('id');
                $t->string('name');
            });
            $s->create('tblhosting', function (Blueprint $t): void {
                $t->increments('id');
                $t->integer('userid');
                $t->integer('packageid');
                $t->string('domain')->default('');
                $t->string('nextduedate')->default('0000-00-00');
                $t->string('password')->default('');
            });
            $s->create('tbldomains', function (Blueprint $t): void {
                $t->increments('id');
                $t->integer('userid');
                $t->string('domain');
                $t->string('expirydate')->default('0000-00-00');
            });
            $s->create('tblticketdepartments', function (Blueprint $t): void {
                $t->increments('id');
                $t->string('name');
            });
            $s->create('tbltickets', function (Blueprint $t): void {
                $t->increments('id');
                $t->string('tid');
                $t->integer('userid');
                $t->string('title');
                $t->integer('did');
                $t->text('message')->nullable();
            });
        }

        private function seed(): void
        {
            Capsule::table('tbladdonmodules')->insert([
                ['module' => 'wagw', 'setting' => 'capture_enabled', 'value' => 'on'],
                ['module' => 'wagw', 'setting' => 'whatsapp_number_field_id', 'value' => '7'],
                ['module' => 'wagw', 'setting' => 'whatsapp_consent_field_id', 'value' => '8'],
            ]);
            Capsule::table('tblcurrencies')->insert([
                ['id' => 1, 'code' => 'USD', 'prefix' => '$', 'suffix' => ' USD', 'format' => 2, 'default' => 1],
                ['id' => 2, 'code' => 'JPY', 'prefix' => '¥', 'suffix' => '', 'format' => 4, 'default' => 0],
            ]);
            Capsule::table('tblclients')->insert([
                'id' => 42, 'firstname' => 'Tendai', 'lastname' => 'Moyo', 'companyname' => '', 'email' => 'tendai@example.com',
                'country' => 'zw', 'phonenumber' => '+263.771234567', 'status' => 'Active', 'currency' => 1,
                'password' => 'client-password-hash', 'notes' => 'private notes',
            ]);
            Capsule::table('tblclients')->insert([
                'id' => 43, 'firstname' => 'Aiko', 'lastname' => 'Sato', 'companyname' => 'Sato KK', 'email' => 'aiko@example.jp',
                'country' => 'JP', 'phonenumber' => '', 'status' => 'Active', 'currency' => 2,
            ]);
            Capsule::table('tblcustomfieldsvalues')->insert([
                ['fieldid' => 7, 'relid' => 42, 'value' => '+263 77 999 0000'],
                ['fieldid' => 8, 'relid' => 42, 'value' => 'on'],
            ]);
            Capsule::table('tblinvoices')->insert([
                ['id' => 100, 'userid' => 42, 'invoicenum' => 'INV-2026-100', 'duedate' => '2026-12-20', 'total' => '1234.56', 'status' => 'Unpaid'],
                ['id' => 101, 'userid' => 42, 'invoicenum' => '', 'duedate' => '2026-12-01', 'total' => '50.00', 'status' => 'Unpaid'],
                ['id' => 102, 'userid' => 42, 'invoicenum' => '', 'duedate' => '2026-12-30', 'total' => '9.99', 'status' => 'Draft'],
                ['id' => 103, 'userid' => 43, 'invoicenum' => '', 'duedate' => '2026-12-30', 'total' => '1500', 'status' => 'Unpaid'],
            ]);
            Capsule::table('tblaccounts')->insert([
                ['invoiceid' => 100, 'transid' => 'ch_abc123', 'amountin' => '200.00', 'amountout' => '0.00'],
            ]);
            Capsule::table('tblproducts')->insert(['id' => 5, 'name' => 'Starter Hosting']);
            Capsule::table('tblhosting')->insert([
                'id' => 300, 'userid' => 42, 'packageid' => 5, 'domain' => 'moyo.co.zw', 'nextduedate' => '2027-01-15',
                'password' => self::SECRET_PASSWORD,
            ]);
            Capsule::table('tbldomains')->insert(['id' => 400, 'userid' => 42, 'domain' => 'moyo.co.zw', 'expirydate' => '2027-12-16']);
            Capsule::table('tblticketdepartments')->insert(['id' => 3, 'name' => 'Support']);
            Capsule::table('tbltickets')->insert([
                ['id' => 500, 'tid' => 'ABC-123456', 'userid' => 42, 'title' => 'Email not working', 'did' => 3, 'message' => 'my password is hunter2'],
                ['id' => 501, 'tid' => 'GST-000001', 'userid' => 0, 'title' => 'Guest question', 'did' => 3, 'message' => 'hi'],
            ]);
        }

        /** Structural check of an envelope against §8.2 (mirrors central EventSchema rules). */
        private function assertEnvelope(array $event, string $type, string $key): void
        {
            $this->assertSame($type, $event['event_type']);
            $this->assertSame($key, $event['event_key']);
            $p = $event['payload'];
            $this->assertSame(['event_key', 'event_type', 'schema_version', 'occurred_at', 'client', 'subject'], array_keys($p));
            $this->assertSame($key, $p['event_key']);
            $this->assertSame($type, $p['event_type']);
            $this->assertSame(1, $p['schema_version']);
            $this->assertSame('2026-12-16T10:00:00Z', $p['occurred_at']);
            $this->assertSame(ClientSnapshot::FIELDS, array_keys($p['client']));
            foreach ($p['subject'] as $section => $fields) {
                $this->assertArrayHasKey($section, EventMapper::SUBJECT_FIELDS);
                $this->assertSame([], array_diff(array_keys($fields), EventMapper::SUBJECT_FIELDS[$section]));
            }
            $this->assertStringStartsWith($type.':', $key);
            $this->assertLessThanOrEqual(191, strlen($key));
            $this->assertNoFloats($p);
        }

        private function assertNoFloats(array $data): void
        {
            array_walk_recursive($data, function ($v): void {
                $this->assertFalse(is_float($v), 'float found in payload');
            });
        }

        private function hookHandler(string $hook): callable
        {
            require_once __DIR__.'/../modules/addons/wagw/hooks.php';
            $this->assertNotEmpty($GLOBALS['wagw_test_hooks'][$hook] ?? [], $hook.' not registered');

            return $GLOBALS['wagw_test_hooks'][$hook][0];
        }

        // ------------------------------------------------------------------ §8.2 catalogue

        /** @return array<string, array{0:string, 1:array, 2:list<array{0:string, 1:string}>}> */
        public static function catalogue(): array
        {
            return [
                'ClientAdd' => ['ClientAdd', ['client_id' => 42, 'userid' => 42, 'password' => 'plain'], [
                    ['client.created', 'client.created:42'],
                    ['client.upserted', 'client.upserted:42:{hash}'],
                ]],
                'ClientEdit' => ['ClientEdit', ['userid' => '42'], [['client.upserted', 'client.upserted:42:{hash}']]],
                'InvoiceCreated' => ['InvoiceCreated', ['invoiceid' => 100, 'source' => 'autogen', 'status' => 'Unpaid'], [['invoice.created', 'invoice.created:100']]],
                'InvoicePaymentReminder reminder' => ['InvoicePaymentReminder', ['invoiceid' => 100, 'type' => 'reminder'], [['invoice.reminder', 'invoice.reminder:100:reminder:2026-12-16']]],
                'InvoicePaymentReminder overdue' => ['InvoicePaymentReminder', ['invoiceid' => 101, 'type' => 'secondoverdue'], [['invoice.overdue', 'invoice.overdue:101:secondoverdue']]],
                'InvoicePaid' => ['InvoicePaid', ['invoiceid' => 100], [['invoice.paid', 'invoice.paid:100']]],
                'EmailPreSend payment failed' => ['EmailPreSend', ['messagename' => 'Credit Card Payment Failed', 'relid' => 100, 'mergefields' => []], [['payment.failed', 'payment.failed:100:2026-12-16']]],
                'AfterModuleCreate' => ['AfterModuleCreate', ['params' => ['serviceid' => 300, 'userid' => 42]], [['service.activated', 'service.activated:300']]],
                'AfterModuleSuspend' => ['AfterModuleSuspend', ['params' => ['serviceid' => 300]], [['service.suspended', 'service.suspended:300:2026-12-16']]],
                'AfterModuleUnsuspend' => ['AfterModuleUnsuspend', ['params' => ['serviceid' => '300']], [['service.unsuspended', 'service.unsuspended:300:2026-12-16']]],
                'AfterModuleTerminate' => ['AfterModuleTerminate', ['params' => ['serviceid' => 300]], [['service.terminated', 'service.terminated:300']]],
                'AfterRegistrarRegistration' => ['AfterRegistrarRegistration', ['params' => ['domainid' => 400, 'sld' => 'moyo', 'tld' => 'co.zw']], [['domain.registered', 'domain.registered:400']]],
                'AfterRegistrarRenewal' => ['AfterRegistrarRenewal', ['params' => ['domainid' => 400]], [['domain.renewed', 'domain.renewed:400:2027-12-16']]],
                'EmailPreSend domain reminder' => ['EmailPreSend', ['messagename' => 'Upcoming Domain Renewal Notice', 'relid' => 400, 'mergefields' => []], [['domain.expiry_reminder', 'domain.expiry_reminder:400:Upcoming Domain Renewal Notice:2026-12-16']]],
                'TicketAdminReply' => ['TicketAdminReply', ['ticketid' => 500, 'replyid' => 9001, 'deptname' => 'Support', 'subject' => 'Email not working', 'message' => 'Reset your password to hunter2'], [['ticket.replied', 'ticket.replied:500:9001']]],
            ];
        }

        #[DataProvider('catalogue')]
        public function test_every_catalogue_event_is_mapped_with_its_event_key(string $hook, array $vars, array $expected): void
        {
            $events = $this->mapper()->map($hook, $vars);

            $this->assertCount(count($expected), $events);
            foreach ($expected as $i => [$type, $key]) {
                if (str_contains($key, '{hash}')) {
                    $key = str_replace('{hash}', ClientSnapshot::hash($events[$i]['payload']['client']), $key);
                }
                $this->assertEnvelope($events[$i], $type, $key);
                $this->assertContains($type, EventMapper::HOOKS[$hook]);
            }
        }

        public function test_all_fifteen_event_types_are_covered_by_the_hooks(): void
        {
            $types = array_unique(array_merge(...array_values(EventMapper::HOOKS)));
            sort($types);
            $expected = [
                'client.created', 'client.upserted', 'domain.expiry_reminder', 'domain.registered', 'domain.renewed',
                'invoice.created', 'invoice.overdue', 'invoice.paid', 'invoice.reminder', 'payment.failed',
                'service.activated', 'service.suspended', 'service.terminated', 'service.unsuspended', 'ticket.replied',
            ];
            $this->assertSame($expected, array_values($types));

            $seen = [];
            foreach (self::catalogue() as [$hook, $vars]) {
                foreach ($this->mapper()->map($hook, $vars) as $e) {
                    $seen[$e['event_type']] = true;
                }
            }
            $seen = array_keys($seen);
            sort($seen);
            $this->assertSame($expected, $seen);
        }

        public function test_subject_content_for_each_section(): void
        {
            $m = $this->mapper();

            $invoice = $m->map('InvoiceCreated', ['invoiceid' => 100])[0]['payload'];
            $this->assertSame([
                'id' => 42, 'first_name' => 'Tendai', 'last_name' => 'Moyo', 'company' => null, 'email' => 'tendai@example.com',
                'country' => 'ZW', 'phone_raw' => '+263.771234567', 'whatsapp_raw' => '+263 77 999 0000',
                'whatsapp_consent' => 'granted', 'status' => 'Active',
            ], $invoice['client']);
            $this->assertSame([
                'id' => 100,
                'number' => 'INV-2026-100',
                'total' => ['minor' => 123456, 'currency' => 'USD', 'formatted' => '$1,234.56 USD'],
                'balance' => ['minor' => 103456, 'currency' => 'USD', 'formatted' => '$1,034.56 USD'],
                'due_date' => '2026-12-20',
            ], $invoice['subject']['invoice']);

            $paid = $m->map('InvoicePaid', ['invoiceid' => 100])[0]['payload']['subject'];
            $this->assertSame(['invoice_id' => 100, 'reference' => 'ch_abc123', 'amount' => ['minor' => 20000, 'currency' => 'USD', 'formatted' => '$200.00 USD']], $paid['payment']);

            $failed = $m->map('EmailPreSend', ['messagename' => 'credit card payment failed', 'relid' => '101'])[0]['payload']['subject'];
            $this->assertSame(['invoice_id' => 101, 'reference' => null, 'amount' => ['minor' => 5000, 'currency' => 'USD', 'formatted' => '$50.00 USD']], $failed['payment']);
            $this->assertSame('101', $failed['invoice']['number']);

            $service = $m->map('AfterModuleCreate', ['params' => ['serviceid' => 300]])[0]['payload']['subject'];
            $this->assertSame(['service' => ['id' => 300, 'product_name' => 'Starter Hosting', 'domain' => 'moyo.co.zw', 'next_due_date' => '2027-01-15']], $service);

            $domain = $m->map('AfterRegistrarRegistration', ['params' => ['domainid' => 400]])[0]['payload']['subject'];
            $this->assertSame(['domain' => ['id' => 400, 'name' => 'moyo.co.zw', 'expiry_date' => '2027-12-16']], $domain);

            $ticket = $m->map('TicketAdminReply', ['ticketid' => 500, 'replyid' => 1, 'message' => 'x'])[0]['payload']['subject'];
            $this->assertSame(['ticket' => ['id' => 500, 'tid' => 'ABC-123456', 'subject' => 'Email not working', 'department' => 'Support']], $ticket);

            $jpy = $m->map('InvoiceCreated', ['invoiceid' => 103])[0]['payload'];
            $this->assertSame(['minor' => 1500, 'currency' => 'JPY', 'formatted' => '¥1,500'], $jpy['subject']['invoice']['total']);
            $this->assertSame('Sato KK', $jpy['client']['company']);
            $this->assertNull($jpy['client']['phone_raw']);
            $this->assertNull($jpy['client']['whatsapp_raw']);
            $this->assertSame('unknown', $jpy['client']['whatsapp_consent']);
        }

        // ------------------------------------------------------------------ money

        /** @return array<string, array{0:string, 1:int, 2:int}> */
        public static function amounts(): array
        {
            return [
                'two decimals' => ['12.50', 2, 1250],
                'integer string' => ['1500', 2, 150000],
                'leading dot' => ['.5', 2, 50],
                'trailing dot' => ['7.', 2, 700],
                'rounds half up' => ['0.005', 2, 1],
                'rounds down' => ['0.004', 2, 0],
                'carry through nines' => ['9.995', 2, 1000],
                'whmcs four decimals' => ['1234.5650', 2, 123457],
                'negative' => ['-3.10', 2, -310],
                'zero decimal currency' => ['1500.40', 0, 1500],
                'zero decimal rounds' => ['1500.50', 0, 1501],
                'three decimal currency' => ['1.2345', 3, 1235],
                'large exact' => ['92233720368547.75', 2, 9223372036854775],
                'precision floats would lose' => ['0.29', 2, 29],
                'whitespace' => [' 10.10 ', 2, 1010],
            ];
        }

        #[DataProvider('amounts')]
        public function test_money_is_converted_to_minor_units_by_string_math(string $amount, int $exp, int $minor): void
        {
            $result = EventMapper::toMinor($amount, $exp);
            $this->assertIsInt($result);
            $this->assertSame($minor, $result);
        }

        public function test_invalid_amounts_are_refused(): void
        {
            foreach (['', 'abc', '1,234.56', '1e3', '12.3.4', '.', '99999999999999999999'] as $bad) {
                try {
                    EventMapper::toMinor($bad);
                    $this->fail('accepted '.$bad);
                } catch (InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
        }

        public function test_mapper_source_has_no_float_arithmetic(): void
        {
            $src = (string) file_get_contents(__DIR__.'/../modules/addons/wagw/lib/Capture/EventMapper.php');
            $this->assertStringNotContainsString('(float)', $src);
            $this->assertStringNotContainsString('floatval', $src);
            $this->assertStringNotContainsString('round(', $src);
            $this->assertStringNotContainsString('number_format', $src);
        }

        public function test_format_minor_uses_whmcs_currency_formats(): void
        {
            $this->assertSame('$1234.56', EventMapper::formatMinor(123456, 2, '$', '', 1));
            $this->assertSame('$1,234,567.89 USD', EventMapper::formatMinor(123456789, 2, '$', ' USD', 2));
            $this->assertSame('1.234,56 €', EventMapper::formatMinor(123456, 2, '', ' €', 3));
            $this->assertSame('R1,235', EventMapper::formatMinor(123456, 2, 'R', '', 4));
            $this->assertSame('0.05', EventMapper::formatMinor(5, 2));
            $this->assertSame('-$3.10', EventMapper::formatMinor(-310, 2, '$'));
            $this->assertSame('1.234', EventMapper::formatMinor(1234, 3));
            $this->assertSame(2, EventMapper::currencyExponent('usd'));
            $this->assertSame(0, EventMapper::currencyExponent('JPY'));
            $this->assertSame(3, EventMapper::currencyExponent('KWD'));
        }

        // ------------------------------------------------------------------ allowlist

        public function test_email_pre_send_merge_fields_never_enter_the_payload(): void
        {
            $vars = [
                'messagename' => 'Credit Card Payment Failed',
                'relid' => 100,
                'mergefields' => [
                    'service_password' => self::SECRET_PASSWORD,
                    'service_username' => 'moyoco',
                    'client_cc_number' => '4111111111111111',
                    'client_password' => 'abc',
                    'invoice_total' => '$999.00',
                ],
            ];

            $inserted = EventMapper::capture('EmailPreSend', $vars, $this->config(), $this->clock());

            $this->assertSame(1, $inserted);
            $row = Capsule::table('mod_wagw_outbox')->first();
            $this->assertSame('payment.failed:100:2026-12-16', $row->event_key);
            foreach (['service_password', self::SECRET_PASSWORD, 'service_username', 'moyoco', '4111111111111111', 'client_password', '999.00'] as $needle) {
                $this->assertStringNotContainsString($needle, (string) $row->payload);
            }
        }

        public function test_hook_parameters_and_unlisted_columns_never_enter_the_payload(): void
        {
            $events = array_merge(
                $this->mapper()->map('ClientAdd', ['client_id' => 42, 'password' => 'plain-client-pw', 'notes' => 'x']),
                $this->mapper()->map('TicketAdminReply', ['ticketid' => 500, 'replyid' => 2, 'message' => 'Reset your password to hunter2']),
                $this->mapper()->map('AfterModuleCreate', ['params' => ['serviceid' => 300, 'password' => self::SECRET_PASSWORD, 'username' => 'moyoco']]),
            );
            $json = (string) json_encode($events);
            foreach (['plain-client-pw', 'client-password-hash', 'private notes', 'hunter2', self::SECRET_PASSWORD, 'moyoco', '"password"', '"message"', '"notes"'] as $needle) {
                $this->assertStringNotContainsString($needle, $json);
            }
        }

        public function test_allowlist_guard_strips_unknown_keys_everywhere(): void
        {
            $clean = EventMapper::allowlist([
                'event_key' => 'invoice.paid:1', 'event_type' => 'invoice.paid', 'schema_version' => 1, 'occurred_at' => 'x',
                'extra' => 'nope',
                'client' => ['id' => 1, 'first_name' => 'a', 'password' => 'p'],
                'subject' => [
                    'invoice' => ['id' => 1, 'service_password' => 'p', 'total' => ['minor' => 1, 'currency' => 'USD', 'formatted' => '1', 'raw' => 1.5]],
                    'card' => ['number' => '4111'],
                ],
            ]);

            $this->assertSame(['event_key', 'event_type', 'schema_version', 'occurred_at', 'client', 'subject'], array_keys($clean));
            $this->assertSame(['id' => 1, 'first_name' => 'a'], $clean['client']);
            $this->assertSame(['invoice' => ['id' => 1, 'total' => ['minor' => 1, 'currency' => 'USD', 'formatted' => '1']]], $clean['subject']);
        }

        // ------------------------------------------------------------------ hooks.php

        public function test_hooks_php_registers_every_catalogue_hook(): void
        {
            require_once __DIR__.'/../modules/addons/wagw/hooks.php';
            foreach (array_keys(EventMapper::HOOKS) as $hook) {
                $this->assertArrayHasKey($hook, $GLOBALS['wagw_test_hooks'], $hook);
            }
        }

        public function test_hook_handlers_record_into_the_outbox_and_dedupe(): void
        {
            $handler = $this->hookHandler('InvoicePaid');

            $handler(['invoiceid' => 100]);
            $handler(['invoiceid' => 100]);

            $rows = Capsule::table('mod_wagw_outbox')->get();
            $this->assertCount(1, $rows);
            $this->assertSame('invoice.paid:100', $rows[0]->event_key);
            $this->assertSame('pending', $rows[0]->status);
            $payload = json_decode((string) $rows[0]->payload, true);
            $this->assertSame(103456, $payload['subject']['invoice']['balance']['minor']);
        }

        public function test_email_pre_send_handler_never_modifies_the_email(): void
        {
            $handler = $this->hookHandler('EmailPreSend');
            $mergefields = ['service_password' => self::SECRET_PASSWORD, 'client_name' => 'Tendai'];

            foreach (['Credit Card Payment Failed', 'Invoice Created', 'Upcoming Domain Renewal Notice'] as $name) {
                $vars = ['messagename' => $name, 'relid' => $name === 'Upcoming Domain Renewal Notice' ? 400 : 100, 'mergefields' => $mergefields];
                $copy = $vars;
                $result = $handler($vars);
                $this->assertSame([], $result, $name);
                $this->assertSame($copy, $vars);
            }

            // Even when capture blows up, the email is untouched.
            Capsule::schema()->drop('tblinvoices');
            $this->assertSame([], $handler(['messagename' => 'Credit Card Payment Failed', 'relid' => 100, 'mergefields' => $mergefields]));

            $src = (string) file_get_contents(__DIR__.'/../modules/addons/wagw/hooks.php');
            $this->assertStringNotContainsString("'abortsend' =>", $src);
        }

        public function test_hook_failures_are_caught_and_logged_never_thrown(): void
        {
            Capsule::schema()->drop('tblinvoices');
            Capsule::schema()->drop('tblhosting');

            $this->hookHandler('InvoicePaid')(['invoiceid' => 100]);
            $this->hookHandler('AfterModuleSuspend')(['params' => ['serviceid' => 300]]);
            $this->assertSame(0, EventMapper::capture('InvoiceCreated', ['invoiceid' => 100], $this->config(), $this->clock()));

            $this->assertSame(0, Capsule::table('mod_wagw_outbox')->count());
            $errors = Capsule::table('mod_wagw_log')->where('level', 'error')->where('message', 'Event capture failed')->get();
            $this->assertCount(3, $errors);
            $this->assertStringContainsString('InvoicePaid', (string) $errors[0]->context);
            $this->assertStringNotContainsString('SQL:', (string) $errors[0]->context);
        }

        public function test_hook_survives_missing_outbox_tables(): void
        {
            Capsule::schema()->drop('mod_wagw_outbox');
            Capsule::schema()->drop('mod_wagw_log');

            $this->hookHandler('ClientEdit')(['userid' => 42]);
            $this->assertSame(0, EventMapper::capture('ClientEdit', ['userid' => 42], $this->config(), $this->clock()));
        }

        public function test_repeated_capture_is_idempotent(): void
        {
            // The second firing of the same hook only produces duplicates (insert-ignore on event_key).
            $this->assertSame(2, EventMapper::capture('ClientAdd', ['client_id' => 42], $this->config(), $this->clock()));
            $this->assertSame(0, EventMapper::capture('ClientAdd', ['client_id' => 42], $this->config(), $this->clock()));
            $this->assertSame(2, Capsule::table('mod_wagw_outbox')->count());
        }

        public function test_capture_disabled_records_nothing(): void
        {
            Capsule::table('tbladdonmodules')->where('setting', 'capture_enabled')->update(['value' => '']);
            $this->hookHandler('InvoicePaid')(['invoiceid' => 100]);
            $this->assertSame(0, EventMapper::capture('InvoicePaid', ['invoiceid' => 100], $this->config(['capture_enabled' => '']), $this->clock()));
            $this->assertSame(0, Capsule::table('mod_wagw_outbox')->count());
        }

        public function test_unknown_hook_is_ignored(): void
        {
            $this->assertSame(0, EventMapper::capture('InvoiceCreation', ['invoiceid' => 100], $this->config(), $this->clock()));
            $this->assertSame([], $this->mapper()->map('InvoiceCreation', ['invoiceid' => 100]));
        }

        // ------------------------------------------------------------------ InvoicePaymentReminder types

        public function test_reminder_type_classification(): void
        {
            $today = '2026-12-16';
            $this->assertSame('invoice.reminder', EventMapper::classifyReminder('reminder', '2026-12-01', $today));
            foreach (['firstoverdue', 'secondoverdue', 'thirdoverdue', 'FirstOverdue'] as $t) {
                $this->assertSame('invoice.overdue', EventMapper::classifyReminder($t, '2026-12-30', $today), $t);
            }
            $this->assertSame('invoice.overdue', EventMapper::classifyReminder('fourthoverdue', null, $today));
            $this->assertSame('invoice.overdue', EventMapper::classifyReminder('something', '2026-12-15', $today));
            $this->assertSame('invoice.reminder', EventMapper::classifyReminder('something', '2026-12-16', $today));
            $this->assertSame('invoice.reminder', EventMapper::classifyReminder('', null, $today));
        }

        public function test_reminder_type_values_are_recorded_in_the_log_for_staging(): void
        {
            EventMapper::capture('InvoicePaymentReminder', ['invoiceid' => 100, 'type' => 'reminder'], $this->config(), $this->clock());
            EventMapper::capture('InvoicePaymentReminder', ['invoiceid' => 101, 'type' => 'weirdtype'], $this->config(), $this->clock());

            $logs = Capsule::table('mod_wagw_log')->where('message', 'InvoicePaymentReminder type observed')->orderBy('id')->get();
            $this->assertCount(2, $logs);
            $first = json_decode((string) $logs[0]->context, true);
            $second = json_decode((string) $logs[1]->context, true);
            $this->assertSame(['reminder', 'invoice.reminder', true], [$first['type'], $first['classified_as'], $first['known_type']]);
            $this->assertSame(['weirdtype', 'invoice.overdue', false], [$second['type'], $second['classified_as'], $second['known_type']]);

            $keys = Capsule::table('mod_wagw_outbox')->orderBy('id')->pluck('event_key')->all();
            $this->assertSame(['invoice.reminder:100:reminder:2026-12-16', 'invoice.overdue:101:weirdtype'], $keys);
            $payload = json_decode((string) Capsule::table('mod_wagw_outbox')->where('event_key', 'invoice.overdue:101:weirdtype')->value('payload'), true);
            $this->assertSame('weirdtype', $payload['subject']['invoice']['reminder_type']);
        }

        // ------------------------------------------------------------------ skips and edge cases

        public function test_events_without_a_subject_or_client_are_skipped(): void
        {
            $m = $this->mapper();
            $this->assertSame([], $m->map('InvoiceCreated', ['invoiceid' => 102]), 'draft invoice');
            $this->assertSame([], $m->map('InvoiceCreated', ['invoiceid' => 999]), 'missing invoice');
            $this->assertSame([], $m->map('ClientAdd', ['client_id' => 999]), 'missing client');
            $this->assertSame([], $m->map('TicketAdminReply', ['ticketid' => 501, 'replyid' => 1]), 'guest ticket');
            $this->assertSame([], $m->map('AfterModuleCreate', ['params' => ['serviceid' => 300, 'addonId' => 7]]), 'product addon');
            $this->assertSame([], $m->map('EmailPreSend', ['messagename' => 'Invoice Created', 'relid' => 100]), 'other email');
            $this->assertSame([], $m->map('EmailPreSend', ['messagename' => 'Credit Card Payment Failed', 'relid' => 0]), 'no relid');
            $this->assertSame([], $m->map('InvoicePaid', ['invoiceid' => 'abc']), 'bad id');
            // WHMCS 8 ClientAdd passes user_id = tblusers login ID; it must never be taken as the client ID.
            $this->assertSame([], $m->map('ClientAdd', ['user_id' => 42]), 'user_id is not a client id');
            $this->assertSame('client.created:43', $m->map('ClientAdd', ['client_id' => 43, 'user_id' => 42])[0]['event_key']);
        }

        public function test_hooks_php_wraps_every_handler_in_try_catch_throwable(): void
        {
            $src = (string) file_get_contents(__DIR__.'/../modules/addons/wagw/hooks.php');
            $this->assertGreaterThanOrEqual(2, substr_count($src, 'add_hook('));
            $this->assertSame(substr_count($src, 'add_hook('), substr_count($src, 'catch (Throwable'));
        }

        public function test_configured_template_lists_replace_the_defaults(): void
        {
            $m = $this->mapper(['payment_failed_templates' => "Payment Declined\nCard Failed", 'domain_reminder_templates' => 'Domain Soon, Domain Now']);

            $this->assertSame([], $m->map('EmailPreSend', ['messagename' => 'Credit Card Payment Failed', 'relid' => 100]));
            $this->assertSame('payment.failed', $m->map('EmailPreSend', ['messagename' => 'Card Failed', 'relid' => 100])[0]['event_type']);
            $this->assertSame('domain.expiry_reminder:400:Domain Now:2026-12-16', $m->map('EmailPreSend', ['messagename' => 'Domain Now', 'relid' => 400])[0]['event_key']);
        }

        public function test_client_upserted_key_follows_the_snapshot_and_backfill_entry_point(): void
        {
            $m = $this->mapper();
            $before = $m->clientUpserted(42);
            $this->assertNotNull($before);
            $this->assertSame($before['event_key'], $m->clientUpserted(42)['event_key']);

            Capsule::table('tblclients')->where('id', 42)->update(['phonenumber' => '+263.779999999']);
            $after = $m->clientUpserted(42);
            $this->assertNotSame($before['event_key'], $after['event_key']);
            $this->assertSame('client.upserted:42:'.ClientSnapshot::hash($after['payload']['client']), $after['event_key']);
            $this->assertSame([], $after['payload']['subject']);
            $this->assertNull($m->clientUpserted(999));
        }

        public function test_consent_values_map_to_granted_denied_unknown(): void
        {
            foreach (['on', 'Yes', ' TRUE ', '1', 'granted'] as $v) {
                $this->assertSame('granted', ClientSnapshot::consent($v), $v);
            }
            foreach (['no', 'off', '0', 'Denied'] as $v) {
                $this->assertSame('denied', ClientSnapshot::consent($v), $v);
            }
            foreach ([null, '', 'maybe'] as $v) {
                $this->assertSame('unknown', ClientSnapshot::consent($v));
            }

            Capsule::table('tblcustomfieldsvalues')->where('fieldid', 8)->update(['value' => 'No']);
            $this->assertSame('denied', (new ClientSnapshot($this->config()))->forClient(42)['whatsapp_consent']);
            // Consent field not configured: always unknown.
            $this->assertSame('unknown', (new ClientSnapshot($this->config(['whatsapp_consent_field_id' => ''])))->forClient(42)['whatsapp_consent']);
            $this->assertNull((new ClientSnapshot($this->config(['whatsapp_number_field_id' => ''])))->forClient(42)['whatsapp_raw']);
        }

        public function test_overlong_event_keys_are_hashed_within_the_limit(): void
        {
            $long = str_repeat('Very Long Domain Reminder Template Name ', 6);
            $m = $this->mapper(['domain_reminder_templates' => $long]);
            $event = $m->map('EmailPreSend', ['messagename' => trim($long), 'relid' => 400])[0];

            $this->assertLessThanOrEqual(191, strlen($event['event_key']));
            $this->assertMatchesRegularExpression('/^domain\.expiry_reminder:[0-9a-f]{40}$/', $event['event_key']);
            $this->assertSame($event['event_key'], $event['payload']['event_key']);
        }
    }
}
