<?php

namespace Tests\Feature;

use App\Console\Commands\CronCommand;
use App\Domain\Monitoring\SystemStatus;
use App\Domain\WhatsApp\FakeGateway;
use App\Domain\WhatsApp\WhatsAppGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 0.2.13: wagw:cron runs the due scheduled tasks in-process (no ext-dom, no proc_open). */
class CronCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->app->instance(WhatsAppGateway::class, new FakeGateway);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_it_runs_the_runner_and_other_due_tasks_and_records_the_tick(): void
    {
        Carbon::setTestNow('2026-12-21 10:05:00'); // every minute + every five minutes are due; the dailies are not

        $this->artisan('wagw:cron')->assertSuccessful();

        $tick = SystemStatus::query()->find(CronCommand::STATUS_KEY)?->value;
        $this->assertSame(['wagw:run', 'wagw:alerts'], $tick['ran'], 'the runner goes first');
        $this->assertSame([], $tick['failed']);
        $this->assertNotNull(SystemStatus::query()->find('runner.last_success'), 'the runner really ran, so the stalled alert clears');
    }

    public function test_daily_tasks_run_at_their_minute(): void
    {
        Carbon::setTestNow('2026-12-21 03:30:00');
        $this->artisan('wagw:cron');

        $this->assertContains('wagw:prune', SystemStatus::query()->find(CronCommand::STATUS_KEY)?->value['ran']);
    }

    public function test_only_this_apps_artisan_commands_are_run(): void
    {
        $this->assertSame('wagw:run', CronCommand::artisanCommand("'/opt/alt/php84/usr/bin/php' 'artisan' wagw:run"));
        $this->assertSame('wagw:backup --media', CronCommand::artisanCommand('"C:\\php\\php.exe" "artisan" wagw:backup --media'));
        $this->assertNull(CronCommand::artisanCommand("'/usr/bin/php' 'artisan' migrate:fresh"));
        $this->assertNull(CronCommand::artisanCommand('rm -rf /'));
    }
}
