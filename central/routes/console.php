<?php

use Illuminate\Support\Facades\Schedule;

/*
| Scheduler (ARCHITECTURE.md §10.1, ADR-003). cPanel cron calls `php artisan wagw:cron` every minute (0.2.13; it runs
| these same tasks in-process, without ext-dom or proc_open; `schedule:run` still works where both exist).
| Commands are registered by the tasks that create them; keep these exact definitions:
|
|   T-13: Schedule::command('wagw:run')->everyMinute()->withoutOverlapping(5);
|   T-11: Schedule::command('wagw:sync-templates')->dailyAt('03:00')->withoutOverlapping();
|   T-22: Schedule::command('wagw:prune')->dailyAt('03:30')->withoutOverlapping();
|   T-22: Schedule::command('wagw:backup')->dailyAt('02:30')->withoutOverlapping();
|   T-21: Schedule::command('wagw:alerts')->everyFiveMinutes()->withoutOverlapping();
|
| Never schedule queue:work or anything long-running (§14).
*/

Schedule::command('wagw:sync-templates')->dailyAt('03:00')->withoutOverlapping();
Schedule::command('wagw:run')->everyMinute()->withoutOverlapping(5);
Schedule::command('wagw:backup')->dailyAt('02:30')->withoutOverlapping();
Schedule::command('wagw:prune')->dailyAt('03:30')->withoutOverlapping();
Schedule::command('wagw:backup --media')->weeklyOn(0, '04:00')->withoutOverlapping();
Schedule::command('wagw:alerts')->everyFiveMinutes()->withoutOverlapping();
