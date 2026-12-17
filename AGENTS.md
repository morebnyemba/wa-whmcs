<!-- architecture-blueprint:whmcs-whatsapp-gateway start (generated; edit the architecture doc and re-run handoff.py) -->
# Architecture rules: WHMCS WhatsApp Notification and Messaging Gateway

Source of truth: `docs/architecture/whmcs-whatsapp-gateway/ARCHITECTURE.md`. Task plan: `docs/architecture/whmcs-whatsapp-gateway/tasks/README.md`.

## How to work
- Work one task at a time from `docs/architecture/whmcs-whatsapp-gateway/tasks/`. Read the task file; it contains the context you need. Open the full architecture document only for sections the task file cites.
- Do not start a task whose dependencies are not `done` in `tasks.json`; when you finish one, run its verify command and set its status to `done`.
- Anything marked `[OPEN]` is not yours to decide: stop and ask. `[VERIFY]` means check the live docs before coding against it.
- If the code must deviate from the architecture document, stop and propose an ADR change instead of silently diverging.

## Guardrails
**Invariants**
- MUST NOT make a network call inside a WHMCS hook. Hooks only `INSERT IGNORE` into `mod_wagw_outbox` inside try/catch Throwable. Sole exception: the `AfterCronJob` dispatch fallback (ADR-004), which runs in WHMCS's cron context, never a page request.
- MUST NOT forward WHMCS fields that aren't on the §8.2 allowlist. Never passwords, card data, API keys or ticket bodies.
- MUST store money as integer minor units + ISO 4217 currency. No floats anywhere, JSON included.
- MUST scope every dashboard query and action by `Admin::visibleInstallationIds()` and `ConversationPolicy`.
- MUST verify `X-Hub-Signature-256` over the raw body before parsing, and the HMAC signature before reading any `/api/v1` body.
- MUST persist before acknowledging (webhooks, events) and persist intent before calling Meta. Never hold a DB transaction open across a network call.
- MUST dedupe with unique keys: `(installation_id, event_key)`, `wamid`, `(wamid, status)`, `(whmcs_event_id, rule_id)`, `payload_sha256`.
- MUST change message status only through `MessageStatusMachine` (rank guard). Never set `delivered` from an API 200.
- MUST NOT retry a Meta send after an operation timeout except through the unknown-outcome protocol (ADR-006).
- MUST set explicit connect and total timeouts on every outbound HTTP call.
- MUST NOT run long-lived processes or add Redis, queue workers, WebSockets or Node on the host. Background work goes through `wagw:run` with leases and a time budget.
- MUST NOT send free-form messages when the customer service window is closed. Enforce it server-side.
- MUST NOT log message bodies, tokens, secrets or unmasked phone numbers and emails.
- MUST NOT read or write WHMCS database tables from the central app.
- MUST keep secrets in `.env` (outside the docroot) or encrypted DB columns. Never commit them, return them to the browser or include them in errors.
- MUST keep migrations additive (expand, migrate, contract) and reversible.

**Conventions to follow**:
- The central app keeps domain code in `central/app/Domain/ModuleName`; controllers stay thin and call one domain service.
- Modules talk through their public service classes, never through each other's models.
- The addon uses plain PHP 8.2 with the namespace `WHMCS\Module\Addon\Wagw` and Capsule for DB access.

**Stop and ask when**:
- An `[OPEN]` item is hit.
- A Meta error code or WHMCS hook behaves differently from §8.
- A new external service or Composer package beyond Laravel, libphonenumber and the test tools seems necessary.
- A migration would rewrite a table with more than 100k rows.
- A rule would send without consent.

**Definition of done for every task**: tests pass, lint is clean, migrations are reversible, the docs or ADR are updated if a decision changed, and there is no new `TODO` without an issue.
<!-- architecture-blueprint:whmcs-whatsapp-gateway end -->
