<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| ADR-013: settings edited in the dashboard (Meta credentials first). Values are encrypted with APP_KEY by
| App\Domain\Settings\MetaSettings; the table never holds a plain secret. Additive and reversible (§14).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_settings', function (Blueprint $t) {
            $t->string('key', 64)->primary();
            $t->text('value');
            $t->unsignedInteger('updated_by_admin_id')->nullable();
            $t->dateTime('updated_at');
            $t->foreign('updated_by_admin_id', 'fk_app_settings_admin')->references('id')->on('admins')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_settings');
    }
};
