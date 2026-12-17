<?php

namespace Database\Seeders;

use App\Domain\Notifications\NotificationRule;
use Illuminate\Database\Seeder;

/** T-12 (FR-4): the default notification rules for every installation, all disabled. Idempotent. */
class NotificationRuleSeeder extends Seeder
{
    public function run(): void
    {
        NotificationRule::seedDefaultsForAll();
    }
}
