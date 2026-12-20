<?php

namespace App\Console\Commands;

use App\Domain\Monitoring\SystemStatus;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * wagw:cron (0.2.13): the cron entry point. Runs the tasks of routes/console.php that are due this minute,
 * like `schedule:run`, but built for shared hosting:
 *
 * - each task runs in this PHP process (Artisan::call), so no subprocess: PHP's proc_open, which Symfony
 *   Process needs and some hosts disable, is never used;
 * - output is plain text: `schedule:run` prints through termwind, which needs ext-dom, and crashed on hosts
 *   whose command-line PHP lacks it ("Class DOMDocument not found"), so the runner never ran;
 * - withoutOverlapping() is honoured with the scheduler's own mutex, and a failing task never stops the rest.
 *
 * Cron line: * * * * * php /path/to/current/artisan wagw:cron >> storage/logs/cron.log 2>&1
 */
class CronCommand extends Command
{
    public const STATUS_KEY = 'cron.last_tick';

    protected $signature = 'wagw:cron';

    protected $description = 'Run the scheduled gateway tasks that are due (cron entry point; no subprocesses, no ext-dom)';

    public function handle(Schedule $schedule): int
    {
        $ran = [];
        $failed = [];
        $events = array_filter($schedule->events(), fn (Event $e) => $e->isDue($this->laravel) && $e->filtersPass($this->laravel));
        // The runner first, so a long daily task never delays notifications.
        usort($events, fn (Event $a, Event $b) => (int) ! str_contains((string) $a->command, 'wagw:run') <=> (int) ! str_contains((string) $b->command, 'wagw:run'));

        foreach ($events as $event) {
            $command = self::artisanCommand((string) $event->command);
            if ($command === null) {
                continue; // closures and shell commands are not used by this app
            }
            if ($event->withoutOverlapping && ! $event->mutex->create($event)) {
                $this->line(now()->format('Y-m-d H:i:s').' skip '.$command.' (still running)');

                continue;
            }
            try {
                $output = new BufferedOutput;
                $code = Artisan::call($command, [], $output);
                $ran[] = $command;
                if ($code !== 0) {
                    $failed[] = $command;
                    $this->line(now()->format('Y-m-d H:i:s').' '.$command.' exit '.$code.': '.self::firstLine($output->fetch()));
                }
            } catch (Throwable $e) {
                $failed[] = $command;
                $this->line(now()->format('Y-m-d H:i:s').' '.$command.' failed: '.class_basename($e).': '.self::firstLine($e->getMessage()));
                Log::error('wagw.cron.task_failed', ['command' => $command, 'error' => class_basename($e)]);
            } finally {
                if ($event->withoutOverlapping) {
                    $event->mutex->forget($event);
                }
            }
        }

        SystemStatus::put(self::STATUS_KEY, ['at' => now()->toIso8601String(), 'ran' => $ran, 'failed' => $failed]);

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }

    /** "'/usr/bin/php' 'artisan' wagw:run" (or Windows "...") -> "wagw:run"; null for anything that is not an artisan command. */
    public static function artisanCommand(string $shell): ?string
    {
        if (! preg_match('/(?:^|\s)[\'"]?artisan[\'"]?\s+(.+)$/', $shell, $m)) {
            return null;
        }
        $command = trim($m[1]);

        return preg_match('/^wagw:[a-z0-9:-]+( --?[a-z0-9-]+(=[^\\s]*)?)*$/i', $command) === 1 ? $command : null;
    }

    private static function firstLine(string $text): string
    {
        return mb_substr(trim(strtok(trim($text), "\n") ?: ''), 0, 200);
    }
}
