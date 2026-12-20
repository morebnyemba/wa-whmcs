<?php

declare(strict_types=1);

namespace {
    // Minimal WHMCS add_hook() stub (also defined by EventMapperTest; whichever loads first wins).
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
    use Wagw\Tests\Support\WhmcsTestCase;
    use WHMCS\Database\Capsule;
    use WHMCS\Module\Addon\Wagw\Config;
    use WHMCS\Module\Addon\Wagw\Dispatch\Client;
    use WHMCS\Module\Addon\Wagw\Dispatch\Dispatcher;
    use WHMCS\Module\Addon\Wagw\Outbox\Outbox;

    final class DispatcherTest extends WhmcsTestCase
    {
        private DateTimeImmutable $now;

        /** Seconds the fake clock advances on every HTTP request (simulates slow central responses). */
        private int $secondsPerRequest = 0;

        protected function setUp(): void
        {
            parent::setUp();
            $this->now = new DateTimeImmutable('2026-12-16 10:00:00', new DateTimeZone('UTC'));
            $this->secondsPerRequest = 0;
            Outbox::ensureSchema();
            $s = Capsule::schema();
            $s->create('tbladdonmodules', static function (Blueprint $t): void {
                $t->string('module');
                $t->string('setting');
                $t->text('value')->nullable();
            });
            $s->create('tblclients', static function (Blueprint $t): void {
                $t->increments('id');
                $t->string('firstname');
                $t->string('lastname');
                $t->string('companyname')->default('');
                $t->string('email');
                $t->string('country')->default('');
                $t->string('phonenumber')->default('');
                $t->string('status')->default('Active');
                $t->string('password')->default('');
            });
            $s->create('tblcustomfieldsvalues', static function (Blueprint $t): void {
                $t->integer('fieldid');
                $t->integer('relid');
                $t->text('value');
            });
        }

        // ------------------------------------------------------------------ helpers

        private function clock(): callable
        {
            return fn (): DateTimeImmutable => $this->now;
        }

        private function advance(int $seconds): void
        {
            $this->now = $this->now->modify('+'.$seconds.' seconds');
        }

        private function config(array $overrides = []): Config
        {
            return Config::fromArray($this->validVars($overrides));
        }

        /** Transport that records requests and advances the fake clock. */
        private function slowTransport(): callable
        {
            $inner = $this->transport();

            return function (...$args) use ($inner): array {
                $this->advance($this->secondsPerRequest);

                return $inner(...$args);
            };
        }

        private function dispatcher(array $overrides = []): Dispatcher
        {
            $config = $this->config($overrides);
            $client = $config->isValid()
                ? new Client($config->centralUrl(), $config->installationId(), $config->signingSecret(), $this->slowTransport(), fn (): int => $this->now->getTimestamp())
                : null;

            return new Dispatcher($config, $client, $this->clock());
        }

        /** Mark the backfill finished so it does not add client.upserted rows to dispatch tests. */
        private function backfillDone(): void
        {
            Dispatcher::startBackfill($this->now);
            Capsule::table(Dispatcher::STATE_TABLE)->where('name', Dispatcher::KEY_BACKFILL_STATUS)->update(['value' => Dispatcher::BACKFILL_DONE]);
        }

        private function seedEvents(int $count, string $prefix = 'invoice.created'): void
        {
            for ($i = 1; $i <= $count; $i++) {
                Outbox::record($prefix.':'.$i, 'invoice.created', ['event_key' => $prefix.':'.$i, 'event_type' => 'invoice.created', 'schema_version' => 1], $this->now);
            }
        }

        private function seedClients(int $count): void
        {
            $rows = [];
            for ($i = 1; $i <= $count; $i++) {
                $rows[] = ['id' => $i, 'firstname' => 'First'.$i, 'lastname' => 'Last', 'email' => "c{$i}@example.com", 'country' => 'ZW', 'password' => 'hash-'.$i];
                if (count($rows) === 100) {
                    Capsule::table('tblclients')->insert($rows);
                    $rows = [];
                }
            }
            if ($rows !== []) {
                Capsule::table('tblclients')->insert($rows);
            }
        }

        /** Queue an "all accepted" response for the next events request. */
        private function queueAccepted(int $from, int $to, string $prefix = 'invoice.created'): void
        {
            $results = [];
            for ($i = $from; $i <= $to; $i++) {
                $results[] = ['event_key' => $prefix.':'.$i, 'result' => 'accepted'];
            }
            $this->queueJson(200, ['results' => $results]);
        }

