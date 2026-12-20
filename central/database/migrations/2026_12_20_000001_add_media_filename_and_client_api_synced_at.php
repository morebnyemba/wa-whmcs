<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 0.2.7 (additive, reversible):
 * - media.filename: the document name the sender gave (cleaned), shown in the inbox and used as the
 *   download name. NULL for images, audio and video, and for rows stored before 0.2.7.
 * - whmcs_clients.api_synced_at: when "Sync now" last refreshed the row from the WHMCS External API.
 *   Kept apart from synced_at, which orders addon pushes (an API read must never make a later-delivered
 *   consent change look stale).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $t) {
            $t->string('filename', 190)->nullable()->after('mime_type');
        });
        Schema::table('whmcs_clients', function (Blueprint $t) {
            $t->dateTime('api_synced_at')->nullable()->after('synced_at');
        });
    }

    public function down(): void
    {
        Schema::table('whmcs_clients', function (Blueprint $t) {
            $t->dropColumn('api_synced_at');
        });
        Schema::table('media', function (Blueprint $t) {
            $t->dropColumn('filename');
        });
    }
};
