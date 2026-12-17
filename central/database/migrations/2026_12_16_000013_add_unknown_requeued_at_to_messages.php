<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| T-13 (ADR-006): the unknown-outcome protocol requeues a message at most ONCE. This nullable column records
| that the single requeue has been used, so a second unknown outcome ends in `failed` instead of another send.
| Additive and reversible (§14).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $t) {
            $t->dateTime('unknown_requeued_at')->nullable()->after('failed_at');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $t) {
            $t->dropColumn('unknown_requeued_at');
        });
    }
};