        private function queueHeartbeatOk(): void
        {
            $this->queueJson(200, ['ok' => true]);
        }

        private function row(string $key): object
        {
            return Capsule::table(Outbox::TABLE)->where('event_key', $key)->first();
        }

        /** @return list<array<string, mixed>> */
        private function eventRequests(): array
        {
            return array_values(array_filter($this->requests, static fn (array $r): bool => str_ends_with($r['url'], Client::PATH_EVENTS)));
        }

        /** @return list<array<string, mixed>> */
        private function heartbeatRequests(): array
        {
            return array_values(array_filter($this->requests, static fn (array $r): bool => str_ends_with($r['url'], Client::PATH_HEARTBEAT)));
        }

        private function logMessages(): array
        {
            return Capsule::table(Outbox::LOG_TABLE)->orderBy('id')->pluck('message')->all();
        }

        // ------------------------------------------------------------------ ADR-015 invoice PDFs

        private function pdfDispatcher(callable $generator, array $overrides = []): Dispatcher
        {
            $config = $this->config($overrides);
            $client = new Client($config->centralUrl(), $config->installationId(), $config->signingSecret(), $this->slowTransport(), fn (): int => $this->now->getTimestamp());

            return new Dispatcher($config, $client, $this->clock(), new \WHMCS\Module\Addon\Wagw\Documents\InvoicePdf($generator));
        }

        private function seedInvoiceEvent(string $key, int $invoiceId, string $type = 'invoice.created'): void
        {
            Outbox::record($key, $type, ['event_key' => $key, 'event_type' => $type, 'schema_version' => 1,
                'subject' => ['invoice' => ['id' => $invoiceId, 'number' => 'INV-'.$invoiceId]]], $this->now);
        }

        public function test_invoice_pdf_is_uploaded_before_its_event_and_only_once(): void
        {
            $this->backfillDone();
            $this->seedInvoiceEvent('invoice.created:1', 1042);
            Outbox::record('service.suspended:1', 'service.suspended', ['event_key' => 'service.suspended:1', 'event_type' => 'service.suspended'], $this->now);
            $made = [];
            $dispatcher = $this->pdfDispatcher(function (int $id) use (&$made): string {
                $made[] = $id;

                return "%PDF-1.4\n% invoice ".$id."\n%%EOF\n";
            });

            $this->queueJson(200, ['ok' => true, 'id' => 1, 'duplicate' => false]);
            $this->queueJson(200, ['results' => [['event_key' => 'invoice.created:1', 'result' => 'accepted'], ['event_key' => 'service.suspended:1', 'result' => 'accepted']]]);
            $this->queueHeartbeatOk();
            $dispatcher->run();

            $this->assertSame([1042], $made, 'only invoice events get a PDF');
            $this->assertStringEndsWith(Client::PATH_DOCUMENTS, $this->requests[0]['url'], 'the PDF goes first');
            $this->assertStringEndsWith(Client::PATH_EVENTS, $this->requests[1]['url']);
            $doc = json_decode($this->requests[0]['body'], true);
            $this->assertSame(['kind' => 'invoice_pdf', 'invoice_id' => 1042, 'invoice_number' => 'INV-1042'], array_diff_key($doc, ['content_base64' => 1]));
            $this->assertStringStartsWith('%PDF-', base64_decode($doc['content_base64']));
            $this->assertArrayHasKey('X-WAGW-Signature', self::headerMap($this->requests[0]['headers']));

            // A retried batch does not upload the same event's PDF again.
            $this->assertNotNull(Capsule::table(Dispatcher::STATE_TABLE)->where('name', Dispatcher::PDF_STATE_PREFIX.sha1('invoice.created:1'))->first());
        }

        public function test_no_pdf_when_disabled_or_unavailable_and_events_still_go(): void
        {
            $this->backfillDone();
            $this->seedInvoiceEvent('invoice.created:1', 7);
            $this->queueAccepted(1, 1);
            $this->queueHeartbeatOk();
            $this->pdfDispatcher(fn (int $id): string => "%PDF-1.4\n", ['invoice_pdf_disabled' => 'on'])->run();
            $this->assertCount(1, $this->eventRequests());
            $this->assertCount(2, $this->requests, 'events and heartbeat only');

            // Generator returns something that is not a PDF: logged with the invoice id only, the event still goes.
            $this->seedInvoiceEvent('invoice.created:2', 8);
            $this->queueAccepted(2, 2);
            $this->queueHeartbeatOk();
            $this->pdfDispatcher(fn (int $id): string => '<html>error</html>')->run();
            $this->assertContains('Invoice PDF could not be generated', $this->logMessages());
            $this->assertSame('accepted', $this->row('invoice.created:2')->status);
        }

