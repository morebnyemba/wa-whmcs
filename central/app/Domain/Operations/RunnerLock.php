<?php

namespace App\Domain\Operations;

use App\Console\Commands\RunCommand;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Takes the same global lock as `wagw:run` (GET_LOCK on MySQL/MariaDB, a cache lock elsewhere), so an
 * operator command such as `wagw:replay` never races the runner.
 */
final class RunnerLock
{
    private ?Lock $cacheLock = null;

    private bool $held = false;

    public function acquire(int $seconds = 600): bool
    {
        if ($this->mysql()) {
            $this->held = (int) (DB::selectOne('SELECT GET_LOCK(?, 0) AS l', [RunCommand::LOCK_NAME])->l ?? 0) === 1;

            return $this->held;
        }

        $this->cacheLock = Cache::lock(RunCommand::LOCK_NAME, $seconds);
        $this->held = $this->cacheLock->get();

        return $this->held;
    }

    public function release(): void
    {
        if (! $this->held) {
            return;
        }
        $this->held = false;
        if ($this->cacheLock !== null) {
            $this->cacheLock->release();
            $this->cacheLock = null;

            return;
        }
        DB::selectOne('SELECT RELEASE_LOCK(?) AS r', [RunCommand::LOCK_NAME]);
    }

    private function mysql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
}
