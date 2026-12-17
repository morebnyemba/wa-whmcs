<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * No demo data. Create the first super admin with `php artisan wagw:admin:create` (T-04).
     */
    public function run(): void
    {
        $this->call(NotificationRuleSeeder::class); // T-12: default rules per installation, all disabled
    }
}