        public function test_pdf_upload_network_failure_leaves_it_for_the_next_run(): void
        {
            $this->backfillDone();
            $this->seedInvoiceEvent('invoice.created:1', 9);
            $this->queueNetworkError('timeout');
            $this->queueNetworkError('timeout');
            $this->pdfDispatcher(fn (int $id): string => "%PDF-1.4\n% x\n")->run();
            $this->assertNull(Capsule::table(Dispatcher::STATE_TABLE)->where('name', Dispatcher::PDF_STATE_PREFIX.sha1('invoice.created:1'))->first());
            $this->assertContains('Invoice PDF upload failed', $this->logMessages());
        }

        // ------------------------------------------------------------------ batches and results

        public function test_pending_events_are_posted_in_signed_batches_of_50(): void
        {
            $this->backfillDone();
            $this->seedEvents(120);
            $this->queueAccepted(1, 50);
            $this->queueAccepted(51, 100);
            $this->queueAccepted(101, 120);
            $this->queueHeartbeatOk();

            $summary = $this->dispatcher()->run();

            $this->assertSame(Dispatcher::STATUS_OK, $summary['status']);
            $this->assertSame(3, $summary['batches']);
            $this->assertSame(120, $summary['sent']);
            $this->assertSame(120, $summary['accepted']);
            $requests = $this->eventRequests();
            $this->assertCount(3, $requests);
            $this->assertSame([50, 50, 20], array_map(static fn (array $r): int => count(json_decode($r['body'], true)['events']), $requests));
            $first = json_decode($requests[0]['body'], true)['events'][0];
            $this->assertSame('invoice.created:1', $first['event_key']);
            $h = self::headerMap($requests[0]['headers']);
            $this->assertSame(Client::sign(self::SECRET, $h['X-WAGW-Timestamp'], $h['X-WAGW-Nonce'], 'POST', '/api/v1/events', $requests[0]['body']), $h['X-WAGW-Signature']);
            $this->assertSame(5, $requests[0]['connect_timeout']);
            $this->assertSame(15, $requests[0]['timeout']);
            $this->assertSame(['pending' => 0, 'accepted' => 120, 'rejected' => 0], Outbox::counts());
        }

        public function test_configured_batch_size_is_capped_at_50(): void
        {
            $this->backfillDone();
            $this->seedEvents(30);
            $this->queueAccepted(1, 10);
            $this->queueAccepted(11, 20);
            $this->queueAccepted(21, 30);
            $this->queueHeartbeatOk();

            $this->dispatcher(['dispatch_batch_size' => '10'])->run();

            $this->assertSame([10, 10, 10], array_map(static fn (array $r): int => count(json_decode($r['body'], true)['events']), $this->eventRequests()));
            $this->assertLessThanOrEqual(50, $this->config(['dispatch_batch_size' => '500'])->dispatchBatchSize());
        }

        public function test_per_event_results_are_applied(): void
        {
            $this->backfillDone();
            $this->seedEvents(4);
            $this->queueJson(200, ['results' => [
                ['event_key' => 'invoice.created:1', 'result' => 'accepted'],
                ['event_key' => 'invoice.created:2', 'result' => 'duplicate'],
                ['event_key' => 'invoice.created:3', 'result' => 'rejected', 'reason' => 'schema: client.email missing'],
                // invoice.created:4 has no result: retried with backoff.
            ]]);
            $this->queueHeartbeatOk();

            $summary = $this->dispatcher()->run();

            $this->assertSame(2, $summary['accepted']);
            $this->assertSame(1, $summary['rejected']);
            $this->assertSame(1, $summary['retried']);
            $this->assertSame('accepted', $this->row('invoice.created:1')->status);
            $this->assertSame('accepted', $this->row('invoice.created:2')->status);
            $this->assertSame('2026-12-16 10:00:00', $this->row('invoice.created:1')->accepted_at);
            $rejected = $this->row('invoice.created:3');
            $this->assertSame('rejected', $rejected->status);
            $this->assertSame('rejected: schema: client.email missing', $rejected->last_error);
            $missing = $this->row('invoice.created:4');
            $this->assertSame('pending', $missing->status);
            $this->assertSame(1, (int) $missing->attempts);
            $this->assertSame('2026-12-16 10:01:00', $missing->next_attempt_at);
            $this->assertContains('Event rejected by central', $this->logMessages());
            $this->assertContains('Central returned no result for some events', $this->logMessages());
        }

