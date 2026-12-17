<?php

namespace Tests\Feature;

use App\Domain\Conversations\Message;
use App\Domain\Conversations\MessageStatusMachine as SM;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Support\GatewayFixtures;
use Tests\TestCase;

/** T-03: §7.2 outbound message state machine with the rank guard. */
class StatusMachineTest extends TestCase
{
    use GatewayFixtures, RefreshDatabase;

    private function message(string $status = 'queued'): Message
    {
        return $this->makeOutboundMessage($this->makeConversation($this->makeInstallation()), $status);
    }

    public function test_happy_path_sets_ranks_and_timestamps(): void
    {
        $m = $this->message();

        $this->assertTrue(SM::transition($m, 'sending'));
        $this->assertTrue(SM::transition($m, 'accepted', ['wamid' => 'wamid.1']));
        $this->assertTrue(SM::transition($m, 'delivered'));
        $this->assertTrue(SM::transition($m, 'read'));

        $fresh = $m->fresh();
        $this->assertSame('read', $fresh->status);
        $this->assertSame(4, $fresh->status_rank);
        $this->assertSame('wamid.1', $fresh->wamid);
        $this->assertNotNull($fresh->accepted_at);
        $this->assertNotNull($fresh->delivered_at);
        $this->assertNotNull($fresh->read_at);
    }

    public function test_api_acceptance_is_never_delivery(): void
    {
        $m = $this->message();
        SM::transition($m, 'sending');
        SM::transition($m, 'accepted');

        $this->assertSame('accepted', $m->fresh()->status);
        $this->assertNull($m->fresh()->delivered_at);
    }

    public function test_late_delivered_after_read_changes_nothing(): void
    {
        $m = $this->message();
        SM::transition($m, 'sending');
        SM::transition($m, 'accepted');
        SM::transition($m, 'read');                       // read can arrive before delivered

        $this->assertFalse(SM::transition($m, 'delivered'));
        $this->assertSame('read', $m->fresh()->status);
    }

    public function test_failed_is_final_and_reachable_after_acceptance(): void
    {
        $m = $this->message();
        SM::transition($m, 'sending');
        SM::transition($m, 'accepted');

        $this->assertTrue(SM::transition($m, 'failed', ['error_code' => 131026]));
        $this->assertFalse(SM::transition($m, 'delivered'));
        $this->assertSame(9, $m->fresh()->status_rank);
        $this->assertSame(131026, $m->fresh()->error_code);
    }

    public function test_unknown_outcome_resolves_or_requeues_once(): void
    {
        $m = $this->message();
        SM::transition($m, 'sending');
        $this->assertTrue(SM::transition($m, 'unknown'));
        $this->assertTrue(SM::transition($m, 'accepted', ['wamid' => 'wamid.cb']));   // callback arrived

        $n = $this->message();
        SM::transition($n, 'sending');
        SM::transition($n, 'unknown');
        $this->assertTrue(SM::transition($n, 'queued'));                              // no callback: requeue
    }

    public function test_skipped_is_final(): void
    {
        $m = $this->message('skipped');

        $this->assertFalse(SM::transition($m, 'sending'));
        $this->assertSame('skipped', $m->fresh()->status);
    }

    public function test_stale_model_cannot_overwrite_newer_db_state(): void
    {
        $m = $this->message();
        $stale = Message::find($m->id);                  // loaded while queued
        SM::transition($m, 'sending');
        SM::transition($m, 'accepted');

        $this->assertFalse(SM::transition($stale, 'sending'), 'the DB status, not the in-memory one, decides');
    }

    public function test_status_cannot_be_mass_assigned(): void
    {
        $m = $this->message();
        $m->fill(['status' => 'delivered']);

        $this->assertSame('queued', $m->status);
    }

    public function test_invalid_initial_status_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SM::initial('delivered');
    }
}
