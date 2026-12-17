<?php

declare(strict_types=1);

namespace Wagw\Tests;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Wagw\Tests\Support\WhmcsTestCase;
use WHMCS\Database\Capsule;
use WHMCS\Module\Addon\Wagw\Outbox\Outbox;

require_once __DIR__.'/../modules/addons/wagw/wagw.php';

final class OutboxTest extends WhmcsTestCase
{
    private static function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time, new DateTimeZone('UTC'));
    }

    public function test_activation_creates_both_tables(): void
    {
        $this->assertFalse(Capsule::schema()->hasTable('mod_wagw_outbox'));

        $result = wagw_activate();

        $this->assertSame('success', $result['status']);
        $this->assertTrue(Capsule::schema()->hasTable('mod_wagw_outbox'));
        $this->assertTrue(Capsule::schema()->hasTable('mod_wagw_log'));
        foreach (['id', 'event_key', 'event_type', 'payload', 'status', 'attempts', 'next_attempt_at', 'last_error', 'created_at', 'accepted_at'] as $col) {
            $this->assertTrue(Capsule::schema()->hasColumn('mod_wagw_outbox', $col), $col);
        }
        foreach (['id', 'level', 'message', 'context', 'created_at'] as $col) {
            $this->assertTrue(Capsule::schema()->hasColumn('mod_wagw_log', $col), $col);
        }
    }

    public function test_activation_is_idempotent_and_keeps_data(): void
    {
        $this->assertSame('success', wagw_activate()['status']);
        Outbox::record('invoice.created:1:42', 'invoice.created', ['invoice_id' => 42]);

        $this->assertSame('success', wagw_activate()['status']);
        wagw_upgrade(['version' => '0.0.9']);

        $this->assertSame(1, Capsule::table('mod_wagw_outbox')->count());
        $this->assertSame(1, Outbox::backlog());
    }

    public function test_deactivate_keeps_tables_so_pending_events_survive(): void
    {
        wagw_activate();
        Outbox::record('k1', 'invoice.created', ['invoice_id' => 1]);

        $this->assertSame('success', wagw_deactivate()['status']);

        $this->assertTrue(Outbox::schemaExists());
        $this->assertSame(1, Outbox::backlog());
    }

    public function test_activate_reports_an_error_instead_of_throwing(): void
    {
        $broken = new \Illuminate\Database\Capsule\Manager();
        $broken->addConnection(['driver' => 'sqlite', 'database' => __DIR__.'/no-such-dir/whmcs.sqlite', 'prefix' => '']);
        $broken->setAsGlobal();

        $result = wagw_activate();

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('Could not create the addon tables', $result['description']);
    }

    public function test_record_inserts_once_per_event_key(): void
    {
        Outbox::ensureSchema();

        $this->assertTrue(Outbox::record('invoice.paid:7', 'invoice.paid', ['invoice_id' => 7, 'total_minor' => 1999, 'currency' => 'USD']));
        $this->assertFalse(Outbox::record('invoice.paid:7', 'invoice.paid', ['invoice_id' => 7, 'total_minor' => 1999, 'currency' => 'USD']));

        $row = Capsule::table('mod_wagw_outbox')->first();
        $this->assertSame('pending', $row->status);
        $this->assertSame(0, (int) $row->attempts);
        $this->assertSame(['invoice_id' => 7, 'total_minor' => 1999, 'currency' => 'USD'], json_decode($row->payload, true));
        $this->assertSame(1, Capsule::table('mod_wagw_outbox')->count());
    }

    public function test_record_refuses_floats_and_bad_keys(): void
    {
        Outbox::ensureSchema();

        try {
            Outbox::record('k', 'invoice.paid', ['amounts' => ['total' => 19.99]]);
            $this->fail('float accepted');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('payload.amounts.total', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        Outbox::record(str_repeat('x', 192), 'invoice.paid', []);
    }

    public function test_claim_batch_returns_due_pending_rows_oldest_first(): void
    {
        Outbox::ensureSchema();
        $t0 = self::at('2026-12-16 10:00:00');
        for ($i = 1; $i <= 5; $i++) {
            Outbox::record("k{$i}", 'ticket.opened', ['ticket_id' => $i], $t0);
        }
        Outbox::markAccepted(['k1'], $t0);
        Outbox::markRetry(['k2'], 'network_error', $t0);   // due at 10:01

        $batch = Outbox::claimBatch(2, $t0);
        $this->assertSame(['k3', 'k4'], array_column($batch, 'event_key'));
        $this->assertSame(['ticket_id' => 3], $batch[0]['payload']);

        $later = Outbox::claimBatch(50, self::at('2026-12-16 10:01:00'));
        $this->assertSame(['k2', 'k3', 'k4', 'k5'], array_column($later, 'event_key'));
    }

    public function test_retry_backoff_doubles_from_one_minute_to_a_sixty_minute_cap_and_never_gives_up(): void
    {
        $this->assertSame([1, 2, 4, 8, 16, 32, 60, 60, 60], array_map([Outbox::class, 'backoffMinutes'], range(1, 9)));

        Outbox::ensureSchema();
        $t0 = self::at('2026-12-16 10:00:00');
        Outbox::record('k', 'invoice.created', ['invoice_id' => 1], $t0);
        for ($i = 0; $i < 20; $i++) {
            Outbox::markRetry(['k'], 'http_503', $t0);
        }
        $row = Capsule::table('mod_wagw_outbox')->first();
        $this->assertSame('pending', $row->status);
        $this->assertSame(20, (int) $row->attempts);
        $this->assertSame('2026-12-16 11:00:00', $row->next_attempt_at);
        $this->assertSame('http_503', $row->last_error);
    }

    public function test_accept_and_reject_are_final(): void
    {
        Outbox::ensureSchema();
        $t0 = self::at('2026-12-16 10:00:00');
        Outbox::record('a', 'invoice.created', [], $t0);
        Outbox::record('r', 'invoice.created', [], $t0);

        $this->assertSame(1, Outbox::markAccepted(['a'], $t0));
        $this->assertSame(1, Outbox::markRejected('r', 'unknown_event_type', $t0));
        $this->assertSame(0, Outbox::markRetry(['a', 'r'], 'late failure', $t0));
        $this->assertSame(0, Outbox::markAccepted(['r'], $t0));

        $this->assertSame(['pending' => 0, 'accepted' => 1, 'rejected' => 1], Outbox::counts());
        $this->assertSame('unknown_event_type', Capsule::table('mod_wagw_outbox')->where('event_key', 'r')->value('last_error'));
    }

    public function test_prune_removes_old_finished_rows_and_old_logs_only(): void
    {
        Outbox::ensureSchema();
        $old = self::at('2026-10-01 00:00:00');
        $now = self::at('2026-12-16 00:00:00');
        Outbox::record('old-accepted', 'x.y', [], $old);
        Outbox::markAccepted(['old-accepted'], $old);
        Outbox::record('old-pending', 'x.y', [], $old);
        Outbox::record('new-accepted', 'x.y', [], $now);
        Outbox::markAccepted(['new-accepted'], $now);
        Outbox::log('info', 'old', [], self::at('2026-09-01 00:00:00'));
        Outbox::log('info', 'recent', [], $now);

        $this->assertSame(['outbox' => 1, 'log' => 1], Outbox::prune($now));
        $this->assertSame(['new-accepted', 'old-pending'], Capsule::table('mod_wagw_outbox')->orderBy('event_key')->pluck('event_key')->all());
        $this->assertSame(['recent'], Capsule::table('mod_wagw_log')->pluck('message')->all());
    }

    public function test_stale_pending_count_flags_rows_older_than_24_hours(): void
    {
        Outbox::ensureSchema();
        Outbox::record('stale', 'x.y', [], self::at('2026-12-14 09:00:00'));
        Outbox::record('fresh', 'x.y', [], self::at('2026-12-16 09:00:00'));

        $this->assertSame(1, Outbox::stalePendingCount(self::at('2026-12-16 10:00:00')));
        $this->assertSame('2026-12-14 09:00:00', Outbox::oldestPendingAt());
    }

    public function test_log_redacts_sensitive_context_and_never_throws(): void
    {
        Outbox::ensureSchema();
        Outbox::log('error', 'Dispatch failed', ['event_key' => 'k1', 'signing_secret' => 'zzz', 'email' => 'a@b.c', 'phone' => '+1555', 'nested' => ['api_key' => 'k', 'code' => 'http_500']]);
        Outbox::log('nonsense-level', str_repeat('m', 400));

        $rows = Capsule::table('mod_wagw_log')->orderBy('id')->get();
        $this->assertSame('{"event_key":"k1","nested":{"code":"http_500"}}', $rows[0]->context);
        $this->assertSame('info', $rows[1]->level);
        $this->assertSame(255, strlen($rows[1]->message));

        Capsule::schema()->drop('mod_wagw_log');
        Outbox::log('error', 'table gone');   // must not throw
        $this->addToAssertionCount(1);
    }

    public function test_log_page_is_paginated_newest_first_and_filterable(): void
    {
        Outbox::ensureSchema();
        for ($i = 1; $i <= 60; $i++) {
            Outbox::log($i % 10 === 0 ? 'error' : 'info', "entry {$i}");
        }

        $first = Outbox::logPage(1, 25);
        $this->assertSame(60, $first['total']);
        $this->assertSame(3, $first['pages']);
        $this->assertCount(25, $first['rows']);
        $this->assertSame('entry 60', $first['rows'][0]['message']);

        $last = Outbox::logPage(3, 25);
        $this->assertCount(10, $last['rows']);
        $this->assertSame('entry 1', $last['rows'][9]['message']);

        $this->assertSame(3, Outbox::logPage(99, 25)['page']);   // clamped
        $errors = Outbox::logPage(1, 25, 'error');
        $this->assertSame(6, $errors['total']);
        $this->assertSame('entry 60', $errors['rows'][0]['message']);
    }
}