        public function test_rejected_events_are_never_resent(): void
        {
            $this->backfillDone();
            $this->seedEvents(1);
            $this->queueJson(200, ['results' => [['event_key' => 'invoice.created:1', 'result' => 'rejected', 'reason' => 'bad']]]);
            $this->queueHeartbeatOk();
            $this->dispatcher()->run();

            $this->advance(7200);
            $this->queueHeartbeatOk();
            $summary = $this->dispatcher()->run();

            $this->assertSame(0, $summary['batches']);
            $this->assertCount(1, $this->eventRequests());
        }

        // ------------------------------------------------------------------ failures and backoff

        public function test_failed_request_keeps_the_batch_pending_with_backoff_doubling_to_60_minutes(): void
        {
            $this->backfillDone();
            $this->seedEvents(2);
            $expected = [1, 2, 4, 8, 16, 32, 60, 60];

            foreach ($expected as $i => $minutes) {
                $this->queueNetworkError('Connection timed out');
                $summary = $this->dispatcher()->run();

                $this->assertSame(1, $summary['batches'], "attempt {$i}");
                $this->assertSame('network_error', $summary['error']);
                $this->assertSame(2, $summary['retried']);
                $row = $this->row('invoice.created:1');
                $this->assertSame('pending', $row->status);
                $this->assertSame($i + 1, (int) $row->attempts);
                $this->assertSame($this->now->modify("+{$minutes} minutes")->format('Y-m-d H:i:s'), $row->next_attempt_at, "attempt {$i}");
                $this->assertStringStartsWith('network_error: ', (string) $row->last_error);

                // Not due yet: a run just before next_attempt_at sends nothing.
                $this->advance($minutes * 60 - 1);
                $this->queueHeartbeatOk();
                $this->assertSame(0, $this->dispatcher()->run()['batches']);
                $this->advance(1);
            }

            // Never gives up: once central answers, the rows are delivered.
            $this->queueAccepted(1, 2);
            $this->queueHeartbeatOk();
            $summary = $this->dispatcher()->run();
            $this->assertSame(2, $summary['accepted']);
            $this->assertContains('Event delivery recovered', $this->logMessages());
        }

        public function test_backoff_schedule(): void
        {
            $this->assertSame([1, 1, 2, 4, 8, 16, 32, 60, 60, 60], array_map(Outbox::backoffMinutes(...), [0, 1, 2, 3, 4, 5, 6, 7, 8, 50]));
        }

        public function test_http_error_stops_the_run_and_is_logged_once_per_hour(): void
        {
            $this->backfillDone();
            $this->seedEvents(60);
            $this->queueJson(401, ['error' => ['code' => 'invalid_signature', 'message' => 'Signature mismatch', 'request_id' => 'req-1']]);
            $this->queueHeartbeatOk();

            $summary = $this->dispatcher()->run();

            $this->assertSame('invalid_signature', $summary['error']);
            $this->assertSame(1, $summary['batches'], 'no further batch after a failed request');
            $this->assertSame(50, $summary['retried']);
            $this->assertTrue($summary['heartbeat'], 'heartbeat still sent when central answered');
            $this->assertSame(10, Capsule::table(Outbox::TABLE)->where('attempts', 0)->count());

            $this->advance(60);
            $this->queueJson(401, ['error' => ['code' => 'invalid_signature', 'message' => 'Signature mismatch']]);
            $this->queueHeartbeatOk();
            $this->dispatcher()->run();

            $failures = array_filter($this->logMessages(), static fn (string $m): bool => str_starts_with($m, 'Event delivery failed'));
            $this->assertCount(1, $failures, 'the same error is not logged every minute');
        }

        public function test_invalid_response_without_results_is_retried(): void
        {
            $this->backfillDone();
            $this->seedEvents(1);
            $this->queueJson(200, ['ok' => true]);
            $this->queueHeartbeatOk();

            $summary = $this->dispatcher()->run();

            $this->assertSame('invalid_response', $summary['error']);
            $this->assertSame('pending', $this->row('invoice.created:1')->status);
            $this->assertSame(1, (int) $this->row('invoice.created:1')->attempts);
        }

