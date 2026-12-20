<?php

/*
| WhatsApp gateway settings (ARCHITECTURE.md §10.4). Secrets come only from .env (outside the docroot)
| or from encrypted DB columns; never hard-code them here.
*/

return [

    'meta' => [
        'graph_base_url' => 'https://graph.facebook.com',
        'graph_version' => env('WAGW_META_GRAPH_VERSION', 'v27.0'),
        'access_token' => env('WAGW_META_ACCESS_TOKEN'),
        'app_secret' => env('WAGW_META_APP_SECRET'),
        'verify_token' => env('WAGW_META_VERIFY_TOKEN'),
        'waba_id' => env('WAGW_META_WABA_ID'),
        'app_id' => env('WAGW_META_APP_ID'), // ADR-015: template PDF headers need a Resumable Upload handle
        'messaging_limit' => (int) env('WAGW_META_MESSAGING_LIMIT', 250),
        // T-11: cloud | fake (FakeGateway, for local development and staging dry-runs)
        'driver' => env('WAGW_META_DRIVER', 'cloud'),
        // Seconds (§9.2): connect timeout vs total operation timeout; media upload/download use "media".
        'timeouts' => [
            'connect' => (int) env('WAGW_META_CONNECT_TIMEOUT', 5),
            'send' => (int) env('WAGW_META_TIMEOUT', 20),
            'media' => (int) env('WAGW_META_MEDIA_TIMEOUT', 60),
        ],
    ],

    // T-12 (ADR-012, Q-3 open): rules may only drop the consent requirement when this is turned on.
    'notifications' => [
        'allow_consent_not_required' => (bool) env('WAGW_ALLOW_CONSENT_NOT_REQUIRED', false),
    ],

    // T-19 (§8.3, ADR-008): WHMCS External API reads. Credentials are per installation (encrypted columns).
    'whmcs' => [
        'connect_timeout' => (int) env('WAGW_WHMCS_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('WAGW_WHMCS_TIMEOUT', 10),
        // WHMCS admin folder name, for the "Open profile in WHMCS" link (WHMCS lets you rename it).
        'admin_path' => env('WAGW_WHMCS_ADMIN_PATH', 'admin'),
    ],

    'runner' => [
        'budget_seconds' => (int) env('WAGW_RUNNER_BUDGET_SECONDS', 45),
    ],

    'dashboard' => [
        'poll_interval_ms' => (int) env('WAGW_POLL_INTERVAL_MS', 10000),
        // T-17 (ADR-010): slower polling while the tab is hidden; polling pauses after this much idle time.
        'poll_hidden_interval_ms' => (int) env('WAGW_POLL_HIDDEN_INTERVAL_MS', 60000),
        'poll_idle_pause_ms' => (int) env('WAGW_POLL_IDLE_PAUSE_MS', 1800000),
    ],

    'media' => [
        'max_bytes' => (int) env('WAGW_MEDIA_MAX_BYTES', 26214400),
        // Received media (T-15) and its backups (T-22). Must be outside public/.
        'path' => env('WAGW_MEDIA_PATH') ?: storage_path('app/media'),
    ],

    // ADR-015: invoice PDFs pushed by the addon, attached to invoice notifications. Kept keep_days (personal data).
    'documents' => [
        'max_bytes' => (int) env('WAGW_DOCUMENT_MAX_BYTES', 3145728),
        'keep_days' => (int) env('WAGW_DOCUMENT_KEEP_DAYS', 35),
        // How long a notification waits for its invoice PDF before it falls back to the text template.
        'wait_minutes' => (int) env('WAGW_DOCUMENT_WAIT_MINUTES', 10),
    ],

    // T-18 (FR-14 "Later"): admins may send JPEG/PNG images and PDF documents only when this is on.
    'replies' => [
        'media_enabled' => (bool) env('WAGW_REPLY_MEDIA_ENABLED', false),
    ],

    'alerts' => [
        'email' => env('WAGW_ALERT_EMAIL'),
    ],

    'backup' => [
        'passphrase' => env('WAGW_BACKUP_PASSPHRASE'),
        // T-22 (§10.6): local copies live outside the docroot (shared/storage/backups after deploy).
        'path' => env('WAGW_BACKUP_PATH', storage_path('backups')),
        'keep_daily' => (int) env('WAGW_BACKUP_KEEP_DAILY', 7),
        'keep_weekly' => (int) env('WAGW_BACKUP_KEEP_WEEKLY', 4),
        'keep_media' => (int) env('WAGW_BACKUP_KEEP_MEDIA', 8),
        'mysqldump_binary' => env('WAGW_MYSQLDUMP_BINARY', 'mysqldump'),
        'dump_timeout' => (int) env('WAGW_BACKUP_DUMP_TIMEOUT', 1800),
        // Off-site target is still an open decision (Q-5): none | disk (target = a filesystems.php disk name).
        // An sftp or s3 disk needs its Flysystem adapter package once Q-5 is decided.
        'offsite' => [
            'driver' => env('WAGW_OFFSITE_DRIVER', 'none'),
            'target' => env('WAGW_OFFSITE_TARGET'),
            'credential' => env('WAGW_OFFSITE_CREDENTIAL'),
        ],
    ],

    // T-22 (§7.6): wagw:prune retention, in days; deletes in batches with a pause between them.
    'retention' => [
        'webhook_events_days' => (int) env('WAGW_RETAIN_WEBHOOK_EVENTS_DAYS', 30),
        'whmcs_event_payload_days' => (int) env('WAGW_RETAIN_EVENT_PAYLOAD_DAYS', 90),
        'media_days' => (int) env('WAGW_RETAIN_MEDIA_DAYS', 365),
        'messages_days' => (int) env('WAGW_RETAIN_MESSAGES_DAYS', 1095),   // [ASSUMPTION] 3 years
        'audit_logs_days' => (int) env('WAGW_RETAIN_AUDIT_LOGS_DAYS', 730),
        'batch_size' => (int) env('WAGW_PRUNE_BATCH_SIZE', 1000),
        'sleep_ms' => (int) env('WAGW_PRUNE_SLEEP_MS', 50),
    ],

];
