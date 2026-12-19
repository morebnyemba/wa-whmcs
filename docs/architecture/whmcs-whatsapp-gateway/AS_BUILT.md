# As built: deltas from ARCHITECTURE.md (T-01 to T-23)

Recorded 2026-12-17 after all 23 tasks were built and reviewed. ARCHITECTURE.md stays the design of record; this file lists where the code adds detail to it or differs from it, grouped by the section it amends. Where an item changes a decision, it is also raised in ARCHITECTURE.md §17 as an open question.

## §5.4 / §5.7 Modules and files added beyond the file plan
- **central.auth**: `app/Domain/Admin/AdminAccounts.php` (create/update service shared by the settings controller and `wagw:admin:create`), `app/Http/Middleware/LogoutDisabledAdmins.php` (ends a disabled admin's open session), `app/Domain/Admin/SsoRejected.php`, `resources/views/auth/sso-failed.blade.php`, `public/assets/auth.css` (the CSP forbids inline styles).
- **WhatsApp adapter**: `app/Domain/WhatsApp/{SendResult, MetaError, GatewayException}.php`, `app/Console/Commands/SyncTemplatesCommand.php`, `tests/Support/MetaFixtures.php`, `tests/Fixtures/meta/`.
- **Webhooks**: `app/Domain/Webhooks/WebhookIntake.php` (persist + dedupe), `InlineAfterAck.php` (finish-request detection; calls `WebhookProcessor::process` only for rows still `received`), `StatusNotReadyException.php` (a status for a message still `sending` makes the delivery retry).
- **Notifications**: `app/Domain/Templates/MissingParameterException.php`, `database/seeders/NotificationRuleSeeder.php`.
- **Outbound**: backoff lives in `OutboundSender::backoffSeconds()`; there is no separate `Backoff` class.
- **Contacts**: `app/Domain/Integrations/WhmcsApiException.php`.
- **Inbox**: `app/Domain/Conversations/Inbox.php` (service behind Inbox, Poll and Conversation controllers), `public/assets/app.css`.
- **Customer panel**: `app/Domain/Integrations/CustomerPanel.php`, `resources/views/customer.blade.php`, `resources/views/partials/customer-panel.blade.php`, `public/assets/customer-panel.{js,css}`, `docs/runbooks/whmcs-api-role.md`.
- **Monitoring**: `app/Console/Commands/AlertsCommand.php` (`wagw:alerts`, every 5 min, separate from `wagw:run` so "runner stalled" can still fire), `app/Domain/Monitoring/NotificationHistory.php`, `resources/views/partials/alerts.blade.php`.
- **Addon**: `autoload.php`, `lib/Config.php`, `lib/Dispatch/Response.php`, `lib/Admin/AdminPage.php`, `tests/Support/WhmcsTestCase.php` and tests for each. `templates/admin.tpl` is a PHP template, not Smarty. Addon settings are validated by `Config::errors()` on the admin page and in the dispatcher (WHMCS has no settings-validation hook).
- **Dependency**: `giggsey/libphonenumber-for-php ^9.0` (pulls in `giggsey/locale`), as allowed by the guardrails.

## §7 Data model
- The stock `users` and `password_reset_tokens` tables are removed; `sessions.user_id` (unsigned int) holds `admins.id`. No self-service password reset in the MVP; a super admin sets passwords.
- `messages.unknown_requeued_at DATETIME NULL` marks that ADR-006's single requeue has been used.
- Addon table `mod_wagw_state(name VARCHAR(64) PK, value VARCHAR(255), updated_at DATETIME)`, created lazily: dispatcher lease (non-MySQL fallback), backfill cursor/status, last run, cron and prune times. `wagw_deactivate` keeps the outbox, log and state tables.
- `whmcs_clients.synced_at` = `occurred_at` of the last applied snapshot (capped at receive time if in the future); older snapshots are ignored as stale. No `whatsapp_raw` column: an invalid WhatsApp custom field is stored only as `whatsapp_e164 NULL`.
- Skips for `no_recipient` and `invalid_number` have no `messages` row (`conversation_id` is NOT NULL); they are recorded on `whmcs_events.last_error` as `skipped: <reason>` and do not appear in /notifications. A disabled or missing rule marks the event `ignored` and writes no message.
- `system_status` keys in use: `outbound.paused_until`, `meta.token_error`, `meta.messaging_limit`, `meta.messaging_limit_hit`, `meta.last_ok`, `runner.last_success`, `runner.last_error`, `templates.last_alert`.
- Audit actions added: `installation_created`, `installation_updated`, `rule_changed`, `contact_linked` (meta: client ids, source `directory|whmcs_api`, previous link), `contact_unlinked`, `conversation_archived`, `conversation_unarchived`, `sso_failed` (with a reason code). `login_failed`/`login_locked` store the typed email masked.
- Retention safety (§7.6): only `processed`/`dead` webhook events are pruned; payloads are stripped only from `processed`/`ignored`/`dead` events; messages in `queued`/`deferred`/`sending`/`unknown` are never deleted; deleting a message also removes its media rows/files and status events.

## §7.2 Status machine
- `sending -> unknown` also happens when the runner sweeps an expired send lease.
- `sending -> deferred` also covers an unsent hand-back (budget, pause, lease about to expire), a guard deferral and an auth pause; these do not count as attempts.
- Planner evaluation order: template approved, recipient, opted out, no consent, missing parameter.
- **ADR-006 amendment, accepted 2026-12-17 (Q-10)**: after the single requeue, a second timeout goes to `unknown` again and becomes `failed` only after another 15-min callback window, because `failed -> accepted` is forbidden and a late callback would otherwise be lost. Sends are still capped at 2.

## §8.1 Routes and API details
- Route names: `login`, `login.attempt`, `logout`, `inbox`, `dashboard.poll`, `media.show`, `settings.admins`, `settings.admins.store`, `notifications`, `notifications.retry`. Gate `manage-settings` guards every super-admin-only `/settings` route. `/` redirects to the inbox.
- Settings: `POST /settings/installations` (create; shows the secrets once), `POST /settings/installations/{id}` (update name, URL, status, WHMCS API credentials). `POST /settings/templates/{id}` "save param map" writes `notification_rules.param_map` for the given `rule_id`.
- HMAC: the signed path is the request path from the app root with a leading slash and no query string; the nonce is lowercase hex. Extra errors: `payload_too_large` 413; `installation_disabled` 403, only to correctly signed requests; `stale_timestamp` carries `error.server_time`.
- `/api/v1/events`: 422 `validation_failed` (events missing, empty or not a list); 413 `batch_too_large` with `error.max_batch`; 503 `ingest_failed` with Retry-After (committed events come back as duplicates on retry).
- `/api/v1/stats` adds `shared_unread_conversations`; `unread_*` includes shared-number threads that involve the installation; `unmatched_*` counts only `match_status='unmatched'`.
- `/webhooks/meta`: 403 on handshake mismatch; 401 on bad/missing signature or missing app secret; 413 over 1 MB; 400 for a signed non-JSON body; 200 `{ok:true}` otherwise, duplicates included. Runs without the web middleware group, throttled at 3000/min.
- `GET /dashboard/poll?since=&conversation=&after=`; `POST /conversations/{id}/state` with `state=read|unread|archive|unarchive`.
- `POST /conversations/{id}/link` body: `{client_id}` | `{installation_id, whmcs_client_id}` | `{action:'unlink'}`. On a dedicated number only clients of that number's installation can be linked (422 otherwise). Unlink returns the thread to automatic matching. `GET /clients/search` returns `{results, fallback, unavailable}`; an invisible `installation_id` gives empty results, while `/inbox` and `/notifications` filters on an invisible installation return 403.
- `POST /conversations/{id}/messages`: multipart `type=media` (file, caption) behind `wagw.replies.media_enabled`; errors `template_not_supported`, `media_disabled`, `invalid_media`, `send_failed`, 502 `media_upload_failed`.
- `POST /notifications/{id}/retry` on a `deferred` row only brings `next_attempt_at` forward; a `failed` row also needs a non-opted-out conversation and an APPROVED template.

## §8.2 Event envelope
- Each subject section's `id` is required (`invoice.id`, `service.id`, `domain.id`, `ticket.id`, `payment.invoice_id`); `event_key` must start with `{event_type}:`; unknown fields inside subject and money sections are dropped, not rejected; `invoice.paid` may carry `payment`, `payment.failed` may carry `invoice`; `occurred_at` must fall in UTC years 1970 to 9998; event-key dates are UTC.
- `EmailPreSend` merge fields are not read; data comes from WHMCS tables by `relid`.
- The addon logs every `InvoicePaymentReminder` `type` it sees (`mod_wagw_log`), to settle the `[VERIFY]` on staging.

## §8.3 / §8.4 Integrations and errors
- WHMCS External API: `{whmcs_base_url}/includes/api.php`, POST `identifier`, `secret`, `action`, `responsetype=json`; the read-only commands are listed in `docs/runbooks/whmcs-api-role.md`.
- `ErrorClassifier` code lists (codes still `[VERIFY]`): auth 0, 3, 10, 190, 368, 131031, 131042 and 200 to 299; retryable 1, 2, 4, 80007, 130429, 131000, 131016, 131056, 131057, 133004; messaging limit 131048; terminal 100, 131008, 131009, 131021, 131026, 131047, 131049, 131051, 131053, 132000, 132001, 132005, 132007, 132012, 132015, 132016, 133010; unlisted codes: terminal on 4xx, retryable on 5xx/429.
- ADR-006 timeout classification uses Guzzle exception types (connect exceptions = before write), since both timeouts share cURL errno 28. A body timeout after an error status is classified from that status; after a 2xx it is an unknown outcome.
- STOP keywords (whole-message match): STOP, STOP ALL, STOPALL, UNSUBSCRIBE, OPT OUT, OPTOUT, OPT-OUT. No automatic re-opt-in keyword while Q-3 is open. Meta `system` notices (e.g. a changed number) do not open the customer service window.

## §9 Cross-cutting
- Login throttle: 5/min per IP+email, then a 15-min lock after 10 failures per email across IPs; every attempt is audited. Unknown or SSO-only emails still run a dummy hash check. argon2id at 64 MB is spent per hash (login attempt or password change), not per request.
- Shared-number threads (`installation_id NULL`): involved installations = installations of WHMCS clients whose phone or WhatsApp number equals `+wa_id`, plus installations of the thread's messages. Lists for limited agents never include them (`scopeVisible` is conservative); `view()` applies the exact rule. Inside any visible thread, messages carrying an installation the admin cannot see are hidden (Q-11): `ConversationPolicy::scopeVisibleMessages()` filters the thread, poll and body search; `/media/{id}` returns 404 for them; the list preview reads "Message for another installation" when the latest message is hidden. Unmatched threads: super admins and agents granted every installation (Q-13).
- Alerts: "webhook silence" counts only sends accepted between 2 h and 10 min ago. "Outbox backlog" is inferred as backlog > 0 with no event from that installation for 1 h (the heartbeat has no oldest-pending age). Banner alerts show agents global counts without row data.
- AfterCronJob fallback defers to the dedicated cron if it ran in the last 120 s; prune runs at most hourly. `cron/dispatch.php` honours `WAGW_WHMCS_ROOT`, prints a one-line JSON summary and exits 0, 1 (error) or 2 (init.php not found).

## §10 Deployment and operations
- All configuration keys are in `central/.env.example`. `SESSION_SAME_SITE` must stay `lax` for WHMCS SSO.
- Schedule (`central/routes/console.php`): `wagw:run` every minute, `wagw:alerts` every 5 min, `wagw:backup` 02:30, `wagw:sync-templates` 03:00, `wagw:prune` 03:30, and `wagw:backup --media` Sundays 04:00 (incremental by mtime, 8 archives kept).
- Backups are encrypted in-process with PHP's openssl extension in the `openssl enc -aes-256-cbc -pbkdf2 -iter 10000 -md sha256` format, so the CLI can decrypt them; the passphrase never goes to a subprocess. There is no sodium fallback. Off-site driver is `none` until Q-5 is answered.
- `wagw:replay --from`: restored unsent messages resolve to `accepted` when a status webhook since `--from` carries their uuid; events with accepted messages are skipped; failed/dead events without one are reopened. Run with cron disabled. See `docs/runbooks/restore-drill.md`.
- First deploy: create the first super admin with `php artisan wagw:admin:create`.
- SSO token: `v1.<base64url JSON>.<hex HMAC-SHA256(sso_secret, "v1." + payload)>`, 10 s clock leeway (Q-12, decided 2026-12-17), jti consumed before the mapping check; "Open inbox" in WHMCS mints the token at click time and auto-POSTs it, or falls back to a plain link without an SSO secret.

## §15 Testing
- "Two runners concurrently" is covered by a real two-process test on a shared SQLite file (`hardening` group). MySQL lease contention, GET_LOCK, real mysqldump, the cURL transports, Meta contract tests and the browser SSO flow are still for staging.

## Known gaps (not yet tasks)
- No route to requeue dead letters; the §9.3 runbook's "requeue from /monitoring" means `wagw:replay` or SQL until one is added.
- Other dashboard views do not include the alerts banner yet; there is no shared dashboard layout.
- `meta.token_error` is written only by the outbound sender, so auth errors from template sync or media fetch raise no alert.
- Rules are seeded when /settings/rules is first opened or by `db:seed`, not on installation create.
- A matched thread is not re-matched when the directory changes (e.g. a second client gets the same phone).
- The cap of 2 concurrent WHMCS API calls is not enforced.
- Live poll appends messages by `id > after`; two concurrent inserts committing out of order can delay one until reload.
- The addon re-sending events after a restore creates new message uuids, so replay cannot match them to pre-crash sends (deterministic uuids would need an ADR-006 change).

## Dashboard UI (redesign, 2026-12-17)
- One design system in `central/public/assets/app.css` (tokens at the top): blue primary (`#2563eb`) on white; green, orange and red only for status, always with text. System font stack (no external fonts, so the CSP stays strict). `auth.css` adds the sign-in screens; `customer-panel.css` is gone.
- Layouts: `resources/views/layouts/app.blade.php` (sidebar from 1024 px; top bar and bottom tab bar below) and `layouts/auth.blade.php`. Every signed-in page extends the app layout; `partials/flash`, `partials/alerts` and `partials/settings-nav` are shared.
- Icons: an inline SVG sprite (`partials/icons.blade.php`, Lucide-style line icons) used through `<x-icon name="…" />`; status pills through `<x-status :value="…" />`. Neither uses inline styles.
- Unread badges carry `data-unread-total` (the sidebar one keeps `id="unread-total"`); `app.js` updates them all. Inbox rows have an initials avatar built the same way on the server (`Inbox::initials`) and in `app.js`.
- Settings pages still load no JavaScript (the installations page shows secrets); the rules "Edit" link opens its card server-side with `?edit=<id>`. The sign-in page loads `assets/auth.js` only for the show/hide password button.

## Credit and template library (2026-12-17)
- Development credit to Slyker Tech Web Services (https://slykertech.net): `partials/credit` in the footer of every dashboard page and on the sign-in screens, `<meta name="author">`, the addon's `author`/`description` in `wagw_config()`, a footer on the addon admin page (`#wagw-credit`), `@author` docblocks in `wagw.php`/`hooks.php`, and `authors` in both `composer.json` files. `CreditTest` and the addon `ConfigTest` keep it in place.
- Recommended templates: `central/resources/templates/whatsapp-library.json` (14 informative UTILITY templates, one per notifiable event; guide in `docs/templates/WHATSAPP_TEMPLATES.md`). `App\Domain\Templates\TemplateLibrary::suggestedMap()` pre-fills the parameter map in Settings > Rules/Templates for a synced template whose name and language match and whose placeholders are unchanged; it is a form default only, saved by an admin. `TemplateLibraryTest` checks Meta's rules (read 2026-12-17) and that every variable maps to a field the addon always sends. No links (two installations, one shared number) and no brand (Q-9 open). `domain_expiry_notice` may be approved as MARKETING (Meta classes renewal reminders as marketing).
- WhatsApp `*bold*` renders as bold in the dashboard thread (`Inbox::whatsappHtml()` and `richText()` in `app.js`; escaped first, no `innerHTML`).

## Sidebar and page refresh (2026-12-17)
- The sidebar can collapse to a 76 px icon rail with hover/focus tooltips. `POST /ui/sidebar` (`ui.sidebar`, auth, throttled) stores the choice in the encrypted `wagw_sidebar` cookie for a year; the layout reads it server-side, so it needs no JavaScript and works on the script-free settings pages. `SidebarTest` covers it.
- The sidebar shows a system-health pill (from `AlertEvaluator::banner`) linking to Monitoring; the mobile bar shows the same as a dot.
- `<x-page-header>` gives every page the same title row (icon, eyebrow, description, stat chips, actions).
- `NotificationRule::EVENT_LABELS`/`labelFor()`/`groupFor()` give events readable names and groups (Billing, Services, Domains, Support, Account), used on the rules and notifications pages.
- Notifications show a three-step delivery track (accepted, delivered, read); installations and templates are card grids; rules are grouped by category. Inbox previews drop WhatsApp `*bold*` markers (`Inbox::plainPreview()`); template cards render them bold.

## Installer and packages (2026-12-17)
- `deploy/package.sh` builds `dist/wagw-central-<version>.tar.gz` (production vendor, no tests/.env/dev caches, plus `install.sh`, `envwrite.php`, `hostcheck.php`, `cron.txt` and the guides) and `dist/wagw-whmcs-addon-<version>.zip` (`modules/addons/wagw`), with `dist/SHA256SUMS`. Version = `Config::ADDON_VERSION`.
- `deploy/install.sh` runs on the cPanel account: preflight (PHP 8.3+, extensions, argon2, host check), DB connection test, `~/wagw/{releases,shared}` layout, `shared/.env` (600) written by `envwrite.php` with generated APP_KEY / verify token / backup passphrase, migrations, caches, atomic `current` switch, first super admin, cron line (or `--install-cron`), `wagw:doctor`, smoke test. `--upgrade` (backup, maintenance mode with automatic recovery on failure, keep 3 releases) and `--rollback`. `--db-driver=sqlite` is for trials and CI only.
- New `wagw:number:add` registers the Cloud API number (lists the WABA's numbers without an ID); before it there was no way to register a number except SQL.
- CI job `installer` builds the packages and runs install, upgrade, rollback and a smoke test on Linux with real symlinks.
- Guides: `docs/install/INSTALL.md` (central) and `docs/install/WHMCS_SETUP.md` (per WHMCS site). `deploy/deploy.sh` no longer passes a non-existent `--label` option to `wagw:backup`.

## Browser installer (2026-12-17)

`deploy/wagw-setup.php` installs and upgrades the central app from a browser, for hosts without Terminal access. It is gated by a random key written to `~/wagw-setup.key` (outside the web root), downloads the latest GitHub Release and verifies it against `SHA256SUMS`, and runs one stage per request to stay within shared-hosting time limits. It keeps the ADR-011 layout (`~/wagw/{releases,shared,current}`) and runs artisan in-process, so no `exec()` is needed. The document root gets a front-controller shim plus links to `current/public` assets, so changing the subdomain's document root is optional. It deletes itself and the key when done. MySQL only; `WAGW_ALLOW_SQLITE` exists for local tests and is `false` in the shipped file.

`deploy/wagw-addon-setup.php` does the same for each WHMCS site: uploaded to the WHMCS root, key-gated the same way (`~/wagw-addon-setup.key`), it fetches the addon zip from the latest release, checks its SHA-256, unpacks only `modules/addons/wagw/*` entry by entry into a staging folder, swaps it in by rename (the old folder is moved aside first and restored if the swap fails), and deletes itself. It doesn't touch the WHMCS database; activation and configuration stay in the WHMCS admin area, and WHMCS runs `wagw_upgrade` on the version change.

## Dashboard home, inbox workspace, loaders, WhatsApp settings (2026-12-17)

- `GET /` (`dashboard`) is the home page: eight KPI tiles that link to the filtered inbox, notifications or monitoring, a 14-day activity chart and the 7-day notification outcome, all from `App\Domain\Monitoring\DashboardStats`, scoped with the inbox and notification-history scopes. Charts are server-rendered SVG (`x-chart-activity`) with native tooltips and a table view; series colours are the dataviz reference slots 1–3, validated. Sign-in lands here; SSO from WHMCS still opens the inbox.
- The inbox is a workspace: `partials/conv-list-pane` is shared by the inbox and the conversation view, so from 1024 px the list stays beside the chat (each pane scrolls on its own) and from 1360 px the customer panel is a third column (in between it slides in via `:target`). Full-screen mode (`html.is-focus`, `[data-focus-toggle]`, `?focus=1`) hides the app chrome and requests browser full screen; it is remembered per device.
- Fixed: `app.js` checked for a `dash` body class that the redesign had removed, so live updates and the fetch-based composer had silently stopped. It now keys off `data-page`.
- Fixed: tables and long text widened the page on phones (absolutely positioned `.sr-only` labels escaped the scrolling `.table-wrap`; long URLs did not wrap).
- `public/assets/ui.js` gives every page a top progress bar on navigation and a spinner on the submitting button; pages that show one-time secrets (installations, WhatsApp) pass `noScript` and load no script at all.
- ADR-013: Settings > WhatsApp stores the Meta access token, app secret, verify token and WABA ID encrypted in `app_settings` (`App\Domain\Settings\MetaSettings`), applied over `config('wagw.meta.*')` at boot with `.env` as fallback; write-only, audited without values. It tests the connection and registers numbers through `App\Domain\WhatsApp\NumberRegistry` (shared with `wagw:number:add`).
- 0.2.1: Settings > WhatsApp gains "Register and connect" (ADR-013 addendum): webhook self-test with Meta's user agent (detects bot challenges and firewalls in front of the app), WABA app subscription, Cloud API number registration by PIN, and the time of the last webhook received. Secret form fields and `pin` are excluded from session "old input" and from logs.
- 0.2.2: the addon recognises a hosting challenge page answering instead of the central app (`Response::interceptedBy`) and Test Connection says so; the dashboard's self-test also checks `/api/v1`.
- 0.2.3: Settings > Templates has **Submit recommended to Meta** (ADR-014): `TemplateSubmitter` creates the library templates not yet on the WABA (`POST /{waba-id}/message_templates`), skips existing ones by name and language, and syncs them back with Meta's status. Monitoring's Meta card says "Not used yet" until the first successful Meta call, and a template sync or a successful connection test in Settings > WhatsApp now counts as one.
- 0.2.4: every rate limit has its own counter (`throttle:N,1,<route name>`). Laravel keys `throttle` by user only, so the dashboard's polling used up the 3-per-minute limit on submitting templates and registering a number, which then always answered 429.
- 0.2.5: both browser installers set up their own cron job (ADR-011 addendum). They work out the command-line PHP of the page's version (`PHP_BINDIR/php`, then `/opt/alt/phpXY`, then `/opt/cpanel/ea-phpXY`; `PHP_BINARY` is the web handler there) and the real folder they installed to, and, when PHP may run `crontab` through `proc_open`, replace any line with their marker (`# wagw-central`, `# wagw-addon <WHMCS root>`) or an older line for the same job, then read the crontab back. Otherwise, and always for reference, the finish page shows the line with a Copy button (one nonce'd script; the CSP otherwise still allows no script). On a CloudLinux Isolates site (detected from `.cagefs/websites/` in `/proc/self/mountinfo`, with a checkbox to override) the dashboard job runs through `cagefs_enter_site <domain>`, because the website's view of the home folder is a private copy that cron does not see; it is installed automatically only when PHP can see `cagefs_enter_site`. The addon needs no wrapper: it lives in the WHMCS web folder, which cron sees as it is. `deploy/tests/installer_cron_test.php` covers the line and the crontab merge, and runs in CI.
- 0.2.6: fixed the addon dispatcher reporting `not_configured` while Test Connection succeeded, so no heartbeat or event ever left a WHMCS site by cron. `Config::load()` (cron and the `AfterCronJob` fallback read `tbladdonmodules` directly) ran the two password-type settings through WHMCS's `decrypt()`, but the production WHMCS stores them as typed, and `decrypt()` of plain text returns 28 bytes of noise. A value that is already a 64-character hex secret is now kept; anything else is decrypted and used only if the result is a valid secret. This closes the `[VERIFY]` on password-setting storage: both forms are handled.