        // ------------------------------------------------------------------ budget, heartbeat, lock

        public function test_no_new_batch_starts_after_the_40_second_budget(): void
        {
            $this->backfillDone();
            $this->seedEvents(200);
            $this->secondsPerRequest = 25;
            $this->queueAccepted(1, 50);
            $this->queueAccepted(51, 100);
            $this->queueAccepted(101, 150);
            $this->queueHeartbeatOk();

            $summary = $this->dispatcher()->run(Dispatcher::BUDGET_SECONDS);

            // t=0 batch 1 (ends t=25), t=25 batch 2 (ends t=50), t=50 is past the 40 s budget.
            $this->assertSame(40, Dispatcher::BUDGET_SECONDS);
            $this->assertSame(2, $summary['batches']);
            $this->assertSame(100, $summary['accepted']);
            $this->assertSame(100, Outbox::backlog());
            $this->assertCount(1, $this->heartbeatRequests());
        }

        public function test_heartbeat_is_sent_every_run_with_the_backlog(): void
        {
            $this->backfillDone();
            $this->queueHeartbeatOk();
            $summary = $this->dispatcher()->run();

            $this->assertSame(0, $summary['batches']);
            $this->assertTrue($summary['heartbeat']);
            $this->assertCount(1, $this->heartbeatRequests());
            $this->assertSame(['addon_version' => Config::ADDON_VERSION, 'outbox_backlog' => 0], json_decode($this->heartbeatRequests()[0]['body'], true));

            $this->seedEvents(3);
            $this->advance(60);
            $this->queueJson(200, ['results' => [['event_key' => 'invoice.created:1', 'result' => 'accepted']]]);
            $this->queueHeartbeatOk();
            $this->dispatcher()->run();

            $this->assertCount(2, $this->heartbeatRequests());
            $this->assertSame(2, json_decode($this->heartbeatRequests()[1]['body'], true)['outbox_backlog']);
        }

        public function test_heartbeat_is_skipped_when_central_is_unreachable(): void
        {
            $this->backfillDone();
            $this->seedEvents(1);
            $this->queueNetworkError('Could not resolve host');

            $summary = $this->dispatcher()->run();

            $this->assertNull($summary['heartbeat']);
            $this->assertCount(0, $this->heartbeatRequests());
        }

        public function test_failed_heartbeat_is_logged_and_does_not_fail_the_run(): void
        {
            $this->backfillDone();
            $this->queueJson(503, ['error' => ['code' => 'maintenance', 'message' => 'down']]);

            $summary = $this->dispatcher()->run();

            $this->assertSame(Dispatcher::STATUS_OK, $summary['status']);
            $this->assertFalse($summary['heartbeat']);
            $this->assertContains('Heartbeat failed', $this->logMessages());
        }

        public function test_single_runner_lock_makes_an_overlapping_run_exit_at_once(): void
        {
            $this->backfillDone();
            $this->seedEvents(1);
            Capsule::table(Dispatcher::STATE_TABLE)->insert(['name' => Dispatcher::KEY_LOCK, 'value' => 'other-run', 'updated_at' => $this->now->format('Y-m-d H:i:s')]);

            $summary = $this->dispatcher()->run();

            $this->assertSame(Dispatcher::STATUS_LOCKED, $summary['status']);
            $this->assertSame([], $this->requests);
            $this->assertSame('pending', $this->row('invoice.created:1')->status);
        }

        public function test_a_stale_lock_from_a_crashed_run_is_taken_over_and_released(): void
        {
            $this->backfillDone();
            Capsule::table(Dispatcher::STATE_TABLE)->insert([
                'name' => Dispatcher::KEY_LOCK,
                'value' => 'crashed-run',
                'updated_at' => $this->now->modify('-'.(Dispatcher::LOCK_LEASE_SECONDS + 1).' seconds')->format('Y-m-d H:i:s'),
            ]);
            $this->queueHeartbeatOk();

            $summary = $this->dispatcher()->run();

            $this->assertSame(Dispatcher::STATUS_OK, $summary['status']);
            $this->assertSame('', Capsule::table(Dispatcher::STATE_TABLE)->where('name', Dispatcher::KEY_LOCK)->value('value'), 'lock released after the run');
        }

