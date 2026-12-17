<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Core schema, ARCHITECTURE.md §7.1 (the DDL there is the contract).
 * MySQL 8 / MariaDB 10.6 in production; tests also run on SQLite, so MySQL-only features
 * (FULLTEXT, unsigned) are applied only on MySQL/MariaDB.
 */
return new class extends Migration
{
    private function mysql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    public function up(): void
    {
        Schema::create('installations', function (Blueprint $t) {
            $t->smallIncrements('id');
            $t->char('public_id', 26)->unique();                 // ULID, sent as X-WAGW-Installation
            $t->string('name', 100);
            $t->string('whmcs_base_url', 255);
            $t->text('signing_secret_enc');                       // encrypted with APP_KEY
            $t->text('signing_secret_prev_enc')->nullable();      // valid until prev_secret_expires_at
            $t->dateTime('prev_secret_expires_at')->nullable();
            $t->text('sso_secret_enc')->nullable();               // separate SSO key (ADR-009)
            $t->text('whmcs_api_identifier_enc')->nullable();
            $t->text('whmcs_api_secret_enc')->nullable();
            $t->enum('status', ['active', 'disabled'])->default('active');
            $t->string('addon_version', 20)->nullable();
            $t->unsignedInteger('outbox_backlog')->nullable();
            $t->dateTime('last_heartbeat_at')->nullable();
            $t->dateTime('last_event_at')->nullable();
            $t->dateTime('created_at');
            $t->dateTime('updated_at');
        });

        Schema::create('whatsapp_numbers', function (Blueprint $t) {
            $t->smallIncrements('id');
            $t->string('phone_number_id', 32)->unique();          // Meta Phone Number ID
            $t->string('display_phone_number', 32);
            $t->string('waba_id', 32);
            $t->unsignedSmallInteger('installation_id')->nullable(); // NULL = shared number (ADR-007)
            $t->string('label', 100);
            $t->string('quality_rating', 16)->nullable();
            $t->enum('status', ['active', 'disabled'])->default('active');
            $t->dateTime('created_at');
            $t->dateTime('updated_at');
            $t->foreign('installation_id')->references('id')->on('installations');
        });

        Schema::create('admins', function (Blueprint $t) {
            $t->increments('id');
            $t->string('email', 190)->unique();
            $t->string('name', 120);
            $t->string('password_hash', 255)->nullable();          // NULL = SSO-only
            $t->enum('role', ['super_admin', 'agent'])->default('agent');
            $t->enum('status', ['active', 'disabled'])->default('active');
            $t->dateTime('last_login_at')->nullable();
            $t->dateTime('created_at');
            $t->dateTime('updated_at');
        });

        Schema::create('admin_installation_access', function (Blueprint $t) {
            $t->unsignedInteger('admin_id');
            $t->unsignedSmallInteger('installation_id');
            $t->primary(['admin_id', 'installation_id']);
            $t->foreign('admin_id')->references('id')->on('admins')->cascadeOnDelete();
            $t->foreign('installation_id')->references('id')->on('installations');
        });

        Schema::create('admin_whmcs_identities', function (Blueprint $t) {
            $t->unsignedSmallInteger('installation_id');
            $t->unsignedInteger('whmcs_admin_id');
            $t->unsignedInteger('admin_id');
            $t->primary(['installation_id', 'whmcs_admin_id']);
            $t->foreign('installation_id')->references('id')->on('installations');
            $t->foreign('admin_id')->references('id')->on('admins')->cascadeOnDelete();
        });

        Schema::create('used_nonces', function (Blueprint $t) {
            $t->enum('scope', ['api', 'sso']);
            $t->unsignedSmallInteger('installation_id');
            $t->string('nonce', 64);
            $t->dateTime('expires_at');
            $t->primary(['scope', 'installation_id', 'nonce']);
            $t->index('expires_at', 'ix_nonce_exp');
        });

        Schema::create('message_templates', function (Blueprint $t) {
            $t->increments('id');
            $t->string('waba_id', 32);
            $t->string('meta_template_id', 32);
            $t->string('name', 512);
            $t->string('language', 16);
            $t->enum('category', ['UTILITY', 'MARKETING', 'AUTHENTICATION']);
            $t->string('meta_status', 32);
            $t->string('quality', 32)->nullable();
            $t->enum('param_style', ['positional', 'named']);
            $t->json('components_json');
            $t->dateTime('synced_at');
            $t->unique(['waba_id', 'name', 'language'], 'uq_tpl');  // 2,240 bytes in utf8mb4: within InnoDB's 3,072 limit
        });

        Schema::create('notification_rules', function (Blueprint $t) {
            $t->increments('id');
            $t->unsignedSmallInteger('installation_id');
            $t->string('event_type', 48);
            $t->boolean('enabled')->default(false);                // every rule ships disabled
            $t->unsignedInteger('template_id')->nullable();
            $t->json('param_map');
            $t->enum('recipient_policy', ['whatsapp_field_then_phone', 'whatsapp_field_only', 'phone_only'])
                ->default('whatsapp_field_then_phone');
            $t->boolean('consent_required')->default(true);
            $t->unsignedTinyInteger('priority')->default(5);
            $t->unsignedInteger('updated_by')->nullable();
            $t->dateTime('updated_at');
            $t->unique(['installation_id', 'event_type'], 'uq_rule');
            $t->foreign('installation_id')->references('id')->on('installations');
            $t->foreign('template_id')->references('id')->on('message_templates');
        });

        Schema::create('whmcs_clients', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedSmallInteger('installation_id');
            $t->unsignedInteger('whmcs_client_id');
            $t->string('first_name', 100);
            $t->string('last_name', 100);
            $t->string('company', 190)->nullable();
            $t->string('email', 190);
            $t->char('country', 2)->nullable();
            $t->string('phone_raw', 64)->nullable();
            $t->string('phone_e164', 20)->nullable();
            $t->string('whatsapp_e164', 20)->nullable();
            $t->enum('whatsapp_consent', ['granted', 'denied', 'unknown'])->default('unknown');
            $t->dateTime('consent_updated_at')->nullable();
            $t->string('client_status', 16);
            $t->char('snapshot_hash', 40);
            $t->dateTime('synced_at');
            $t->unique(['installation_id', 'whmcs_client_id'], 'uq_client');
            $t->unique(['installation_id', 'id'], 'uq_inst_id');  // target of the composite isolation FK
            $t->index(['installation_id', 'phone_e164'], 'ix_phone');
            $t->index(['installation_id', 'whatsapp_e164'], 'ix_wa');
            $t->index(['installation_id', 'email'], 'ix_email');
            if ($this->mysql()) {
                $t->fullText(['first_name', 'last_name', 'company', 'email'], 'ft_name');
            }
            $t->foreign('installation_id')->references('id')->on('installations');
        });

        Schema::create('wa_contacts', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('wa_id', 32)->nullable()->unique();
            $t->string('bsuid', 64)->nullable()->unique();
            $t->string('profile_name', 190)->nullable();
            $t->dateTime('created_at');
            $t->dateTime('updated_at');
        });

        Schema::create('conversations', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedSmallInteger('whatsapp_number_id');
            $t->unsignedBigInteger('wa_contact_id');
            $t->unsignedSmallInteger('installation_id')->nullable(); // NULL = unmatched or both installations (ADR-007)
            $t->unsignedBigInteger('whmcs_client_ref_id')->nullable();
            $t->enum('match_status', ['matched', 'unmatched', 'ambiguous', 'manual']);
            $t->dateTime('last_inbound_at')->nullable();             // customer service window anchor
            $t->dateTime('last_message_at');
            $t->string('last_message_preview', 160)->nullable();
            $t->unsignedInteger('unread_count')->default(0);
            $t->dateTime('opted_out_at')->nullable();
            $t->dateTime('archived_at')->nullable();
            $t->dateTime('created_at');
            $t->dateTime('updated_at');
            $t->unique(['whatsapp_number_id', 'wa_contact_id'], 'uq_conv');
            $t->index(['installation_id', 'archived_at', 'last_message_at'], 'ix_inbox');
            $t->index(['installation_id', 'unread_count'], 'ix_unread');
            $t->index(['installation_id', 'updated_at'], 'ix_poll');  // dashboard poll cursor (§9.4)
            $t->index('match_status', 'ix_match');
            $t->foreign('whatsapp_number_id')->references('id')->on('whatsapp_numbers');
            $t->foreign('wa_contact_id')->references('id')->on('wa_contacts');
            $t->foreign('installation_id')->references('id')->on('installations');
            // Isolation at DB level: a linked client must belong to the conversation's installation.
            $t->foreign(['installation_id', 'whmcs_client_ref_id'], 'fk_conv_client_same_inst')
                ->references(['installation_id', 'id'])->on('whmcs_clients');
        });

        Schema::create('whmcs_events', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedSmallInteger('installation_id');
            $t->string('event_key', 191);
            $t->string('event_type', 48);
            $t->unsignedTinyInteger('schema_version');
            $t->dateTime('occurred_at');
            $t->json('payload');
            $t->enum('status', ['received', 'processing', 'processed', 'ignored', 'failed', 'dead'])->default('received');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->dateTime('next_attempt_at');
            $t->char('claim_token', 26)->nullable();
            $t->dateTime('claimed_until')->nullable();
            $t->string('last_error', 255)->nullable();
            $t->dateTime('received_at');
            $t->dateTime('processed_at')->nullable();
            $t->unique(['installation_id', 'event_key'], 'uq_event');
            $t->index(['status', 'next_attempt_at'], 'ix_event_work');
            $t->index('claim_token', 'ix_event_claim');
            $t->foreign('installation_id')->references('id')->on('installations');
        });

        Schema::create('messages', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->char('uuid', 36)->unique();                        // sent as biz_opaque_callback_data
            $t->unsignedBigInteger('conversation_id');
            $t->unsignedSmallInteger('installation_id')->nullable();
            $t->enum('direction', ['in', 'out']);
            $t->enum('kind', ['notification', 'reply', 'inbound']);
            $t->enum('type', ['text', 'template', 'image', 'document', 'audio', 'video', 'sticker',
                'location', 'interactive', 'reaction', 'unsupported']);
            $t->text('body')->nullable();
            $t->unsignedInteger('template_id')->nullable();
            $t->json('template_params')->nullable();
            $t->string('wamid', 128)->nullable()->unique();
            $t->enum('status', ['queued', 'deferred', 'sending', 'unknown', 'accepted', 'delivered', 'read',
                'failed', 'skipped', 'received']);
            $t->unsignedTinyInteger('status_rank');
            $t->string('skip_reason', 64)->nullable();
            $t->unsignedTinyInteger('priority')->default(5);
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->dateTime('next_attempt_at')->nullable();
            $t->char('claim_token', 26)->nullable();
            $t->dateTime('claimed_until')->nullable();
            $t->unsignedBigInteger('whmcs_event_id')->nullable();
            $t->unsignedInteger('rule_id')->nullable();
            $t->unsignedInteger('sent_by_admin_id')->nullable();
            $t->integer('error_code')->nullable();
            $t->string('error_title', 255)->nullable();
            $t->dateTime('created_at');
            $t->dateTime('updated_at');
            $t->dateTime('accepted_at')->nullable();
            $t->dateTime('delivered_at')->nullable();
            $t->dateTime('read_at')->nullable();
            $t->dateTime('failed_at')->nullable();
            $t->unique(['whmcs_event_id', 'rule_id'], 'uq_event_rule');   // one notification per event per rule
            $t->index(['status', 'next_attempt_at', 'priority'], 'ix_queue');
            $t->index(['conversation_id', 'id'], 'ix_thread');
            $t->index(['installation_id', 'created_at'], 'ix_inst_created');
            $t->index('claim_token', 'ix_msg_claim');
            if ($this->mysql()) {
                $t->fullText('body', 'ft_body');
            }
            $t->foreign('conversation_id')->references('id')->on('conversations');
            $t->foreign('installation_id')->references('id')->on('installations');
            $t->foreign('whmcs_event_id')->references('id')->on('whmcs_events');
            $t->foreign('rule_id')->references('id')->on('notification_rules');
            $t->foreign('template_id')->references('id')->on('message_templates');
            $t->foreign('sent_by_admin_id')->references('id')->on('admins');
        });

        Schema::create('message_status_events', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('message_id')->nullable();
            $t->string('wamid', 128);
            $t->string('status', 16);
            $t->dateTime('occurred_at');
            $t->integer('error_code')->nullable();
            $t->string('pricing_category', 32)->nullable();
            $t->boolean('billable')->nullable();
            $t->unsignedBigInteger('webhook_event_id');
            $t->unique(['wamid', 'status'], 'uq_status');
            $t->index('message_id', 'ix_status_msg');
        });

        Schema::create('media', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('message_id');
            $t->string('meta_media_id', 64);
            $t->string('mime_type', 100)->nullable();
            $t->unsignedBigInteger('file_size')->nullable();
            $t->char('sha256', 64)->nullable();
            $t->string('storage_path', 255)->nullable();           // relative to storage/app/media, never public
            $t->enum('status', ['pending', 'stored', 'too_large', 'failed', 'expired'])->default('pending');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->dateTime('created_at');
            $t->dateTime('updated_at');
            $t->unique(['message_id', 'meta_media_id'], 'uq_media');
            $t->index('status', 'ix_media_work');
            $t->foreign('message_id')->references('id')->on('messages');
        });

        Schema::create('webhook_events', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->char('payload_sha256', 64)->unique();              // exact-duplicate deliveries collapse here
            $t->string('phone_number_id', 32)->nullable();
            $t->json('payload');
            $t->enum('status', ['received', 'processing', 'processed', 'failed', 'dead'])->default('received');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->dateTime('next_attempt_at');
            $t->char('claim_token', 26)->nullable();
            $t->dateTime('claimed_until')->nullable();
            $t->string('last_error', 255)->nullable();
            $t->dateTime('received_at');
            $t->dateTime('processed_at')->nullable();
            $t->index(['status', 'next_attempt_at'], 'ix_webhook_work');
            $t->index('claim_token', 'ix_webhook_claim');
        });

        Schema::create('audit_logs', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedInteger('admin_id')->nullable();
            $t->unsignedSmallInteger('installation_id')->nullable();
            $t->string('action', 64);
            $t->string('subject_type', 48)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->json('meta')->nullable();                          // never message bodies or secrets
            $t->string('ip', 45)->nullable();                      // text form (portable); VARBINARY(16) in §7.1 is an optimisation
            $t->dateTime('created_at');
            $t->index(['installation_id', 'created_at'], 'ix_audit');
        });

        Schema::create('system_status', function (Blueprint $t) {
            $t->string('key', 64)->primary();
            $t->json('value');
            $t->dateTime('updated_at');
        });
    }

    public function down(): void
    {
        foreach (['system_status', 'audit_logs', 'webhook_events', 'media', 'message_status_events', 'messages',
            'whmcs_events', 'conversations', 'wa_contacts', 'whmcs_clients', 'notification_rules',
            'message_templates', 'used_nonces', 'admin_whmcs_identities', 'admin_installation_access',
            'admins', 'whatsapp_numbers', 'installations'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
