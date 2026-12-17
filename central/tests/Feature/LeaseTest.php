<?php

namespace Tests\Feature;

use App\Domain\Outbound\Lease;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\GatewayFixtures;
use Tests\TestCase;

/**
 * T-03: lease claiming. Claimers here run sequentially on SQLite; the guarantee they check (a live lease
 * is never claimed twice, a stale holder cannot write) comes from the conditional UPDATE, which InnoDB
 * also re-evaluates under the row lock. CI runs the same tests on MySQL 8.
 */
class LeaseTest extends TestCase
{
    use GatewayFixtures, RefreshDatabase;

    private function queue(int $n): void
    {
        $conv = $this->makeConversation($this->makeInstallation());
        for ($i = 0; $i < $n; $i++) {
            $this->makeOutboundMessage($conv, 'queued', priority: $i % 3 === 0 ? 1 : 5);
        }
    }

    public function test_two_claimers_never_get_the_same_row(): void
    {
        $this->queue(8);

        $a = Lease::claim('messages', ['queued', 'deferred'], 'sending', 5, extra: ['status_rank' => 1]);
        $b = Lease::claim('messages', ['queued', 'deferred'], 'sending', 5, extra: ['status_rank' => 1]);
        $c = Lease::claim('messages', ['queued', 'deferred'], 'sending', 5);

        $this->assertCount(5, $a['ids']);
        $this->assertCount(3, $b['ids']);
        $this->assertSame([], $c['ids']);
        $this->assertSame([], array_intersect($a['ids'], $b['ids']));
        $this->assertSame(8, DB::table('messages')->where('status', 'sending')->where('status_rank', 1)->count());
    }

    public function test_claims_follow_priority_then_age(): void
    {
        $this->queue(6);                                      // priorities: 1,5,5,1,5,5

        $first = Lease::claim('messages', ['queued'], 'sending', 2, orderBy: ['priority' => 'asc', 'id' => 'asc']);
        $priorities = DB::table('messages')->whereIn('id', $first['ids'])->pluck('priority')->all();

        $this->assertSame([1, 1], array_map('intval', $priorities));
    }

    public function test_rows_not_yet_due_are_skipped(): void
    {
        $this->queue(2);
        DB::table('messages')->limit(1)->update(['next_attempt_at' => now()->addMinutes(5)]);

        $this->assertCount(1, Lease::claim('messages', ['queued'], 'sending', 10)['ids']);
    }

    public function test_expired_lease_is_reclaimable_only_when_the_claimed_status_is_listed(): void
    {
        $this->queue(1);
        $first = Lease::claim('messages', ['queued'], 'sending', 1, leaseSeconds: 60);
        $this->travel(2)->minutes();

        // messages: an expired 'sending' lease is an unknown outcome, never silently reclaimed
        $this->assertSame([], Lease::claim('messages', ['queued'], 'sending', 1)['ids']);
        // idempotent work lists its claimed status and gets the row back
        $again = Lease::claim('messages', ['queued', 'sending'], 'sending', 1);
        $this->assertSame($first['ids'], $again['ids']);
        $this->assertNotSame($first['token'], $again['token']);
    }

    public function test_a_stale_holder_cannot_release_after_losing_the_lease(): void
    {
        $this->queue(1);
        $first = Lease::claim('messages', ['queued'], 'sending', 1, leaseSeconds: 60);
        $this->travel(2)->minutes();
        $second = Lease::claim('messages', ['queued', 'sending'], 'sending', 1);

        $this->assertFalse(Lease::release('messages', $first['ids'][0], $first['token'], ['attempts' => 99]));
        $this->assertTrue(Lease::release('messages', $second['ids'][0], $second['token'], ['attempts' => 1]));
        $this->assertSame(1, (int) DB::table('messages')->value('attempts'));
        $this->assertNull(DB::table('messages')->value('claim_token'));
    }
}