        public function test_lock_is_released_when_the_run_throws(): void
        {
            $this->backfillDone();
            $this->seedEvents(1);
            $config = $this->config();
            $client = new Client($config->centralUrl(), $config->installationId(), $config->signingSecret(), static function (): array {
                throw new \RuntimeException('boom');
            });

            try {
                (new Dispatcher($config, $client, $this->clock()))->run();
                $this->fail('expected exception');
            } catch (\RuntimeException) {
            }

            $this->assertSame('', Capsule::table(Dispatcher::STATE_TABLE)->where('name', Dispatcher::KEY_LOCK)->value('value'));
        }

        public function test_mysql_uses_a_database_scoped_get_lock_and_releases_it(): void
        {
            // A MySqlConnection over an SQLite PDO with GET_LOCK/RELEASE_LOCK emulated (server-wide named locks).
            $held = [];
            $calls = [];
            $pdo = new \PDO('sqlite::memory:');
            $register = method_exists($pdo, 'sqliteCreateFunction') ? 'sqliteCreateFunction' : 'createFunction';
            $pdo->{$register}('GET_LOCK', static function (string $name, int $timeout) use (&$held, &$calls): int {
                $calls[] = ['GET_LOCK', $name, $timeout];
                if (isset($held[$name])) {
                    return 0;
                }
                $held[$name] = true;

                return 1;
            }, 2);
            $pdo->{$register}('RELEASE_LOCK', static function (string $name) use (&$held, &$calls): int {
                $calls[] = ['RELEASE_LOCK', $name];
                $was = isset($held[$name]);
                unset($held[$name]);

                return $was ? 1 : 0;
            }, 1);

            $manager = new \Illuminate\Database\Capsule\Manager();
            $manager->addConnection(['driver' => 'mysql', 'database' => 'whmcs_db', 'prefix' => '']);
            $manager->getDatabaseManager()->extend('default', static fn (array $config): \Illuminate\Database\MySqlConnection => new \Illuminate\Database\MySqlConnection($pdo, 'whmcs_db', '', $config));
            $manager->setAsGlobal();

            $dispatcher = $this->dispatcher();
            $acquire = new \ReflectionMethod(Dispatcher::class, 'acquireLock');
            $release = new \ReflectionMethod(Dispatcher::class, 'releaseLock');
            $name = 'wagw_dispatch_'.substr(sha1('whmcs_db'), 0, 16);

            // Another run (another MySQL session) holds the lock: exit at once, timeout 0.
            $held[$name] = true;
            $this->assertFalse($acquire->invoke($dispatcher));
            $this->assertSame(['GET_LOCK', $name, 0], $calls[0]);
            unset($held[$name]);

            $this->assertTrue($acquire->invoke($dispatcher));
            $this->assertArrayHasKey($name, $held);
            $this->assertLessThanOrEqual(64, strlen($name));
            $this->assertFalse($acquire->invoke($this->dispatcher()), 'second runner is refused while the lock is held');

            $release->invoke($dispatcher);
            $this->assertSame([], $held, 'lock released');
            $this->assertSame(['RELEASE_LOCK', $name], end($calls));
        }

        // ------------------------------------------------------------------ backfill

        public function test_client_backfill_pages_200_clients_per_run_as_client_upserted(): void
        {
            $this->seedClients(450);
            $dispatcher = $this->dispatcher(['central_url' => '']); // not configured: backfill only, no network

            $runs = [];
            for ($i = 0; $i < 4; $i++) {
                $runs[] = $dispatcher->run()['backfilled'];
                $this->advance(60);
            }

            $this->assertSame([200, 200, 50, 0], $runs);
            $this->assertSame(Dispatcher::BACKFILL_PAGE_SIZE, 200);
            $this->assertSame(450, Capsule::table(Outbox::TABLE)->where('event_type', 'client.upserted')->count());
            $state = Dispatcher::backfillState();
            $this->assertSame(Dispatcher::BACKFILL_DONE, $state['status']);
            $this->assertSame(450, $state['cursor']);
            $this->assertSame(450, $state['recorded']);
            $this->assertNotNull($state['completed_at']);
            $this->assertSame([], $this->requests);

            $row = Capsule::table(Outbox::TABLE)->orderBy('id')->first();
            $payload = json_decode($row->payload, true);
            $this->assertMatchesRegularExpression('/^client\.upserted:1:[0-9a-f]{40}$/', $row->event_key);
            $this->assertSame('client.upserted', $payload['event_type']);
            $this->assertSame(1, $payload['client']['id']);
            $this->assertStringNotContainsString('hash-1', $row->payload, 'client password hash is never forwarded');
            $this->assertContains('Client backfill completed', $this->logMessages());
        }

