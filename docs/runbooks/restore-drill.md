# Runbook: backups, restore drill and post-restore replay

Source: ARCHITECTURE.md §10.6 (backup and disaster recovery) and §7.6 (retention). Commands are implemented in
`central/app/Console/Commands/{BackupCommand,PruneCommand,ReplayCommand}.php` (T-22).

## What runs automatically

| When | Command | What it does |
|---|---|---|
| Daily 02:30 | `php artisan wagw:backup` | Dumps the central DB (`mysqldump --single-transaction`), gzips and encrypts it to `storage/backups/wagw-db-YYYYMMDD-HHMMSS.sql.gz.enc`, keeps 7 daily + 4 weekly copies, then copies it off-site. |
| Sunday 04:00 | `php artisan wagw:backup --media` | Archives media files changed since the previous media backup (incremental) to `wagw-media-YYYYMMDD-HHMMSS.tar.gz.enc`, keeps the newest 8 locally, copies off-site. |
| Daily 03:30 | `php artisan wagw:prune` | Retention per §7.6, in batches of 1,000 with 50 ms pauses. |

Status rows (system_status): `backup.last_success`, `backup.last_error`, `backup.media_last_success`,
`prune.last_run`, `replay.last_run`. `backup.last_success.offsite` is `copied`, `not_configured` or `failed`;
the command exits 1 when the off-site copy fails (the local copy is kept).

## Configuration (.env, outside the docroot)

- `WAGW_BACKUP_PASSPHRASE` (required, at least 16 characters). Store a copy in the owner's password manager:
  **without it no backup can be restored.**
- `WAGW_OFFSITE_DRIVER` = `none` (default while Q-5 is open) or `disk`; with `disk`, `WAGW_OFFSITE_TARGET` names a
  disk in `config/filesystems.php`. An SFTP or S3 disk needs its Flysystem adapter package and explicit timeouts
  once Q-5 picks the target.
- Optional: `WAGW_BACKUP_PATH`, `WAGW_BACKUP_KEEP_DAILY`, `WAGW_BACKUP_KEEP_WEEKLY`, `WAGW_BACKUP_KEEP_MEDIA`,
  `WAGW_MYSQLDUMP_BINARY`, `WAGW_BACKUP_DUMP_TIMEOUT`, `WAGW_RETAIN_*_DAYS`, `WAGW_PRUNE_BATCH_SIZE`, `WAGW_PRUNE_SLEEP_MS`.

## File format and decryption

Files use the format of `openssl enc -aes-256-cbc -pbkdf2 -iter 10000 -md sha256` over gzip data. Either:

```bash
# With the app available:
php artisan wagw:backup --decrypt=storage/backups/wagw-db-20261216-023000.sql.gz.enc --output=/tmp/restore.sql

# With only openssl and gunzip (any host):
export WAGW_BACKUP_PASSPHRASE='...'
openssl enc -d -aes-256-cbc -pbkdf2 -iter 10000 -md sha256 -pass env:WAGW_BACKUP_PASSPHRASE \
  -in wagw-db-20261216-023000.sql.gz.enc | gunzip > /tmp/restore.sql
```

Media archives decrypt the same way to a `.tar` (`tar -xf`). The decrypted files are **not encrypted**: delete
them as soon as the restore is done.

## Quarterly restore drill (on staging; target RTO 4 h)

Record the start time.

1. Copy the latest `wagw-db-*.sql.gz.enc` from the off-site target (or the production host while Q-5 is open)
   to staging and decrypt it (see above).
2. Restore it into the staging DB: `mysql --defaults-extra-file=~/.my.staging.cnf wagw_staging < /tmp/restore.sql`.
3. Point staging at it (staging `.env` `DB_*`), then `php artisan config:cache`.
4. Run `php artisan wagw:doctor`; every check must pass (Meta checks may be skipped on staging).
5. Open five conversations in the dashboard and check messages and statuses render.
6. Delete `/tmp/restore.sql`. Record the time taken and any problems in the ops log.

## Disaster: WHMCS-1 account lost

1. Restore WHMCS-1 per the host's plan.
2. Redeploy central from CI, **leave the cron entry for `schedule:run` disabled**, restore the latest dump as above.
3. Point the Meta webhook at the same URL. Webhooks are stored by the HTTP intake without the runner.
4. The addons drain their outboxes automatically; Meta redelivers webhooks. Wait for them (at least 30 minutes).
5. Run `php artisan wagw:replay --from="DUMP_TIME" --dry-run`, check the numbers, then run it without `--dry-run`.
   DUMP_TIME is the timestamp in the dump file name (app timezone). Replay:
   - resolves restored unsent messages (queued/deferred/sending/unknown) to `accepted` when a Meta status webhook
     received since DUMP_TIME carries their uuid as `biz_opaque_callback_data` (sent/delivered/read; `failed` is not
     proof), so they are not sent again;
   - skips WHMCS events since DUMP_TIME whose messages are accepted, and re-opens failed/dead events without
     an accepted message so the runner plans them again.
   It refuses to run while `wagw:run` holds the runner lock.
6. Re-enable the cron entry. Some duplicate sends remain possible (accepted risk R-3).