        public function test_backfill_does_not_duplicate_unchanged_snapshots_and_can_be_restarted(): void
        {
            $this->seedClients(3);
            $dispatcher = $this->dispatcher(['central_url' => '']);
            $dispatcher->run();
            $this->assertSame(3, Outbox::backlog());

            Dispatcher::startBackfill($this->now);
            Capsule::table('tblclients')->where('id', 2)->update(['firstname' => 'Changed']);
            $summary = $dispatcher->run();

            $this->assertSame(1, $summary['backfilled'], 'only the changed snapshot is new');
            $this->assertSame(4, Capsule::table(Outbox::TABLE)->where('event_type', 'client.upserted')->count());
        }

        public function test_backfill_needs_capture_enabled(): void
        {
            $this->seedClients(5);
            $summary = $this->dispatcher(['central_url' => '', 'capture_enabled' => ''])->run();

            $this->assertSame(0, $summary['backfilled']);
            $this->assertSame(0, Outbox::backlog());
        }

        public function test_backfilled_events_are_dispatched_in_the_same_run(): void
        {
            $this->seedClients(2);
            $this->queueJson(200, ['results' => []]); // results do not matter here: the request body is checked
            $this->queueHeartbeatOk();

            $summary = $this->dispatcher()->run();

            $this->assertSame(2, $summary['backfilled']);
            $this->assertSame(2, $summary['sent']);
            $events = json_decode($this->eventRequests()[0]['body'], true)['events'];
            $this->assertSame(['client.upserted', 'client.upserted'], array_column($events, 'event_type'));
        }

        // ------------------------------------------------------------------ prune and configuration

        public function test_old_rows_are_pruned_at_most_once_per_hour(): void
        {
            $this->backfillDone();
            $old = $this->now->modify('-31 days')->format('Y-m-d H:i:s');
            $recent = $this->now->modify('-29 days')->format('Y-m-d H:i:s');
            $base = ['event_type' => 'invoice.created', 'payload' => '{}', 'attempts' => 0, 'next_attempt_at' => $old, 'created_at' => $old];
            Capsule::table(Outbox::TABLE)->insert([
                $base + ['event_key' => 'old-accepted', 'status' => 'accepted', 'accepted_at' => $old],
                $base + ['event_key' => 'old-rejected', 'status' => 'rejected', 'accepted_at' => $old],
                $base + ['event_key' => 'recent-accepted', 'status' => 'accepted', 'accepted_at' => $recent],
            ]);
            Capsule::table(Outbox::LOG_TABLE)->insert([
                ['level' => 'info', 'message' => 'old log', 'context' => null, 'created_at' => $this->now->modify('-91 days')->format('Y-m-d H:i:s')],
                ['level' => 'info', 'message' => 'recent log', 'context' => null, 'created_at' => $this->now->modify('-89 days')->format('Y-m-d H:i:s')],
            ]);
            $this->queueHeartbeatOk();

            $summary = $this->dispatcher()->run();

            $this->assertSame(['outbox' => 2, 'log' => 1], $summary['pruned']);
            $this->assertSame(['recent-accepted'], Capsule::table(Outbox::TABLE)->pluck('event_key')->all());
            $this->assertNotContains('old log', $this->logMessages());
            $this->assertContains('recent log', $this->logMessages());

            $this->advance(600);
            $this->queueHeartbeatOk();
            $this->assertNull($this->dispatcher()->run()['pruned'], 'not again within the hour');

            $this->advance(3000);
            $this->queueHeartbeatOk();
            $this->assertSame(['outbox' => 0, 'log' => 0], $this->dispatcher()->run()['pruned']);
        }

        public function test_old_pending_rows_are_never_pruned(): void
        {
            $this->backfillDone();
            $old = $this->now->modify('-200 days')->format('Y-m-d H:i:s');
            Capsule::table(Outbox::TABLE)->insert(['event_key' => 'stuck', 'event_type' => 'invoice.created', 'payload' => '{}', 'status' => 'pending', 'attempts' => 40, 'next_attempt_at' => $this->now->modify('+1 hour')->format('Y-m-d H:i:s'), 'created_at' => $old]);
            $this->queueHeartbeatOk();

            $this->dispatcher()->run();

            $this->assertSame('pending', $this->row('stuck')->status);
        }

        public function test_invalid_config_skips_sending_and_warns_once_per_hour(): void
        {
            $this->backfillDone();
            $this->seedEvents(2);

            $summary = $this->dispatcher(['signing_secret' => 'short'])->run();
            $this->advance(60);
            $this->dispatcher(['signing_secret' => 'short'])->run();

            $this->assertSame(Dispatcher::STATUS_SKIPPED, $summary['status']);
            $this->assertSame('not_configured', $summary['reason']);
            $this->assertSame([], $this->requests);
            $this->assertSame(2, Outbox::backlog());
            $warnings = array_filter($this->logMessages(), static fn (string $m): bool => str_starts_with($m, 'Dispatcher is not sending'));
            $this->assertCount(1, $warnings);
            $context = (string) Capsule::table(Outbox::LOG_TABLE)->where('message', 'like', 'Dispatcher is not sending%')->value('context');
            $this->assertStringNotContainsString('short', $context);
        }

        // ------------------------------------------------------------------ entry points

        public function test_run_safely_never_throws_and_skips_without_schema(): void
        {
            Capsule::schema()->drop(Outbox::TABLE);

            $summary = Dispatcher::runSafely(Dispatcher::SOURCE_CRON, 40, $this->config(), $this->transport(), $this->clock());

            $this->assertSame(['status' => Dispatcher::STATUS_SKIPPED, 'reason' => 'schema_missing'], $summary);
        }

        public function test_run_safely_logs_unexpected_errors(): void
        {
            Capsule::schema()->drop('tblclients');

            $summary = Dispatcher::runSafely(Dispatcher::SOURCE_CRON, 40, $this->config(), $this->transport(), $this->clock());

            $this->assertSame(Dispatcher::STATUS_ERROR, $summary['status']);
            $this->assertContains('Dispatcher failed', $this->logMessages());
            $this->assertSame('', Capsule::table(Dispatcher::STATE_TABLE)->where('name', Dispatcher::KEY_LOCK)->value('value'));
        }

        public function test_cron_script_runs_one_dispatch_pass(): void
        {
            Capsule::table('tbladdonmodules')->insert([
                ['module' => 'wagw', 'setting' => 'capture_enabled', 'value' => ''],
                ['module' => 'wagw', 'setting' => 'central_url', 'value' => ''],
            ]);

            $summary = require __DIR__.'/../modules/addons/wagw/cron/dispatch.php';

            $this->assertIsArray($summary);
            $this->assertSame(Dispatcher::SOURCE_CRON, $summary['source']);
            $this->assertSame('not_configured', $summary['reason']);
            $this->assertNotNull(Capsule::table(Dispatcher::STATE_TABLE)->where('name', Dispatcher::KEY_LAST_CRON_RUN_AT)->value('value'));
        }

        public function test_after_cron_job_fallback_is_registered_and_defers_to_an_active_cron(): void
        {
            require_once __DIR__.'/../modules/addons/wagw/hooks.php';
            $this->assertNotEmpty($GLOBALS['wagw_test_hooks']['AfterCronJob'] ?? [], 'AfterCronJob not registered');

            $this->backfillDone();
            $this->queueHeartbeatOk();
            $this->dispatcher()->run(40, Dispatcher::SOURCE_CRON);

            $this->advance(60);
            $skipped = $this->dispatcher()->run(40, Dispatcher::SOURCE_HOOK);
            $this->assertSame(Dispatcher::STATUS_SKIPPED, $skipped['status']);
            $this->assertSame('cron_active', $skipped['reason']);

            $this->advance(Dispatcher::FALLBACK_IDLE_SECONDS);
            $this->seedEvents(1);
            $this->queueAccepted(1, 1);
            $this->queueHeartbeatOk();
            $ran = $this->dispatcher()->run(40, Dispatcher::SOURCE_HOOK);
            $this->assertSame(Dispatcher::STATUS_OK, $ran['status']);
            $this->assertSame(1, $ran['accepted']);
        }

        public function test_after_cron_job_handler_never_throws(): void
        {
            require_once __DIR__.'/../modules/addons/wagw/hooks.php';
            $handler = $GLOBALS['wagw_test_hooks']['AfterCronJob'][0];
            Capsule::schema()->drop('tbladdonmodules');

            $handler([]);

            $this->assertContains('Dispatcher failed', $this->logMessages());
        }
    }
}
