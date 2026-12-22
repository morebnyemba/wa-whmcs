# WHMCS WhatsApp Notification and Messaging Gateway: Architecture Blueprint

> **Status**: Draft v1 · **Date**: 2026-12-16 · **Engagement**: NEW_APP + NEW_INTEGRATION (+ addon inside two existing WHMCS installs) · **Audience**: coding agents + engineers
> Markers: `[ASSUMPTION]` guess · `[OPEN]` decision needed, agent must not decide · `[VERIFY]` check against live docs · `[UNVERIFIED]` not inspected

## 0. Intake Record

```yaml
intake:
  engagement_types: [NEW_APP, NEW_INTEGRATION]
  existing_app:
    name: "Two independent WHMCS installations (WHMCS-1, WHMCS-2)"
    code_location: "not provided; WHMCS is commercial, ionCube-encoded software [UNVERIFIED]"
    inspected: false            # design kept at the hook / API boundary of WHMCS
  hosting:
    target: "Existing cPanel account of WHMCS-1; central app on a dedicated subdomain (e.g. messages.example.com)"
    shared_or_root: "unknown, design assumes shared / no root (worst case) [ASSUMPTION]"
    source: "user brief §10"
  stack:
    languages: ["PHP 8.3+ (Laravel 13 needs ^8.3; WHMCS 9.1 supports 8.3 and recommends 8.4)"]
    frameworks: ["Laravel (lean profile: database drivers only, no Redis, no queue daemon)", "WHMCS addon module (plain PHP, Capsule)"]
    source: "recommended (user said 'recommend'); see ADR-001"
  brief: "Send automated WhatsApp notifications for WHMCS events from two installations through Meta Cloud API, receive replies, and give admins a central inbox to answer them, all inside the existing cPanel account."
  scale:
    clients_total: 5000                 # ~2,500 active clients per installation [ASSUMPTION]
    notifications_per_day: "~850 average, ~1,500 on invoice-run days"
    events_per_day: 5000                # notifications + 3 status webhooks each + inbound + heartbeats
    peak_rps: 3
    data_growth_per_year: "~4 GB rows + media"
    source: "assumption (not given in brief)"
  compliance: ["PII (names, emails, phone numbers, message content)", "No card data", "Data-protection law of the operating country [OPEN]", "Meta WhatsApp Business policy (opt-in) [VERIFY]"]
  team: "1–2 engineers + coding agents [ASSUMPTION]"
  timeline: "not given [ASSUMPTION: phased MVP]"
  cost_posture: "cheapest that works; no new hosting (hard constraint)"
```

## 1. Executive Summary

- **Problem**: Two WHMCS installations need to notify their clients over WhatsApp when billing, service, domain and support events happen. Clients' replies must land in one inbox where admins can answer them. Everything must run on an existing cPanel account with no new servers.
- **Solution**: Build two things.
  1. A **thin WHMCS addon module** (`wagw`), the same code installed on both WHMCS installations. It captures events into a local **outbox** table and a cron script pushes them to the central app over signed HTTPS.
  2. One **central app**: a Laravel modular monolith on the messaging subdomain, using a single MySQL database. It owns the rules, templates, Meta integration, webhooks, conversations and dashboard. All background work is **database rows drained by a once-a-minute cPanel cron**. Webhooks are verified, stored and acknowledged within the request, then processed.
- **Key decisions**:
  - Laravel (lean profile) over plain PHP, for its security primitives and migrations (ADR-001).
  - One MySQL database. Queue state lives in the domain tables. No Redis (ADR-002, ADR-003).
  - Events are captured through the WHMCS outbox. `EmailPreSend` covers the events that have no WHMCS hook (ADR-004).
  - Requests from WHMCS are signed with HMAC (ADR-005).
  - Meta's send call has no idempotency key, so the design adds its own protocol for sends whose outcome is unknown (ADR-006).
  - One shared WhatsApp number for both installations, decided by the owner 2026-12-16 (ADR-007).
- **Where we pushed back**:
  - **Plain PHP → Laravel.** Hand-writing CSRF, sessions, encryption and migrations is where coding agents introduce security bugs.
  - **The event list assumes WHMCS hooks that don't exist.** There are no overdue, payment-failed or domain-expiry hooks. Those events come from `InvoicePaymentReminder` and `EmailPreSend` instead.
  - **No consent model in the brief.** WhatsApp requires opt-in, so we added a recipient and consent policy (ADR-012).
  - **Separate `outbound_queue`, `api_credentials` and `contact_identities` tables would duplicate state.** They are merged.
  - **No template authoring inside the app.** Templates are created in WhatsApp Manager; the app syncs and maps them. The one exception is submitting the shipped recommended templates for review (ADR-014).
  - **Notification rules live in one place (central), not split between the addon and central.**
  - **The SSO token is POSTed, not put in a URL, and ships after local login.**
- **Top risks**:
  - Meta's messaging limit: 250 unique users per 24 hours for a new portfolio, shared by both numbers. An invoice run can exceed it, so the business must be verified before launch (R-1).
  - Shared-host limits on cron and processes delay notifications (R-2).
  - Duplicate WhatsApp messages when a send times out after Meta accepted it (R-3).

## 2. Context and Scope

### 2.1 Goals
1. Automated, template-based WhatsApp notifications for 14 WHMCS event types, configurable per installation (priority 1).
2. Reliable outbound processing. No lost events and no duplicate notifications. Delivery tracking that tells "accepted by Meta" apart from "delivered" and "read" (priority 2).
3. Receive inbound WhatsApp messages idempotently (priority 3).
4. A central, mobile-friendly inbox for admins to read and reply to messages, enforcing the 24-hour customer service window (priority 4).
5. Correct attribution of every message and conversation to one installation and, where it can be proven, one WHMCS client (priority 5).
6. Run entirely inside the existing cPanel account: PHP, MySQL, cron and HTTPS only.

### 2.2 Non-goals
- SMS, email, Telegram or any other channel; no generic multi-channel router.
- Marketing campaigns, bulk broadcasts, promotional templates.
- Authoring WhatsApp templates inside the app. Templates are created and approved in Meta WhatsApp Manager and synced here; the app can only submit its own recommended templates for review (ADR-014).
- Conversation assignment, internal notes, agent analytics, SLA timers (later, optional).
- Replacing WHMCS support tickets; a CRM; public sign-up; multi-company billing; SaaS multi-tenancy.
- Real-time push (WebSockets or SSE). The dashboard polls.
- Copying full WHMCS customer data into the central app. Only a contact directory is synced; everything else is fetched on demand.
- Running any long-lived process (daemon, queue worker, supervisor).

### 2.3 Actors and external systems
| Actor / system | Role |
|---|---|
| WHMCS client | Receives notifications on WhatsApp; may reply or start a chat |
| Gateway admin | Works the inbox; scoped to one or both installations |
| Super admin | Manages installations, rules, templates and admins |
| WHMCS-1 (same cPanel account) | Runs addon `wagw`; source of events; serves its External API for the customer panel |
| WHMCS-2 (remote host) | Same as WHMCS-1, reaches the central app over the public internet |
| Meta WhatsApp Cloud API (Graph API) | Sends messages and calls our webhook for inbound messages, statuses and template updates |
| cPanel cron | The only scheduler, for both the central app and each WHMCS |

### 2.4 Current state
| Area | What exists | Path | Gap / note |
|---|---|---|---|
| WHMCS-1 | Production WHMCS, version not given | WHMCS install root (`modules/addons/` for the addon) | Version, PHP version and hooks in use not inspected `[UNVERIFIED]` |
| WHMCS-2 | Production WHMCS on another host | same | same `[UNVERIFIED]` |
| Central app | None (greenfield) | `central/` (proposed) | N/A: greenfield |
| Hosting | cPanel account of WHMCS-1 | home directory | Limits unknown until the host check runs (T-01) `[UNVERIFIED]` |
| Meta | Not set up yet `[ASSUMPTION]` | Meta Business Manager | Business verification status unknown; it decides the messaging limit (R-1) |

## 3. Requirements

### 3.1 Functional requirements
| ID | Requirement | Priority (MVP/Later) | Tasks |
|---|---|---|---|
| FR-1 | Capture the configured WHMCS events into a local outbox. WHMCS hooks must never wait on network calls | MVP | T-07 |
| FR-2 | Deliver outbox events to the central app with retries and backoff, without creating duplicate notifications | MVP | T-08, T-09 |
| FR-3 | Per-installation credentials, connection test, integration log and config validation in the addon | MVP | T-05, T-06 |
| FR-4 | Notification rules per installation and event type: enabled, template, recipient policy, missing-recipient handling | MVP | T-12 |
| FR-5 | Sync approved templates from Meta, map payload fields to template parameters, preview | MVP | T-11, T-12 |
| FR-6 | Resolve the recipient, normalize it to E.164, and check consent and opt-out before queueing | MVP | T-10, T-12 |
| FR-7 | Send through Meta Cloud API; store the wamid; track accepted, delivered, read and failed separately | MVP | T-13, T-15 |
| FR-8 | Receive Meta webhooks: verify signature, persist, acknowledge, process idempotently | MVP | T-14, T-15 |
| FR-9 | Identify the customer per installation; queue unmatched and ambiguous senders; manual linking | MVP | T-10, T-16 |
| FR-10 | Inbox with all / unread / read / unmatched / installation filters and search (name, phone, content) | MVP | T-17 |
| FR-11 | Conversation view and admin replies; free-form text only inside the 24-hour window, templates outside it | MVP | T-17, T-18 |
| FR-12 | Customer information panel from WHMCS (services, domains, unpaid invoices, profile link) | MVP | T-19 |
| FR-13 | Mark read/unread, archive | MVP | T-17 |
| FR-14 | Media: store and view inbound media (MVP); send images and documents (Later) | MVP | T-15, T-18 |
| FR-15 | Admin login, roles (super_admin, agent), per-installation access scoping, audit log | MVP | T-04 |
| FR-16 | Single sign-on into the dashboard from the WHMCS admin area with a single-use signed token | Later | T-20 |
| FR-17 | Monitoring page and email alerts: installation heartbeats, Meta status, queue depth, failures, last run | MVP | T-21 |
| FR-18 | Off-site backups, retention and pruning jobs | MVP | T-22 |
| FR-19 | Unread count and an Open Inbox shortcut on the addon page | MVP | T-05, T-06 |
| FR-20 | Hosting capability inspection before build | MVP | T-01 |

### 3.2 Non-functional requirements
| Attribute | Target | Rationale |
|---|---|---|
| Peak throughput | 3 RPS on HTTP; up to 1,500 notifications in one burst drained within 20 minutes | §3.3. A burst comes from the WHMCS daily invoice run |
| Latency: event to WhatsApp (p95) | 3 min with 1-minute crons; 12 min if the host only allows 5-minute crons | Two cron hops (addon dispatch, central runner) plus the Meta call |
| Latency: inbound message to inbox (p95) | 15 s, or 75 s if inline processing is unavailable | Processed right after the 200 response when the server can finish the request early; otherwise the next cron run. The dashboard polls every 10 s |
| Latency: webhook acknowledgement (p95) | under 250 ms | Meta's throughput guidance: median webhook latency at most 250 ms, under 1% above 1 s (Meta throughput doc, read 2026-12-16) |
| Latency: admin reply send (p95) | 3 s | Synchronous Meta call with a 15 s cap; the message is persisted first |
| Availability | 99.5% for the central app (about 3.6 h downtime a month) | Single shared host, so 99.9% isn't honest. Outages are absorbed by the addon outboxes and Meta's webhook retries |
| RPO / RTO: messages, conversations, contacts | 24 h / 4 h | Nightly off-site dump. Events lost in that window can be replayed from the WHMCS outboxes (kept 30 days) |
| RPO / RTO: unsent events | 0 / not applicable | Held in each WHMCS outbox until the central app accepts them |
| RPO / RTO: config (rules, templates, installations, secrets) | 24 h / 4 h | Included in the dump. Templates can also be re-synced from Meta |
| Consistency | Strong for message state (status-rank guard), installation scoping and dedupe keys (unique constraints). Eventual for the client directory (synced by events) and the customer panel (5-min cache) | |
| Data retention | Messages 3 years `[ASSUMPTION]`; raw webhooks 30 days; WHMCS event payloads 90 days; media 1 year; audit log 2 years; addon outbox 30 days after acceptance | Keeps disk use inside the cPanel quota |

### 3.3 Capacity estimate

Inputs are assumptions: 5,000 clients, about 5 notifications per client per month, 3 webhooks per outbound message (sent, delivered, read), about 150 inbound messages a day, and 3 admins whose dashboards poll every 10 s for 6 h a day.

### Capacity estimate (generated by scripts/capacity.py, inputs are estimates)

- Requests/day = 3 DAU × 2,200 actions = **6,600**
- Average RPS = 6,600 ÷ 86,400 = **0.08**
- Background events = 5,000/day ÷ 86,400 = **0.058/s** average
- Peak RPS = 0.08 × 10 peak factor = **0.8** (+ 0.58/s background at peak)
- Design capacity = peak × 2 headroom = **2.7 RPS**
- Writes/day = 6,600 req × 0.02 write ratio + 5,000 events = **5,132**
- Storage/day = 5,132 × 1,500 B × 1.5 index overhead = **11.5 MB**
- Storage/year ≈ **4.2 GB** · over 3 years ≈ **12.6 GB**
- Rows after 3 years ≈ **5,619,540**
- Egress/month ≈ 198,000 req × 4.0 KB = **792.0 MB**
- Scale tier: Single app host + one database comfortably handles this; scaling is not the design driver.

| Availability | Downtime / month | Downtime / year | Usually implies |
|---|---|---|---|
| 99.5% | 3.6 h | 1.8 days | single host + tested backups + fast redeploy |
| 99.9% | 43.2 min | 8.8 h | redundant app tier, managed/replicated DB, health-checked deploys, alerting |

**Burst arithmetic.** The runner sends one message in about 0.3–0.8 s. A 45 s time budget per one-minute run gives about 60–150 sends a minute. 1,500 messages ÷ 75 a minute ≈ **20 min** to drain an invoice-run burst. Meta's default throughput (80 msg/s per number) is far above this, so the bottleneck is our cron.

**The real limit is Meta's messaging limit, not throughput.** A new portfolio may send to **250 unique users in a rolling 24 h**, across all its numbers. Business verification raises that to **2,000**, then automatic scaling goes to 10,000, 100,000 and unlimited. A 1,500-message burst only fits after verification. See R-1.

**Disk.** About 4 GB a year of rows plus media (inbound only; an `[ASSUMPTION]` of about 1 GB a year). Check this against the cPanel quota and inode limit in T-01.

### 3.4 Compliance and data classification
| Data class | Examples | Sensitivity | Storage / encryption | Retention | May appear in logs? |
|---|---|---|---|---|---|
| Secrets | Meta access token, Meta app secret, installation signing secrets, WHMCS API credentials | Critical | `.env` (mode 600, outside docroot) or DB columns encrypted with APP_KEY | Until rotated | Never |
| Client PII | Name, email, phone, WhatsApp ID, WHMCS client ID | High | MySQL on the host; TLS in transit | Directory: while the client exists + 90 days | Masked only (`+26377****123`, `j***@domain`) |
| Message content and media | Inbound and outbound text, images, documents | High | MySQL; media files in `storage/app/media` outside the docroot, served only through an authenticated route | Messages 3 years, media 1 year | Never (only message IDs) |
| Billing references | Invoice number, amount, currency, due date | Medium | In event payloads and messages | As messages | IDs only |
| Service credentials from WHMCS | Hosting passwords in welcome-email merge fields | Critical, must never enter the system | Never captured: the addon uses an allowlist of fields (§8.2) | n/a | Never |
| Operational metadata | Statuses, error codes, timings | Low | MySQL | 90 days to 2 years | Yes |

Data-protection obligations (lawful basis, subject access and deletion) depend on the country of operation `[OPEN]`. Meta requires opt-in before business-initiated messages `[VERIFY: WhatsApp Business Messaging Policy]`. ADR-012 covers both.

## 4. Reference Architecture Benchmark

### 4.1 Problem shape(s)
- **Third-party integration and event delivery**: events go to an external provider; webhooks come back from it.
- **Async jobs without a worker tier**: reliable background processing on a host where cron is the only scheduler.
- **Choice of architecture style**: a team of one or two on a single shared host.
- Real-time fan-out and multi-tenancy at scale are **not** our shapes. There are two installations and a few admins.

### 4.2 Comparison matrix
| Reference | Problem shape | Their scale (year) | Pattern | Adopt? | Why / why not at our scale |
|---|---|---|---|---|---|
| Segment Centrifuge (Segment blog, 2018) | Delivering events to third parties | Billions of events/day (2018) | Delivery state kept in a database, not an in-memory queue; per-destination isolation; capped retries; dead-letter visibility | ✅ Adopt the pattern, not the system | Our "queue" is the `messages` and `whmcs_events` tables with status, attempts and next_attempt_at. Failures are visible in the dashboard. We have one destination (Meta), so no per-destination sharding |
| Stripe webhooks (Stripe docs) | Consuming signed, retried webhooks | Global | Verify the signature on the raw body, dedupe by ID, ack fast, expect duplicates and out-of-order delivery | ✅ Adopt | Meta retries failed deliveries (up to 7 days per Meta's throughput doc `[VERIFY]`) and says to dedupe. Our status-rank guard handles out-of-order statuses. We also copy the *provider* side (HMAC, timestamp, ID) for our own WHMCS-to-central API |
| Transactional outbox (microservices.io, Chris Richardson) | Reliable event publishing | Pattern | Write the event in the same DB transaction as, or alongside, the business change; a relay publishes it later | ✅ Adopt | This is exactly the brief's §3.3. The WHMCS hook writes a row; a cron relay posts it. No dual write to the network inside a hook |
| Shopify modular monolith (Shopify Eng., 2019/2020) | Architecture style | Very large Rails app | One deployable with enforced module boundaries | ✅ Adopt | One cPanel app, 2 engineers + agents. Modules under `app/Domain/*` with one public service class each |
| Segment "Goodbye Microservices" (Segment blog, 2018) | Microservices regret | 140+ services (2018) | Merge services back into one | ⚠️ Lesson | We will not split the webhook receiver, sender and dashboard into separate apps or subdomains, even though cPanel makes it tempting |
| Slack job queue (Slack Eng., 2020) | Job queue durability | Very high | Redis-backed queue lost jobs under memory pressure, so they put a durable log in front of it | ❌ Reject Redis/Kafka | At 5,000 events a day, MySQL rows are both the durable store and the queue. Redis isn't available on shared cPanel anyway |

All "their scale" figures come from the skill's reference catalog and weren't re-checked for this document `[VERIFY before citing externally]`.

### 4.3 We adopt
- **The database is the queue** (Centrifuge, outbox). Every unit of work is a row with `status`, `attempts`, `next_attempt_at` and a lease. Because cron is the only scheduler, the workload is about 0.06 events a second, and we need failure inspection in the UI.
- **An outbox at the edge** (WHMCS). WHMCS hooks must not fail or slow down when the central app is down.
- **The Stripe-style webhook pipeline**: verify, persist, 2xx, then process, with item-level dedupe.
- **Signed requests between our own components** (HMAC with timestamp and nonce), because WHMCS-2 calls over the public internet.
- **A modular monolith with explicit module surfaces**, so a coding agent touching `Notifications` can't reach into `Conversations` tables.

### 4.4 We reject (and when we'd revisit)
- **Redis, Celery, Horizon, queue daemons, Laravel Reverb or any WebSocket server**: unavailable or killed on shared hosting, and unnecessary at under 1 RPS. Revisit if the host moves to a VPS *and* outbound volume passes about 20,000 a day.
- **Microservices or separate apps per concern**: one team, one host. Revisit never at two installations; consider it only if this becomes a product sold to many WHMCS operators (that would be a new brief).
- **Third-party WhatsApp BSP gateways**: the brief forbids them without strong justification, and Cloud API covers all needs.
- **Reading WHMCS databases directly from the central app**, even WHMCS-1 on the same account. A shared database as an integration layer couples us to WHMCS's private schema and breaks symmetry with WHMCS-2. We use the addon's push plus WHMCS's External API.

## 5. Architecture Overview

### 5.1 Architecture style
A **modular monolith with a cron-driven runner** (ADR-001, ADR-003). It has three runtime entry points, all in the same codebase:
1. **Web**, through PHP on the subdomain: the dashboard, the WHMCS-facing API and the Meta webhook.
2. **The runner**: `php artisan schedule:run`, invoked every minute by cPanel cron. It processes rows with a time budget and a global lock.
3. **Inline-after-ack**: the webhook controller finishes the HTTP response, then processes what it just stored, when PHP-FPM or LiteSpeed allows it.

Each WHMCS install runs the **addon**, which is hooks, an outbox and a dispatcher (§5.4).

### 5.2 System context (C4 level 1)
```mermaid
flowchart LR
  client([WhatsApp client]) <--> meta[(Meta WhatsApp Cloud API)]
  admin([Gateway admin]) --> central[Central messaging app]
  w1[WHMCS-1 + addon] -- signed events --> central
  w2[WHMCS-2 + addon] -- signed events --> central
  central -- External API reads --> w1
  central -- External API reads --> w2
  central -- send / templates / media --> meta
  meta -- webhooks --> central
  w1admin([WHMCS admin]) -- SSO --> central
```

### 5.3 Containers (C4 level 2)
```mermaid
flowchart LR
  subgraph Account1["cPanel account of WHMCS-1"]
    subgraph WH1["WHMCS-1 docroot"]
      hooks1[addon hooks] --> ob1[(mod_wagw_outbox)]
      disp1[addon dispatcher cron] --> ob1
    end
    subgraph Sub["messages subdomain, docroot = wagw/current/public"]
      web[Laravel web: dashboard + API + webhook]
    end
    runner[Laravel runner: cron every minute]
    db[(MySQL: wagw_central)]
    files[(storage/app/media, backups)]
    web --> db
    runner --> db
    web --> files
    runner --> files
  end
  subgraph Account2["Host of WHMCS-2"]
    hooks2[addon hooks] --> ob2[(mod_wagw_outbox)]
    disp2[addon dispatcher cron] --> ob2
  end
  disp1 -- HTTPS HMAC --> web
  disp2 -- HTTPS HMAC --> web
  runner -- HTTPS bearer --> meta[(Meta Graph API)]
  web -- reply send --> meta
  meta -- webhook POST --> web
  web -- External API --> WH1
  web -- External API --> Account2
```

### 5.4 Components and module map
| ID | Component | Kind | Parent | Responsibility | Tech | Paths | Public interface | Owns data |
|---|---|---|---|---|---|---|---|---|
| central | Central messaging app | service | – | Everything except event capture | Laravel 13, PHP 8.3+ | `central/**` | HTTP routes, artisan commands | MySQL `wagw_central` |
| central.api | WHMCS-facing API | service | central | Accept signed events, heartbeats, status and stats requests | Laravel controllers + middleware | `central/app/Http/Controllers/Api/**`, `central/app/Http/Middleware/VerifyInstallationSignature.php` | `POST /api/v1/events` etc. (§8.1) | – |
| central.webhooks | Meta webhook pipeline | service | central | Verify, persist and ack Meta webhooks; process inbound messages, statuses and template updates | Laravel | `central/app/Http/Controllers/Webhook/**`, `central/app/Http/Middleware/VerifyMetaSignature.php`, `central/app/Domain/Webhooks/**` | `WebhookProcessor::process(WebhookEvent)` | `webhook_events` |
| central.dashboard | Admin dashboard | ui | central | Inbox, conversation, customer panel, settings, monitoring pages | Blade + Bootstrap 5 + vanilla JS | `central/app/Http/Controllers/Dashboard/**`, `central/app/Http/Controllers/Settings/**`, `central/resources/**`, `central/public/**` | Web routes (§8.1) | – |
| central.auth | Admin auth and access | service | central | Local login, SSO, roles, installation scoping, policies | Laravel auth, Gate policies | `central/app/Http/Controllers/Auth/**`, `central/app/Domain/Admin/**` | `Admin::visibleInstallationIds()`, `ConversationPolicy` | `admins`, `admin_installation_access`, `admin_whmcs_identities`, `used_nonces` |
| central.integrations | WHMCS installations | service | central | Installation registry, secrets, heartbeats, WHMCS External API client | Laravel HTTP client | `central/app/Domain/Integrations/**` | `InstallationRegistry`, `WhmcsApiClient` | `installations` |
| central.events | Event ingestion | service | central | Validate, dedupe and store WHMCS events; dispatch them to planners | Laravel | `central/app/Domain/Events/**` | `EventIngestor::ingest(array)`, `EventProcessor::processBatch()` | `whmcs_events` |
| central.notifications | Notification engine | service | central | Rules, recipient resolution, consent, rendering, queueing | Laravel | `central/app/Domain/Notifications/**` | `NotificationPlanner::plan(WhmcsEvent)` | `notification_rules` |
| central.templates | Templates | service | central | Sync from Meta, parameter mapping, preview | Laravel | `central/app/Domain/Templates/**` | `TemplateSync::run()`, `TemplateRenderer::render()` | `message_templates` |
| central.whatsapp | Meta Cloud API adapter | library | central | The only code that speaks Graph API: send, media, templates, phone info, error classification | Laravel HTTP client | `central/app/Domain/WhatsApp/**` | `WhatsAppGateway` interface (`CloudApiGateway`, `FakeGateway`) | `whatsapp_numbers` |
| central.contacts | Contact directory and matching | service | central | Client directory upsert, phone normalization, matching, manual link | giggsey/libphonenumber-for-php | `central/app/Domain/Contacts/**` | `ContactMatcher::match()`, `PhoneNormalizer::toE164()` | `whmcs_clients`, `wa_contacts` |
| central.conversations | Conversations and messages | service | central | Conversation lifecycle, customer service window, status-rank state machine, media records | Laravel | `central/app/Domain/Conversations/**` | `ConversationService`, `MessageStatusMachine` | `conversations`, `messages`, `message_status_events`, `media` |
| central.outbound | Outbound sender | worker | central | Claim queued messages, apply limits, send, handle unknown outcomes and backoff | Laravel | `central/app/Domain/Outbound/**` | `OutboundSender::drain(Budget)` | – |
| central.runner | Cron runner and commands | worker | central | Schedule definitions, global lock, time budget, maintenance commands | Laravel scheduler | `central/app/Console/**`, `central/routes/console.php` | `wagw:run`, `wagw:sync-templates`, `wagw:doctor`, `wagw:backup`, `wagw:prune` | `system_status` |
| central.ops | Audit and monitoring | service | central | Audit log, health snapshot, alerts | Laravel mail (host sendmail) | `central/app/Domain/Audit/**`, `central/app/Domain/Monitoring/**` | `Audit::record()`, `HealthSnapshot::current()` | `audit_logs` |
| central.data | Schema | data | central | Migrations and seeders | Laravel migrations | `central/database/**` | – | all tables |
| central.config | App config | config | central | Config, bootstrap, routes, env template, composer manifest | Laravel | `central/config/**`, `central/bootstrap/**`, `central/routes/web.php`, `central/routes/api.php`, `central/.env.example`, `central/composer.json` | – | – |
| central.tests | Central tests | test | central | Unit, feature and fixture tests | PHPUnit/Pest | `central/tests/**` | `php artisan test` | – |
| addon | WHMCS addon `wagw` | service | – | Capture, outbox, dispatch, admin page, SSO launcher | Plain PHP 8.2, WHMCS Capsule | `whmcs-addon/**` | WHMCS addon page, hooks | `mod_wagw_outbox`, `mod_wagw_log` |
| addon.module | Addon entry and admin page | ui | addon | Config fields, activate/deactivate/upgrade, admin output (status, test, logs, unread, Open Inbox) | WHMCS addon API | `whmcs-addon/modules/addons/wagw/wagw.php`, `whmcs-addon/modules/addons/wagw/templates/**` | `wagw_config()`, `wagw_output()` | – |
| addon.capture | Event capture | service | addon | Hook handlers turning WHMCS events into allowlisted envelopes in the outbox | WHMCS hooks | `whmcs-addon/modules/addons/wagw/hooks.php`, `whmcs-addon/modules/addons/wagw/lib/Capture/**` | `EventMapper::fromHook()` | – |
| addon.outbox | Outbox | data | addon | Outbox and log tables, insert-ignore by event_key | Capsule | `whmcs-addon/modules/addons/wagw/lib/Outbox/**` | `Outbox::record()`, `Outbox::claimBatch()` | `mod_wagw_outbox`, `mod_wagw_log` |
| addon.dispatch | Dispatcher | worker | addon | Sign and POST batches, mark accepted/rejected, backoff, heartbeat, client backfill | PHP cURL | `whmcs-addon/modules/addons/wagw/lib/Dispatch/**`, `whmcs-addon/modules/addons/wagw/cron/**` | `Dispatcher::run(budget)` | – |
| addon.sso | SSO launcher | library | addon | Mint single-use signed admin tokens and POST them to the dashboard | PHP hash_hmac | `whmcs-addon/modules/addons/wagw/lib/Sso/**` | `SsoToken::mint(adminId)` | – |
| addon.tests | Addon tests | test | addon | Unit tests with WHMCS stubs | PHPUnit | `whmcs-addon/tests/**`, `whmcs-addon/composer.json` | `composer test` | – |
| tools | Host check and deploy | infra | – | Pre-build host capability check; build and deploy scripts | PHP CLI, shell, GitHub Actions | `tools/**`, `deploy/**`, `.github/**` | `php tools/hostcheck/hostcheck.php` | – |

### 5.5 Proposed directory structure
```text
repo/
├── central/                         # Laravel app; deployed to ~/wagw/releases/<ts>, docroot = ~/wagw/current/public
│   ├── app/
│   │   ├── Console/Commands/        # RunCommand (wagw:run), SyncTemplatesCommand, DoctorCommand, BackupCommand, PruneCommand
│   │   ├── Domain/
│   │   │   ├── Admin/               # Admin, AdminInstallationAccess, ConversationPolicy, SsoVerifier
│   │   │   ├── Audit/               # AuditLog, Audit
│   │   │   ├── Contacts/            # WhmcsClient, WaContact, PhoneNormalizer, ContactMatcher, DirectoryUpserter
│   │   │   ├── Conversations/       # Conversation, Message, MessageStatusEvent, Media, ConversationService, MessageStatusMachine, CustomerServiceWindow
│   │   │   ├── Events/              # WhmcsEvent, EventIngestor, EventProcessor, EventSchema
│   │   │   ├── Integrations/        # Installation, InstallationRegistry, WhmcsApiClient, HmacSigner
│   │   │   ├── Monitoring/          # HealthSnapshot, AlertEvaluator, SystemStatus
│   │   │   ├── Notifications/       # NotificationRule, NotificationPlanner, RecipientResolver, MessagingLimitGuard
│   │   │   ├── Outbound/            # OutboundSender, Lease, Backoff
│   │   │   ├── Templates/           # MessageTemplate, TemplateSync, TemplateRenderer
│   │   │   ├── Webhooks/            # WebhookEvent, WebhookProcessor, InboundMessageHandler, StatusHandler, TemplateStatusHandler, MediaFetcher
│   │   │   └── WhatsApp/            # WhatsAppGateway (interface), CloudApiGateway, FakeGateway, ErrorClassifier, SendResult
│   │   └── Http/
│   │       ├── Controllers/{Api,Webhook,Auth,Dashboard,Settings}/
│   │       └── Middleware/          # VerifyInstallationSignature, VerifyMetaSignature
│   ├── bootstrap/  config/  database/migrations/  resources/views/  routes/  public/assets/  storage/  tests/
│   └── composer.json
├── whmcs-addon/
│   ├── modules/addons/wagw/
│   │   ├── wagw.php  hooks.php
│   │   ├── lib/{Capture,Outbox,Dispatch,Sso}/
│   │   ├── cron/dispatch.php
│   │   └── templates/admin.tpl
│   ├── tests/  composer.json
├── tools/hostcheck/hostcheck.php
├── deploy/{build.sh,deploy.sh,cron.txt}
├── .github/workflows/ci.yml
└── docs/architecture/whmcs-whatsapp-gateway/ARCHITECTURE.md
```

### 5.6 External systems and data stores
| ID | Name | Type | Purpose | Packages | Hosts |
|---|---|---|---|---|---|
| meta | Meta WhatsApp Cloud API (Graph API, pinned version) | messaging provider | Send templates, text and media; fetch templates, media and phone info; deliver webhooks | Laravel HTTP client (Guzzle) | graph.facebook.com |
| whmcs1 | WHMCS-1 External API | billing platform API | Customer panel reads, client search fallback | Laravel HTTP client | WHMCS-1 host (same account) |
| whmcs2 | WHMCS-2 External API | billing platform API | Same as whmcs1 | Laravel HTTP client | WHMCS-2 host |
| centraldb | MySQL / MariaDB `wagw_central` | database | Authoritative store of all central data and work queues; also Laravel sessions, cache and locks | Laravel Eloquent | localhost on the WHMCS-1 cPanel account |
| whmcsdb | WHMCS databases (one per installation) | database | Holds the addon's `mod_wagw_outbox` and `mod_wagw_log` | WHMCS Capsule | each WHMCS host |
| mediastore | Local file storage | storage | Inbound media, nightly dumps | Laravel Storage (local disk) | `~/wagw/shared/storage` |
| offsite | Off-site backup target `[OPEN]` | storage | Copy of the nightly encrypted dump | SFTP or S3-compatible client | to be chosen |
| cymru | Team Cymru IP-to-ASN mapping | DNS lookup service | Name the internet provider on the sign-in notice and in sign-in audit entries (ADR-016) | PHP `dns_get_record` | origin.asn.cymru.com, origin6.asn.cymru.com, asn.cymru.com |
| mail | Host mail (sendmail/SMTP of the cPanel account) | email service | Ops alerts only | Laravel Mail | cPanel host |

### 5.7 File plan
| Path | Name | Description | Screen | Uses | Calls | Talks to |
|---|---|---|---|---|---|---|
| `tools/hostcheck/hostcheck.php` | Host check | Reports PHP version and extensions, MySQL version and SKIP LOCKED support, limits, finish-request support, outbound HTTPS to Graph, cron hint | – | – | – | meta, centraldb |
| `whmcs-addon/modules/addons/wagw/wagw.php` | Addon entry | Config fields, activate (create tables), upgrade, admin output: status, test connection, logs, unread count, Open Inbox | WHMCS admin `addonmodules.php?module=wagw` | `whmcs-addon/modules/addons/wagw/lib/Dispatch/Client.php`, `whmcs-addon/modules/addons/wagw/lib/Outbox/Outbox.php`, `whmcs-addon/modules/addons/wagw/lib/Sso/SsoToken.php`, `whmcs-addon/modules/addons/wagw/templates/admin.tpl` | GET /api/v1/status, GET /api/v1/stats, POST /sso/whmcs | whmcsdb |
| `whmcs-addon/modules/addons/wagw/templates/admin.tpl` | Addon admin page view | Status cards, log table, Open Inbox button (auto-submitting POST form) | WHMCS admin `addonmodules.php?module=wagw` | – | – | – |
| `whmcs-addon/modules/addons/wagw/hooks.php` | Hook registrations | Registers capture handlers (§8.2) and the AfterCronJob dispatch fallback | – | `whmcs-addon/modules/addons/wagw/lib/Capture/EventMapper.php`, `whmcs-addon/modules/addons/wagw/lib/Outbox/Outbox.php`, `whmcs-addon/modules/addons/wagw/lib/Dispatch/Dispatcher.php` | – | whmcsdb |
| `whmcs-addon/modules/addons/wagw/lib/Capture/EventMapper.php` | Event mapper | Builds the event key and allowlisted envelope per event type, including money as minor units | – | `whmcs-addon/modules/addons/wagw/lib/Capture/ClientSnapshot.php` | – | whmcsdb |
| `whmcs-addon/modules/addons/wagw/lib/Capture/ClientSnapshot.php` | Client snapshot | Reads the allowlisted client fields plus the WhatsApp number and consent custom fields | – | – | – | whmcsdb |
| `whmcs-addon/modules/addons/wagw/lib/Outbox/Outbox.php` | Outbox repository | Insert-ignore by event key; claim, mark accepted/rejected/retry; prune; log | – | – | – | whmcsdb |
| `whmcs-addon/modules/addons/wagw/lib/Dispatch/Dispatcher.php` | Dispatcher | GET_LOCK, claim a batch of 50, POST, apply per-event results, backoff, heartbeat, client backfill pages | – | `whmcs-addon/modules/addons/wagw/lib/Outbox/Outbox.php`, `whmcs-addon/modules/addons/wagw/lib/Dispatch/Client.php`, `whmcs-addon/modules/addons/wagw/lib/Capture/ClientSnapshot.php` | POST /api/v1/events, POST /api/v1/heartbeat | whmcsdb |
| `whmcs-addon/modules/addons/wagw/lib/Dispatch/Client.php` | Signed HTTP client | cURL with 5 s connect / 15 s total timeouts, HMAC headers (§9.1), TLS verify on | – | – | POST /api/v1/events, POST /api/v1/heartbeat, GET /api/v1/status, GET /api/v1/stats | – |
| `whmcs-addon/modules/addons/wagw/lib/Sso/SsoToken.php` | SSO token minting | Signed, 60 s, single-use token for the logged-in WHMCS admin | – | – | – | – |
| `whmcs-addon/modules/addons/wagw/cron/dispatch.php` | Dispatch cron entry | Boots WHMCS `init.php`, runs the dispatcher with a 40 s budget | – | `whmcs-addon/modules/addons/wagw/lib/Dispatch/Dispatcher.php` | – | whmcsdb |
| `whmcs-addon/tests/EventMapperTest.php` | Mapper tests | Allowlist, event keys, money conversion, no secrets | – | `whmcs-addon/modules/addons/wagw/lib/Capture/EventMapper.php` | – | – |
| `whmcs-addon/tests/DispatcherTest.php` | Dispatcher tests | Batching, partial acceptance, retry and backoff, lock | – | `whmcs-addon/modules/addons/wagw/lib/Dispatch/Dispatcher.php` | – | – |
| `central/routes/web.php` | Web routes | Dashboard, settings, auth and webhook routes | – | – | – | – |
| `central/routes/api.php` | API routes | `/api/v1/*` with the signature middleware | – | `central/app/Http/Middleware/VerifyInstallationSignature.php` | – | – |
| `central/routes/console.php` | Schedule | `wagw:run` every minute withoutOverlapping, template sync daily, prune daily, backup nightly | – | `central/app/Console/Commands/RunCommand.php` | – | – |
| `central/app/Http/Middleware/VerifyInstallationSignature.php` | HMAC middleware | Validates installation, timestamp window, nonce and signature with current or previous secret | – | `central/app/Domain/Integrations/HmacSigner.php`, `central/app/Domain/Integrations/InstallationRegistry.php` | – | centraldb |
| `central/app/Http/Middleware/VerifyMetaSignature.php` | Meta signature middleware | X-Hub-Signature-256 over the raw body with the app secret, constant-time compare | – | – | – | – |
| `central/app/Http/Controllers/Api/EventController.php` | Event intake | Validates the batch (max 50) and returns per-event results | – | `central/app/Domain/Events/EventIngestor.php` | – | centraldb |
| `central/app/Http/Controllers/Api/HeartbeatController.php` | Heartbeat | Records last_heartbeat_at, addon version, outbox backlog | – | `central/app/Domain/Integrations/InstallationRegistry.php` | – | centraldb |
| `central/app/Http/Controllers/Api/StatusController.php` | Status and stats | Connection test response; unread count for the installation | – | `central/app/Domain/Conversations/ConversationService.php` | – | centraldb |
| `central/app/Http/Controllers/Webhook/MetaWebhookController.php` | Meta webhook | GET handshake; POST persist, 200, inline process when finish-request is available | – | `central/app/Http/Middleware/VerifyMetaSignature.php`, `central/app/Domain/Webhooks/WebhookProcessor.php` | – | centraldb |
| `central/app/Http/Controllers/Auth/LoginController.php` | Login | Local login and logout, throttled, audited | `/login` | `central/app/Domain/Admin/Admin.php` | – | centraldb |
| `central/app/Http/Controllers/Auth/SsoController.php` | SSO intake | Verifies the WHMCS SSO token, consumes the nonce, maps the admin, starts a session | – | `central/app/Domain/Admin/SsoVerifier.php` | – | centraldb |
| `central/app/Http/Controllers/Dashboard/InboxController.php` | Inbox | Filtered and searched conversation list | `/inbox` | `central/app/Domain/Conversations/ConversationService.php`, `central/resources/views/inbox.blade.php` | – | centraldb |
| `central/app/Http/Controllers/Dashboard/PollController.php` | Poll | Changes since cursor: conversations, new messages, statuses, unread totals | – | `central/app/Domain/Conversations/ConversationService.php` | – | centraldb |
| `central/app/Http/Controllers/Dashboard/ConversationController.php` | Conversation | History and window state; read/unread/archive | `/conversations/{id}` | `central/app/Domain/Conversations/ConversationService.php`, `central/app/Domain/Conversations/CustomerServiceWindow.php`, `central/resources/views/conversation.blade.php` | – | centraldb |
| `central/app/Http/Controllers/Dashboard/ReplyController.php` | Reply | Validates the window or template, persists, sends synchronously, falls back to the queue | – | `central/app/Domain/Outbound/OutboundSender.php`, `central/app/Domain/Conversations/CustomerServiceWindow.php` | – | meta, centraldb |
| `central/app/Http/Controllers/Dashboard/ContactLinkController.php` | Contact linking | Client search (directory first, External API fallback); link or unlink a conversation | – | `central/app/Domain/Contacts/ContactMatcher.php`, `central/app/Domain/Integrations/WhmcsApiClient.php` | – | whmcs1, whmcs2, centraldb |
| `central/app/Http/Controllers/Dashboard/CustomerPanelController.php` | Customer panel | Services, domains, unpaid invoices and profile link, cached 5 min | – | `central/app/Domain/Integrations/WhmcsApiClient.php` | – | whmcs1, whmcs2 |
| `central/app/Http/Controllers/Dashboard/MediaController.php` | Media download | Streams stored media after a policy check | – | `central/app/Domain/Conversations/ConversationService.php` | – | mediastore |
| `central/app/Http/Controllers/Dashboard/NotificationController.php` | Notification history | Outbound notifications by status and installation; manual retry of eligible failures | `/notifications` | `central/app/Domain/Outbound/OutboundSender.php`, `central/resources/views/notifications.blade.php` | – | centraldb |
| `central/app/Http/Controllers/Dashboard/MonitoringController.php` | Monitoring | Health snapshot page | `/monitoring` | `central/app/Domain/Monitoring/HealthSnapshot.php`, `central/resources/views/monitoring.blade.php` | – | centraldb |
| `central/app/Http/Controllers/Settings/RuleController.php` | Rules settings | List and edit rules per installation, preview | `/settings/rules` | `central/app/Domain/Notifications/NotificationRule.php`, `central/app/Domain/Templates/TemplateRenderer.php`, `central/resources/views/settings/rules.blade.php` | – | centraldb |
| `central/app/Http/Controllers/Settings/TemplateController.php` | Template settings | List synced templates, trigger a sync, edit the param map | `/settings/templates` | `central/app/Domain/Templates/TemplateSync.php`, `central/resources/views/settings/templates.blade.php` | – | meta, centraldb |
| `central/app/Http/Controllers/Settings/InstallationController.php` | Installation settings | Installations, numbers, WHMCS API credentials, secret rotation | `/settings/installations` | `central/app/Domain/Integrations/InstallationRegistry.php`, `central/resources/views/settings/installations.blade.php` | – | centraldb |
| `central/app/Http/Controllers/Settings/AdminController.php` | Admin settings | Admins, roles, installation access | `/settings/admins` | `central/app/Domain/Admin/Admin.php`, `central/resources/views/settings/admins.blade.php` | – | centraldb |
| `central/resources/views/inbox.blade.php` | Inbox view | Responsive list, filters, search, polling script | `/inbox` | `central/public/assets/app.js` | GET /inbox, GET /dashboard/poll | – |
| `central/resources/views/conversation.blade.php` | Conversation view | Thread, statuses, window banner, composer (text or template picker), customer panel, link dialog | `/conversations/{id}` | `central/public/assets/app.js` | GET /conversations/{id}, POST /conversations/{id}/messages, POST /conversations/{id}/state, POST /conversations/{id}/link, GET /clients/search, GET /conversations/{id}/customer, GET /media/{id}, GET /dashboard/poll | – |
| `central/resources/views/notifications.blade.php` | Notifications view | Delivery history table with retry | `/notifications` | – | GET /notifications, POST /notifications/{id}/retry | – |
| `central/resources/views/monitoring.blade.php` | Monitoring view | Health cards | `/monitoring` | – | GET /monitoring | – |
| `central/resources/views/settings/rules.blade.php` | Rules view | Rule grid per installation | `/settings/rules` | – | GET /settings/rules, POST /settings/rules/{id} | – |
| `central/resources/views/settings/templates.blade.php` | Templates view | Template list and param mapping | `/settings/templates` | – | GET /settings/templates, POST /settings/templates/sync, POST /settings/templates/{id} | – |
| `central/resources/views/settings/installations.blade.php` | Installations view | Installation cards, rotate secret | `/settings/installations` | – | GET /settings/installations, POST /settings/installations/{id}/rotate-secret | – |
| `central/resources/views/settings/admins.blade.php` | Admins view | Admin list and form | `/settings/admins` | – | GET /settings/admins, POST /settings/admins | – |
| `central/resources/views/auth/login.blade.php` | Login view | Login form | `/login` | – | GET /login, POST /login, POST /logout | – |
| `central/public/assets/app.js` | Dashboard JS | Polling with visibility backoff, composer, CSRF header | – | – | GET /dashboard/poll | – |
| `central/app/Domain/Admin/Admin.php` | Admin model | Roles, `visibleInstallationIds()` | – | – | – | centraldb |
| `central/app/Domain/Admin/ConversationPolicy.php` | Conversation policy | Installation-scoped authorization for every conversation, message and media action | – | `central/app/Domain/Admin/Admin.php` | – | – |
| `central/app/Domain/Admin/SsoVerifier.php` | SSO verifier | Token verification, nonce consumption, admin mapping | – | `central/app/Domain/Integrations/HmacSigner.php` | – | centraldb |
| `central/app/Domain/Integrations/HmacSigner.php` | HMAC signer | Canonical string and HMAC-SHA256 for API and SSO | – | – | – | – |
| `central/app/Domain/Integrations/InstallationRegistry.php` | Installation registry | Lookup by public id, decrypt secrets, heartbeat updates | – | – | – | centraldb |
| `central/app/Domain/Integrations/WhmcsApiClient.php` | WHMCS API client | Read-only External API calls with a 10 s timeout and cache | – | `central/app/Domain/Integrations/InstallationRegistry.php` | – | whmcs1, whmcs2 |
| `central/app/Domain/Events/EventIngestor.php` | Event ingestor | Schema validation, insert-ignore on (installation, event_key), directory upsert | – | `central/app/Domain/Events/EventSchema.php`, `central/app/Domain/Contacts/DirectoryUpserter.php` | – | centraldb |
| `central/app/Domain/Events/EventSchema.php` | Event schema | JSON Schema per event type (§8.2) | – | – | – | – |
| `central/app/Domain/Events/EventProcessor.php` | Event processor | Claims received events and calls the planner | – | `central/app/Domain/Notifications/NotificationPlanner.php` | – | centraldb |
| `central/app/Domain/Notifications/NotificationRule.php` | Rule model | Rule per installation and event type | – | – | – | centraldb |
| `central/app/Domain/Notifications/NotificationPlanner.php` | Planner | Rule lookup, recipient resolution, consent, render, queue a message (unique per event and rule) | – | `central/app/Domain/Notifications/RecipientResolver.php`, `central/app/Domain/Templates/TemplateRenderer.php`, `central/app/Domain/Conversations/ConversationService.php` | – | centraldb |
| `central/app/Domain/Notifications/RecipientResolver.php` | Recipient resolver | Policy order, E.164, consent, opt-out | – | `central/app/Domain/Contacts/PhoneNormalizer.php` | – | centraldb |
| `central/app/Domain/Notifications/MessagingLimitGuard.php` | Messaging limit guard | Counts unique business-initiated recipients over 24 h against the configured tier; defers lower priorities | – | – | – | centraldb |
| `central/app/Domain/Templates/TemplateSync.php` | Template sync | Pulls templates per WABA; upserts status and components | – | `central/app/Domain/WhatsApp/CloudApiGateway.php` | – | meta, centraldb |
| `central/app/Domain/Templates/TemplateRenderer.php` | Template renderer | Builds Meta components from param_map and payload; fails on a missing parameter | – | – | – | – |
| `central/app/Domain/WhatsApp/WhatsAppGateway.php` | Gateway interface | sendTemplate, sendText, sendMedia, uploadMedia, getMedia, downloadMedia, listTemplates, phoneInfo | – | – | – | – |
| `central/app/Domain/WhatsApp/CloudApiGateway.php` | Cloud API adapter | Graph calls with timeouts and the pinned version; sets biz_opaque_callback_data | – | `central/app/Domain/WhatsApp/ErrorClassifier.php`, `central/app/Domain/WhatsApp/WhatsAppGateway.php` | – | meta |
| `central/app/Domain/WhatsApp/ErrorClassifier.php` | Error classifier | Maps HTTP and Meta error codes to retryable, terminal, unknown outcome, rate limited or auth failure | – | – | – | – |
| `central/app/Domain/WhatsApp/FakeGateway.php` | Fake gateway | Deterministic fake for tests and staging dry-run | – | `central/app/Domain/WhatsApp/WhatsAppGateway.php` | – | – |
| `central/app/Domain/Contacts/PhoneNormalizer.php` | Phone normalizer | E.164 from raw phone + ISO country; wa_id form | – | – | – | – |
| `central/app/Domain/Contacts/DirectoryUpserter.php` | Directory upserter | Upserts `whmcs_clients` from event snapshots when the hash changed | – | `central/app/Domain/Contacts/PhoneNormalizer.php` | – | centraldb |
| `central/app/Domain/Contacts/ContactMatcher.php` | Contact matcher | Matches wa_id to clients within allowed installations; matched, unmatched or ambiguous | – | – | – | centraldb |
| `central/app/Domain/Conversations/ConversationService.php` | Conversation service | Find-or-create, append message, unread counters, scoped queries, search | – | `central/app/Domain/Admin/ConversationPolicy.php` | – | centraldb |
| `central/app/Domain/Conversations/CustomerServiceWindow.php` | Window calculator | Open or closed and expiry from last_inbound_at | – | – | – | – |
| `central/app/Domain/Conversations/MessageStatusMachine.php` | Status machine | Allowed transitions and rank guard (§7.2) | – | – | – | – |
| `central/app/Domain/Outbound/OutboundSender.php` | Outbound sender | Lease claim, limit guard, gateway send, unknown-outcome protocol, backoff | – | `central/app/Domain/WhatsApp/WhatsAppGateway.php`, `central/app/Domain/Notifications/MessagingLimitGuard.php`, `central/app/Domain/Conversations/MessageStatusMachine.php` | – | meta, centraldb |
| `central/app/Domain/Webhooks/WebhookProcessor.php` | Webhook processor | Claims stored deliveries; fans out to handlers per change field | – | `central/app/Domain/Webhooks/InboundMessageHandler.php`, `central/app/Domain/Webhooks/StatusHandler.php`, `central/app/Domain/Webhooks/TemplateStatusHandler.php` | – | centraldb |
| `central/app/Domain/Webhooks/InboundMessageHandler.php` | Inbound handler | Dedupe by wamid, route by phone_number_id, match contact, store message, window, unread, STOP keyword | – | `central/app/Domain/Contacts/ContactMatcher.php`, `central/app/Domain/Conversations/ConversationService.php`, `central/app/Domain/Webhooks/MediaFetcher.php` | – | centraldb |
| `central/app/Domain/Webhooks/StatusHandler.php` | Status handler | Records status events and applies the rank guard; resolves unknown sends via callback data | – | `central/app/Domain/Conversations/MessageStatusMachine.php` | – | centraldb |
| `central/app/Domain/Webhooks/TemplateStatusHandler.php` | Template status handler | Updates template status and quality; disables affected rules on pause or disable and alerts | – | – | – | centraldb |
| `central/app/Domain/Webhooks/MediaFetcher.php` | Media fetcher | Resolves media id to URL, downloads with the bearer token, size cap, stores outside the docroot | – | `central/app/Domain/WhatsApp/CloudApiGateway.php` | – | meta, mediastore |
| `central/app/Domain/Monitoring/HealthSnapshot.php` | Health snapshot | Aggregates heartbeats, queue depths, error rates, last run, Meta status | – | – | – | centraldb |
| `central/app/Domain/Monitoring/AlertEvaluator.php` | Alert evaluator | Evaluates §9.3 alerts and emails ops, de-duplicated per hour | – | `central/app/Domain/Monitoring/HealthSnapshot.php` | – | mail, centraldb |
| `central/app/Domain/Audit/Audit.php` | Audit recorder | Append-only audit entries | – | – | – | centraldb |
| `central/app/Console/Commands/RunCommand.php` | Runner | GET_LOCK, 45 s budget; drains events, then webhooks, then outbound, then media, then unknown-outcome sweeps; heartbeat | – | `central/app/Domain/Events/EventProcessor.php`, `central/app/Domain/Webhooks/WebhookProcessor.php`, `central/app/Domain/Outbound/OutboundSender.php`, `central/app/Domain/Monitoring/AlertEvaluator.php` | – | centraldb |
| `central/app/Console/Commands/DoctorCommand.php` | Doctor | Runtime self-check (DB, storage, Meta token, cron recency) | – | `central/app/Domain/WhatsApp/CloudApiGateway.php` | – | meta, centraldb |
| `central/app/Console/Commands/BackupCommand.php` | Backup | mysqldump, gzip, encrypt, rotate, copy off-site | – | – | – | centraldb, offsite |
| `central/app/Console/Commands/PruneCommand.php` | Prune | Retention deletes in small batches | – | – | – | centraldb, mediastore |
| `central/database/migrations/2026_12_16_000001_create_core_tables.php` | Core schema | All tables in §7.1 | – | – | – | centraldb |
| `central/tests/Feature/EventIngestionTest.php` | Ingestion tests | Signature, replay, dedupe, partial batch | – | `central/app/Http/Controllers/Api/EventController.php` | POST /api/v1/events | – |
| `central/tests/Feature/WebhookTest.php` | Webhook tests | Handshake, bad signature, duplicate, out-of-order, routing | – | `central/app/Http/Controllers/Webhook/MetaWebhookController.php` | GET /webhooks/meta, POST /webhooks/meta | – |
| `central/tests/Feature/IsolationTest.php` | Isolation tests | An agent of installation 1 can't read, reply to or link anything of installation 2 | – | `central/app/Domain/Admin/ConversationPolicy.php` | GET /conversations/{id}, POST /conversations/{id}/messages | – |
| `central/tests/Unit/OutboundSenderTest.php` | Sender tests | Lease, concurrency, unknown outcome, backoff, limit guard | – | `central/app/Domain/Outbound/OutboundSender.php` | – | – |
| `central/.env.example` | Env template | All variables in §10.4 | – | – | – | – |
| `deploy/deploy.sh` | Deploy script | Upload release, migrate, switch symlink, smoke test, rollback | – | – | GET /api/v1/status | – |
| `deploy/cron.txt` | Cron lines | Exact cPanel cron entries for the central app and the addon | – | – | – | – |
| `.github/workflows/ci.yml` | CI | Lint, tests and the build artifact for both packages | – | – | – | – |

## 6. Key Flows

### 6.1 Outbound notification (WHMCS event to client WhatsApp)
```mermaid
sequenceDiagram
  participant H as addon.capture
  participant O as addon.outbox
  participant D as addon.dispatch
  participant A as central.api
  participant E as central.events
  participant N as central.notifications
  participant S as central.outbound
  participant M as meta
  H->>O: INSERT IGNORE envelope (event_key unique)
  Note over H: hook returns immediately, no network
  D->>O: claim pending batch (GET_LOCK, max 50)
  D->>A: POST /api/v1/events (HMAC, timestamp, nonce)
  A->>E: validate + INSERT IGNORE (installation, event_key)
  alt accepted or duplicate
    A-->>D: 200 per-event results
    D->>O: mark accepted
  else central down / timeout
    D->>O: attempts+1, next_attempt_at = backoff
  end
  E->>N: runner claims event, plan
  N->>N: rule enabled? recipient? consent? template approved?
  alt eligible
    N->>S: INSERT message queued (unique event_id+rule_id)
  else not eligible
    N->>N: record skipped with reason
  end
  S->>S: lease claim, limit guard
  S->>M: POST /{phone-number-id}/messages (template, biz_opaque_callback_data=uuid)
  alt 200 with wamid
    M-->>S: wamid
    S->>S: status accepted (not delivered)
  else timeout after request sent
    S->>S: status unknown, wait for callback up to 15 min
  else 429 / 5xx / throughput error
    S->>S: deferred with backoff
  else 4xx terminal (invalid number, template paused)
    S->>S: failed with code
  end
  M->>A: later: status webhook delivered/read/failed (§6.3)
```

### 6.2 Inbound message (client to dashboard)
```mermaid
sequenceDiagram
  participant M as meta
  participant W as central.webhooks
  participant C as central.contacts
  participant V as central.conversations
  participant U as central.dashboard
  M->>W: POST /webhooks/meta (X-Hub-Signature-256)
  alt invalid signature
    W-->>M: 401, nothing stored
  else valid
    W->>W: INSERT IGNORE webhook_events (payload_sha256)
    W-->>M: 200 (finish request)
    W->>W: process now if finish-request available, else next cron
    W->>V: skip if wamid already stored (duplicate delivery)
    W->>C: route by metadata.phone_number_id, then match wa_id
    alt exactly one client in scope
      C-->>W: matched
    else zero clients
      C-->>W: unmatched
    else several clients
      C-->>W: ambiguous, never auto-pick
    end
    W->>V: find-or-create conversation, store message, last_inbound_at, unread+1
    W->>V: media: record pending, MediaFetcher downloads within the 5 min URL life or re-resolves by id
  end
  U->>V: GET /dashboard/poll every 10 s
  V-->>U: new messages + unread counts
```

### 6.3 Delivery status update
```mermaid
sequenceDiagram
  participant M as meta
  participant W as central.webhooks
  participant V as central.conversations
  M->>W: POST /webhooks/meta statuses[] (wamid, status, errors, pricing)
  W->>V: INSERT IGNORE message_status_events (wamid, status)
  alt wamid known
    V->>V: apply rank guard: accepted lower than delivered lower than read; failed from any non-final
  else wamid unknown but biz_opaque_callback_data matches an unknown-outcome message
    V->>V: attach wamid, resolve to accepted, then apply status
  else out-of-order (read before delivered) or duplicate
    V->>V: keep the higher rank, record the event only
  end
```

### 6.4 Admin reply
```mermaid
sequenceDiagram
  participant U as central.dashboard
  participant V as central.conversations
  participant S as central.outbound
  participant M as meta
  U->>V: POST /conversations/{id}/messages (CSRF, policy check)
  V->>V: window open? free text allowed : template required
  alt window closed and free text
    V-->>U: 422 window_closed, offer templates
  else allowed
    V->>V: persist message queued (uuid)
    V->>S: send now (15 s cap)
    alt accepted
      M-->>S: wamid
      S-->>U: 201 accepted
    else timeout / 5xx
      S-->>U: 202 queued, runner retries with the unknown-outcome rule
    end
  end
```

### 6.5 Dashboard SSO from WHMCS (Later)
```mermaid
sequenceDiagram
  participant WA as addon.module
  participant SS as addon.sso
  participant AU as central.auth
  WA->>SS: admin clicks Open Inbox
  SS-->>WA: token {iss, adm, iat, exp=+60s, jti} HMAC-signed
  WA->>AU: auto-submitted POST /sso/whmcs (token in body, not URL)
  alt valid, unexpired, jti unused, admin mapped and active
    AU->>AU: consume jti, regenerate session
    AU-->>WA: 302 /inbox
  else invalid / replayed / unmapped
    AU-->>WA: 403, audit entry, link to /login
  end
```

## 7. Data Architecture

### 7.1 Data model
MySQL 8.0+ or MariaDB 10.6+, InnoDB, utf8mb4. Write it as Laravel migrations; the DDL here is the contract. Laravel's own tables (`sessions`, `cache`, `cache_locks`, `migrations`) are added by the framework and not listed.

```mermaid
erDiagram
  installations ||--o{ whatsapp_numbers : "owns (NULL = shared)"
  installations ||--o{ notification_rules : configures
  installations ||--o{ whmcs_clients : "directory of"
  installations ||--o{ whmcs_events : receives
  installations ||--o{ admin_installation_access : grants
  admins ||--o{ admin_installation_access : has
  admins ||--o{ admin_whmcs_identities : "SSO mapping"
  message_templates ||--o{ notification_rules : "used by"
  whatsapp_numbers ||--o{ conversations : "receives on"
  wa_contacts ||--o{ conversations : "talks in"
  whmcs_clients |o--o{ conversations : "linked to (same installation)"
  conversations ||--o{ messages : contains
  whmcs_events |o--o{ messages : "produces (once per rule)"
  notification_rules |o--o{ messages : "produced by"
  messages ||--o{ message_status_events : "status history"
  messages ||--o{ media : attaches
  webhook_events ||--o{ message_status_events : "source of"
```

```sql
-- ===== central DB: wagw_central =====
CREATE TABLE installations (
  id SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  public_id CHAR(26) NOT NULL UNIQUE,                 -- ULID; sent as X-WAGW-Installation
  name VARCHAR(100) NOT NULL,
  whmcs_base_url VARCHAR(255) NOT NULL,               -- profile links + External API
  signing_secret_enc TEXT NOT NULL,                   -- Laravel Crypt (APP_KEY)
  signing_secret_prev_enc TEXT NULL,                  -- accepted until prev_secret_expires_at
  prev_secret_expires_at DATETIME NULL,
  sso_secret_enc TEXT NULL,                           -- separate SSO signing key (ADR-009)
  whmcs_api_identifier_enc TEXT NULL,
  whmcs_api_secret_enc TEXT NULL,
  status ENUM('active','disabled') NOT NULL DEFAULT 'active',
  addon_version VARCHAR(20) NULL,
  outbox_backlog INT UNSIGNED NULL,
  last_heartbeat_at DATETIME NULL,
  last_event_at DATETIME NULL,
  created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL
);

CREATE TABLE whatsapp_numbers (
  id SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  phone_number_id VARCHAR(32) NOT NULL UNIQUE,        -- Meta Phone Number ID (webhook metadata.phone_number_id)
  display_phone_number VARCHAR(32) NOT NULL,
  waba_id VARCHAR(32) NOT NULL,
  installation_id SMALLINT UNSIGNED NULL,             -- NULL = shared number (ADR-007: the chosen setup)
  label VARCHAR(100) NOT NULL,
  quality_rating VARCHAR(16) NULL,
  status ENUM('active','disabled') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
  FOREIGN KEY (installation_id) REFERENCES installations(id)
);

CREATE TABLE admins (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(190) NOT NULL UNIQUE,
  name VARCHAR(120) NOT NULL,
  password_hash VARCHAR(255) NULL,                    -- NULL = SSO-only
  role ENUM('super_admin','agent') NOT NULL DEFAULT 'agent',
  status ENUM('active','disabled') NOT NULL DEFAULT 'active',
  last_login_at DATETIME NULL,
  created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL
);
CREATE TABLE admin_installation_access (
  admin_id INT UNSIGNED NOT NULL,
  installation_id SMALLINT UNSIGNED NOT NULL,
  PRIMARY KEY (admin_id, installation_id),
  FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE,
  FOREIGN KEY (installation_id) REFERENCES installations(id)
);
CREATE TABLE admin_whmcs_identities (                 -- SSO mapping, created by a super admin, never auto-provisioned
  installation_id SMALLINT UNSIGNED NOT NULL,
  whmcs_admin_id INT UNSIGNED NOT NULL,
  admin_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (installation_id, whmcs_admin_id),
  FOREIGN KEY (installation_id) REFERENCES installations(id),
  FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
);
CREATE TABLE used_nonces (
  scope ENUM('api','sso') NOT NULL,
  installation_id SMALLINT UNSIGNED NOT NULL,
  nonce VARCHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  PRIMARY KEY (scope, installation_id, nonce),
  KEY ix_nonce_exp (expires_at)
);

CREATE TABLE message_templates (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  waba_id VARCHAR(32) NOT NULL,
  meta_template_id VARCHAR(32) NOT NULL,
  name VARCHAR(512) NOT NULL,
  language VARCHAR(16) NOT NULL,
  category ENUM('UTILITY','MARKETING','AUTHENTICATION') NOT NULL,
  meta_status VARCHAR(32) NOT NULL,                   -- APPROVED, PAUSED, DISABLED, ...
  quality VARCHAR(32) NULL,
  param_style ENUM('positional','named') NOT NULL,
  components_json JSON NOT NULL,
  synced_at DATETIME NOT NULL,
  UNIQUE KEY uq_tpl (waba_id, name, language)
);

CREATE TABLE notification_rules (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  installation_id SMALLINT UNSIGNED NOT NULL,
  event_type VARCHAR(48) NOT NULL,                    -- §8.2 catalog
  enabled TINYINT(1) NOT NULL DEFAULT 0,              -- every rule ships disabled
  template_id INT UNSIGNED NULL,
  param_map JSON NOT NULL,                            -- ["client.first_name","invoice.number",...] or {"name":"path"}
  recipient_policy ENUM('whatsapp_field_then_phone','whatsapp_field_only','phone_only') NOT NULL DEFAULT 'whatsapp_field_then_phone',
  consent_required TINYINT(1) NOT NULL DEFAULT 1,
  priority TINYINT UNSIGNED NOT NULL DEFAULT 5,       -- 1 highest (payment confirmations) .. 9 lowest
  updated_by INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_rule (installation_id, event_type),
  FOREIGN KEY (installation_id) REFERENCES installations(id),
  FOREIGN KEY (template_id) REFERENCES message_templates(id)
);

CREATE TABLE whmcs_clients (                          -- contact directory snapshot, NOT a CRM
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  installation_id SMALLINT UNSIGNED NOT NULL,
  whmcs_client_id INT UNSIGNED NOT NULL,
  first_name VARCHAR(100) NOT NULL, last_name VARCHAR(100) NOT NULL,
  company VARCHAR(190) NULL,
  email VARCHAR(190) NOT NULL,
  country CHAR(2) NULL,
  phone_raw VARCHAR(64) NULL,
  phone_e164 VARCHAR(20) NULL,
  whatsapp_e164 VARCHAR(20) NULL,                     -- from the WhatsApp custom field
  whatsapp_consent ENUM('granted','denied','unknown') NOT NULL DEFAULT 'unknown',
  consent_updated_at DATETIME NULL,
  client_status VARCHAR(16) NOT NULL,                 -- Active / Inactive / Closed
  snapshot_hash CHAR(40) NOT NULL,
  synced_at DATETIME NOT NULL,
  UNIQUE KEY uq_client (installation_id, whmcs_client_id),
  UNIQUE KEY uq_inst_id (installation_id, id),          -- target of composite FK from conversations
  KEY ix_phone (installation_id, phone_e164),
  KEY ix_wa (installation_id, whatsapp_e164),
  KEY ix_email (installation_id, email),
  FULLTEXT KEY ft_name (first_name, last_name, company, email),
  FOREIGN KEY (installation_id) REFERENCES installations(id)
);

CREATE TABLE wa_contacts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  wa_id VARCHAR(32) NULL UNIQUE,                      -- digits, as in webhook contacts[].wa_id
  bsuid VARCHAR(64) NULL UNIQUE,                      -- business-scoped user id when Meta sends one [VERIFY]
  profile_name VARCHAR(190) NULL,
  created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL
);

CREATE TABLE conversations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  whatsapp_number_id SMALLINT UNSIGNED NOT NULL,
  wa_contact_id BIGINT UNSIGNED NOT NULL,
  installation_id SMALLINT UNSIGNED NULL,             -- NULL = unmatched, or a client of both installations (ADR-007)
  whmcs_client_ref_id BIGINT UNSIGNED NULL,
  match_status ENUM('matched','unmatched','ambiguous','manual') NOT NULL,
  last_inbound_at DATETIME NULL,                      -- customer service window anchor
  last_message_at DATETIME NOT NULL,
  last_message_preview VARCHAR(160) NULL,
  unread_count INT UNSIGNED NOT NULL DEFAULT 0,
  opted_out_at DATETIME NULL,                         -- STOP received on this number
  archived_at DATETIME NULL,
  created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_conv (whatsapp_number_id, wa_contact_id),
  KEY ix_inbox (installation_id, archived_at, last_message_at),
  KEY ix_unread (installation_id, unread_count),
  KEY ix_poll (installation_id, updated_at),         -- dashboard poll cursor (§9.4)
  KEY ix_match (match_status),
  FOREIGN KEY (whatsapp_number_id) REFERENCES whatsapp_numbers(id),
  FOREIGN KEY (wa_contact_id) REFERENCES wa_contacts(id),
  FOREIGN KEY (installation_id) REFERENCES installations(id),
  FOREIGN KEY (installation_id, whmcs_client_ref_id) REFERENCES whmcs_clients(installation_id, id)  -- isolation at DB level
);

CREATE TABLE whmcs_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  installation_id SMALLINT UNSIGNED NOT NULL,
  event_key VARCHAR(191) NOT NULL,
  event_type VARCHAR(48) NOT NULL,
  schema_version TINYINT UNSIGNED NOT NULL,
  occurred_at DATETIME NOT NULL,
  payload JSON NOT NULL,
  status ENUM('received','processing','processed','ignored','failed','dead') NOT NULL DEFAULT 'received',
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_at DATETIME NOT NULL,
  claim_token CHAR(26) NULL, claimed_until DATETIME NULL,
  last_error VARCHAR(255) NULL,
  received_at DATETIME NOT NULL, processed_at DATETIME NULL,
  UNIQUE KEY uq_event (installation_id, event_key),
  KEY ix_work (status, next_attempt_at),
  FOREIGN KEY (installation_id) REFERENCES installations(id)
);

CREATE TABLE messages (                               -- also the outbound queue
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid CHAR(36) NOT NULL UNIQUE,                      -- sent as biz_opaque_callback_data
  conversation_id BIGINT UNSIGNED NOT NULL,
  installation_id SMALLINT UNSIGNED NULL,             -- denormalized for scoping
  direction ENUM('in','out') NOT NULL,
  kind ENUM('notification','reply','inbound') NOT NULL,
  type ENUM('text','template','image','document','audio','video','sticker','location','interactive','reaction','unsupported') NOT NULL,
  body TEXT NULL,
  template_id INT UNSIGNED NULL,
  template_params JSON NULL,
  wamid VARCHAR(128) NULL UNIQUE,
  status ENUM('queued','deferred','sending','unknown','accepted','delivered','read','failed','skipped','received') NOT NULL,
  status_rank TINYINT UNSIGNED NOT NULL,              -- see §7.2
  skip_reason VARCHAR(64) NULL,                       -- no_consent, no_recipient, invalid_number, rule_disabled, template_not_approved, missing_param, opted_out
  priority TINYINT UNSIGNED NOT NULL DEFAULT 5,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_at DATETIME NULL,
  claim_token CHAR(26) NULL, claimed_until DATETIME NULL,
  whmcs_event_id BIGINT UNSIGNED NULL,
  rule_id INT UNSIGNED NULL,
  sent_by_admin_id INT UNSIGNED NULL,
  error_code INT NULL, error_title VARCHAR(255) NULL,
  created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
  accepted_at DATETIME NULL, delivered_at DATETIME NULL, read_at DATETIME NULL, failed_at DATETIME NULL,
  UNIQUE KEY uq_event_rule (whmcs_event_id, rule_id),          -- one notification per event per rule
  KEY ix_queue (status, next_attempt_at, priority),
  KEY ix_thread (conversation_id, id),
  KEY ix_inst_created (installation_id, created_at),
  FULLTEXT KEY ft_body (body),
  FOREIGN KEY (conversation_id) REFERENCES conversations(id),
  FOREIGN KEY (whmcs_event_id) REFERENCES whmcs_events(id),
  FOREIGN KEY (rule_id) REFERENCES notification_rules(id),
  FOREIGN KEY (template_id) REFERENCES message_templates(id),
  FOREIGN KEY (sent_by_admin_id) REFERENCES admins(id)
);

CREATE TABLE message_status_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  message_id BIGINT UNSIGNED NULL,
  wamid VARCHAR(128) NOT NULL,
  status VARCHAR(16) NOT NULL,
  occurred_at DATETIME NOT NULL,
  error_code INT NULL,
  pricing_category VARCHAR(32) NULL, billable TINYINT(1) NULL,
  webhook_event_id BIGINT UNSIGNED NOT NULL,
  UNIQUE KEY uq_status (wamid, status),
  KEY ix_msg (message_id)
);

CREATE TABLE media (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  message_id BIGINT UNSIGNED NOT NULL,
  meta_media_id VARCHAR(64) NOT NULL,
  mime_type VARCHAR(100) NULL, file_size BIGINT UNSIGNED NULL, sha256 CHAR(64) NULL,
  storage_path VARCHAR(255) NULL,                     -- relative to storage/app/media, never public
  status ENUM('pending','stored','too_large','failed','expired') NOT NULL DEFAULT 'pending',
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_media (message_id, meta_media_id),
  KEY ix_media_work (status),
  FOREIGN KEY (message_id) REFERENCES messages(id)
);

CREATE TABLE webhook_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  payload_sha256 CHAR(64) NOT NULL UNIQUE,            -- exact-duplicate deliveries collapse here
  phone_number_id VARCHAR(32) NULL,
  payload JSON NOT NULL,
  status ENUM('received','processing','processed','failed','dead') NOT NULL DEFAULT 'received',
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_at DATETIME NOT NULL,
  claim_token CHAR(26) NULL, claimed_until DATETIME NULL,
  last_error VARCHAR(255) NULL,
  received_at DATETIME NOT NULL, processed_at DATETIME NULL,
  KEY ix_work (status, next_attempt_at)
);

CREATE TABLE audit_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  admin_id INT UNSIGNED NULL,
  installation_id SMALLINT UNSIGNED NULL,
  action VARCHAR(64) NOT NULL,                        -- login, sso_login, reply_sent, contact_linked, rule_changed, secret_rotated, retry_requested
  subject_type VARCHAR(48) NULL, subject_id BIGINT UNSIGNED NULL,
  meta JSON NULL,                                     -- no message bodies, no secrets
  ip VARCHAR(45) NULL,                                -- text form, portable across MySQL/SQLite
  created_at DATETIME NOT NULL,
  KEY ix_audit (installation_id, created_at)
);

CREATE TABLE system_status (
  `key` VARCHAR(64) PRIMARY KEY,                      -- runner.last_success, meta.last_ok, meta.token_error, ...
  value JSON NOT NULL,
  updated_at DATETIME NOT NULL
);

-- ===== each WHMCS DB (created by wagw_activate) =====
CREATE TABLE mod_wagw_outbox (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_key VARCHAR(191) NOT NULL UNIQUE,
  event_type VARCHAR(48) NOT NULL,
  payload MEDIUMTEXT NOT NULL,                        -- JSON envelope (§8.2)
  status ENUM('pending','accepted','rejected') NOT NULL DEFAULT 'pending',
  attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_at DATETIME NOT NULL,
  last_error VARCHAR(255) NULL,
  created_at DATETIME NOT NULL, accepted_at DATETIME NULL,
  KEY ix_work (status, next_attempt_at)
);
CREATE TABLE mod_wagw_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  level ENUM('debug','info','warning','error') NOT NULL,
  message VARCHAR(255) NOT NULL,
  context TEXT NULL,                                  -- no PII beyond IDs
  created_at DATETIME NOT NULL,
  KEY ix_log (created_at)
);
```

Tables from the brief that were merged or dropped (pushback, ADR-002):
- `outbound_queue` became `messages` rows in `queued`, `deferred` or `sending`. One row per message avoids syncing two tables.
- `api_credentials` became encrypted columns on `installations`.
- `contact_identities` became `whmcs_clients` (the phone and WhatsApp numbers WHMCS knows) plus `wa_contacts` (the identities WhatsApp gives us), with `conversations` linking them.
- `message_statuses` became `messages.status` (current state) plus `message_status_events` (history).

The database has 17 tables plus Laravel's own, against 14 in the brief. The extras are justified: SSO mapping, nonces, media, `system_status` and the `whmcs_events` intake.

### 7.2 State machines

**Outbound message** (`messages.direction = 'out'`)
```mermaid
stateDiagram-v2
  [*] --> queued
  [*] --> skipped
  queued --> sending
  deferred --> sending
  sending --> accepted
  sending --> deferred
  sending --> failed
  sending --> unknown
  unknown --> accepted
  unknown --> queued
  accepted --> delivered
  accepted --> read
  delivered --> read
  accepted --> failed
  delivered --> failed
  queued --> skipped
```
| From | To | Trigger | Rank after |
|---|---|---|---|
| (new) | queued / skipped | Planner or reply | 0 |
| queued, deferred | sending | Lease claimed | 1 |
| sending | accepted | 200 with wamid | 2 |
| sending | deferred | 429, 5xx, throughput or messaging-limit error, network error before send; attempts below 8 | 0 |
| sending | failed | Terminal 4xx or attempts exhausted | 9 (final) |
| sending | unknown | Read timeout after the request was written | 1 |
| unknown | accepted | Status webhook with matching biz_opaque_callback_data | 2 |
| unknown | queued | No callback within 15 min; at most once per message | 0 |
| accepted | delivered / read | Status webhook | 3 / 4 |
| accepted, delivered | failed | Status webhook `failed` | 9 |

The rule is enforced in `MessageStatusMachine`. Every update is `UPDATE … WHERE id = ? AND status_rank < :new_rank`, except `failed`, which is allowed from any non-final state. A late `delivered` after `read` changes nothing. Backoff: 1, 2, 4, 8, 16, 32, 64 and 128 min plus jitter, with at most 8 attempts.

**WHMCS event** (`whmcs_events`): `received → processing → processed | ignored | failed`; `failed → processing` while attempts are below 5; then `dead`. A lease expiry returns `processing` to `received`.

**Webhook delivery** (`webhook_events`): `received → processing → processed | failed`; `failed → processing` while attempts are below 5; then `dead`.

**Addon outbox** (`mod_wagw_outbox`): `pending → accepted | rejected`. Delivery failure keeps it `pending` with `next_attempt_at` set by backoff (1 min doubling to a 60 min cap; never gives up; alert after 24 h pending).

**Conversation match**: `unmatched | ambiguous → manual` (admin link) and `matched ↔ manual`. An automatic re-match never overwrites `manual`.

### 7.3 Data ownership and consistency
- **WHMCS owns** clients, invoices, services, domains and tickets. The central app keeps only a *directory snapshot* (`whmcs_clients`), updated from the client snapshot inside every event and from the backfill. It is eventually consistent; `synced_at` shows its age. Panels fetch the live data (5-min cache).
- **The central app owns** rules, templates (mirrored from Meta), conversations, messages, statuses, admins and audit.
- **Meta owns** template approval status and quality, delivery truth, and media binaries until we download them.
- **Installation isolation** is enforced at three levels:
  1. Every scoped table carries `installation_id`.
  2. The composite FK on `conversations` stops linking a client from another installation.
  3. Every dashboard query goes through `ConversationService` scoped by `Admin::visibleInstallationIds()`, with `ConversationPolicy` on each record.

### 7.4 Caching strategy
| Key pattern | Value | TTL | Invalidation trigger | Fallback on miss |
|---|---|---|---|---|
| `whmcs:{installation}:client:{id}:panel` | Services, domains and unpaid invoices JSON | 5 min | Manual refresh button; events for that client | Live External API call (10 s timeout); on failure show "WHMCS unreachable" plus directory data |
| `meta:templates:{waba}` | Not cached: the DB table *is* the cache | – | Daily sync plus template status webhook | DB |
| `dashboard:unread:{admin}` | Not cached; indexed query | – | – | – |

Cache store: Laravel `database` driver. No Redis.

### 7.5 Migrations
Laravel migrations in `central/database/migrations`. The deploy script runs `php artisan migrate --force` after the backup step and before the symlink switch. Rules:
- Additive first, with zero downtime: expand, backfill in batches of 1,000 from the runner, switch, then contract in a later release.
- Never rename or drop a column that the previous release reads.

Addon schema changes go through `wagw_upgrade()` with version checks. They must be idempotent, because WHMCS may call upgrade more than once `[VERIFY]`.

### 7.6 Retention, archival, deletion
`wagw:prune` runs daily at 03:30 and deletes in batches of 1,000 with a 50 ms sleep between them:
- `webhook_events` older than 30 days
- `whmcs_events` payloads older than 90 days (the row is kept, `payload` replaced by `{}`)
- `used_nonces` past `expires_at`
- media files and rows older than 1 year (the message row is kept, media marked `expired`)
- `messages` older than 3 years `[ASSUMPTION]`
- `audit_logs` older than 2 years

The addon prunes `accepted` outbox rows older than 30 days and log rows older than 90 days in the dispatcher.

Erasure request: a super-admin action deletes a WA contact's conversations, messages and media and writes an audit entry. That action is Later, pending the data-protection decision `[OPEN]`.

## 8. Interfaces and Contracts

### 8.1 Internal / public APIs
| Method | Path | Handler file | Access | Who / why public | Purpose |
|---|---|---|---|---|---|
| POST | /api/v1/events | `central/app/Http/Controllers/Api/EventController.php` | internal | WHMCS addon, HMAC per installation | Submit up to 50 event envelopes |
| POST | /api/v1/heartbeat | `central/app/Http/Controllers/Api/HeartbeatController.php` | internal | WHMCS addon | Liveness, addon version, outbox backlog |
| GET | /api/v1/status | `central/app/Http/Controllers/Api/StatusController.php` | internal | WHMCS addon | Connection test (installation name, server time, clock skew) |
| GET | /api/v1/stats | `central/app/Http/Controllers/Api/StatusController.php` | internal | WHMCS addon | Unread and unmatched counts for this installation |
| GET | /webhooks/meta | `central/app/Http/Controllers/Webhook/MetaWebhookController.php` | webhook | Meta, proves itself with the verify token | Subscription handshake |
| POST | /webhooks/meta | `central/app/Http/Controllers/Webhook/MetaWebhookController.php` | webhook | Meta, proves itself with X-Hub-Signature-256 | Messages, statuses, template updates |
| GET | /login | `central/app/Http/Controllers/Auth/LoginController.php` | public | Anyone must be able to reach the login form | Login page |
| GET | /login/network | `central/app/Http/Controllers/Auth/LoginController.php` | public | Shown on the login form; returns only the caller's own network name; throttled 20/min | Provider name of the caller's IP (ADR-016) |
| POST | /login | `central/app/Http/Controllers/Auth/LoginController.php` | public | Must be open to log in; throttled 5/min per IP+email, lockout after 10 failures, audited | Start session |
| POST | /logout | `central/app/Http/Controllers/Auth/LoginController.php` | signed-in | Any logged-in admin | End session |
| POST | /sso/whmcs | `central/app/Http/Controllers/Auth/SsoController.php` | public | Arrives from the WHMCS admin browser before any session exists; protected by a signed, 60 s, single-use token and a 10/min per IP throttle | SSO login |
| GET | /inbox | `central/app/Http/Controllers/Dashboard/InboxController.php` | team | Admins, scoped to their installations | Conversation list |
| GET | /dashboard/poll | `central/app/Http/Controllers/Dashboard/PollController.php` | team | Admins, scoped | Incremental changes since cursor |
| GET | /conversations/{id} | `central/app/Http/Controllers/Dashboard/ConversationController.php` | team | Admins with access to the conversation's installation | Thread view |
| POST | /conversations/{id}/messages | `central/app/Http/Controllers/Dashboard/ReplyController.php` | team | Same, with CSRF | Send reply |
| POST | /conversations/{id}/state | `central/app/Http/Controllers/Dashboard/ConversationController.php` | team | Same | read / unread / archive / unarchive |
| POST | /conversations/{id}/link | `central/app/Http/Controllers/Dashboard/ContactLinkController.php` | team | Same; the target client must be in an installation the admin can see | Link or unlink a WHMCS client |
| GET | /clients/search | `central/app/Http/Controllers/Dashboard/ContactLinkController.php` | team | Admins, scoped | Search clients to link |
| GET | /conversations/{id}/customer | `central/app/Http/Controllers/Dashboard/CustomerPanelController.php` | team | Same | Customer panel data |
| GET | /media/{id} | `central/app/Http/Controllers/Dashboard/MediaController.php` | team | Same (policy via the message's conversation) | Download media |
| GET | /notifications | `central/app/Http/Controllers/Dashboard/NotificationController.php` | team | Admins, scoped | Notification history and failures |
| POST | /notifications/{id}/retry | `central/app/Http/Controllers/Dashboard/NotificationController.php` | team | Admins, scoped; only `failed` with a retryable code or `deferred` | Requeue |
| GET | /monitoring | `central/app/Http/Controllers/Dashboard/MonitoringController.php` | team | Admins, scoped figures; super admins see all | Health page |
| GET | /settings/rules | `central/app/Http/Controllers/Settings/RuleController.php` | team | super_admin | Rules |
| POST | /settings/rules/{id} | `central/app/Http/Controllers/Settings/RuleController.php` | team | super_admin | Update rule |
| GET | /settings/templates | `central/app/Http/Controllers/Settings/TemplateController.php` | team | super_admin | Templates |
| POST | /settings/templates/sync | `central/app/Http/Controllers/Settings/TemplateController.php` | team | super_admin | Sync from Meta now |
| POST | /settings/templates/{id} | `central/app/Http/Controllers/Settings/TemplateController.php` | team | super_admin | Save param map |
| GET | /settings/installations | `central/app/Http/Controllers/Settings/InstallationController.php` | team | super_admin | Installations and numbers |
| POST | /settings/installations/{id}/rotate-secret | `central/app/Http/Controllers/Settings/InstallationController.php` | team | super_admin; the new secret is shown once; the old one stays valid 24 h | Rotate signing secret |
| GET | /settings/admins | `central/app/Http/Controllers/Settings/AdminController.php` | team | super_admin | Admin list |
| POST | /settings/admins | `central/app/Http/Controllers/Settings/AdminController.php` | team | super_admin | Create or update admin, access and SSO mapping |

The brief's "submit outgoing notification", "notification status" and "synchronise customer details" endpoints for WHMCS are intentionally **not** separate. WHMCS submits *events*, the central app decides what to send, and client sync rides on event snapshots plus `client.upserted` backfill events. This keeps one source of truth for rules (ADR-004).

```yaml
openapi: 3.1.0
info: { title: wagw central API, version: 1.0.0 }
components:
  securitySchemes:
    wagwHmac:
      type: apiKey
      in: header
      name: X-WAGW-Signature
      description: >
        hex(HMAC-SHA256(secret, X-WAGW-Timestamp + "\n" + X-WAGW-Nonce + "\n" + METHOD + "\n" + path + "\n" + hex(SHA256(raw_body)))).
        Also required: X-WAGW-Installation (public_id), X-WAGW-Timestamp (unix seconds, ±300 s), X-WAGW-Nonce (32 hex, single use for 10 min).
  schemas:
    Error:
      type: object
      required: [error]
      properties:
        error: { type: object, required: [code, message], properties: { code: { type: string }, message: { type: string }, request_id: { type: string } } }
    EventResult:
      type: object
      required: [event_key, result]
      properties:
        event_key: { type: string }
        result: { enum: [accepted, duplicate, rejected] }
        reason: { type: string, description: "present when rejected; permanent, do not retry" }
paths:
  /api/v1/events:
    post:
      security: [{ wagwHmac: [] }]
      requestBody:
        required: true
        content:
          application/json:
            schema:
              type: object
              required: [events]
              properties:
                events: { type: array, minItems: 1, maxItems: 50, items: { $ref: "#/components/schemas/EventEnvelope" } }
      responses:
        "200": { description: per-event results; addon marks accepted+duplicate as accepted, rejected as rejected, content: { application/json: { schema: { type: object, properties: { results: { type: array, items: { $ref: "#/components/schemas/EventResult" } } } } } } }
        "401": { description: bad signature / unknown installation / stale timestamp / reused nonce, content: { application/json: { schema: { $ref: "#/components/schemas/Error" } } } }
        "413": { description: batch too large }
        "429": { description: throttled (600/min per installation); retry after Retry-After }
        "503": { description: maintenance; retry later }
  /conversations/{id}/messages:
    post:
      description: Session auth + CSRF (X-CSRF-TOKEN). Server enforces the customer service window.
      requestBody:
        content:
          application/json:
            schema:
              oneOf:
                - { type: object, required: [type, text], properties: { type: { const: text }, text: { type: string, maxLength: 4096 } } }
                - { type: object, required: [type, template_id, params], properties: { type: { const: template }, template_id: { type: integer }, params: { type: object } } }
      responses:
        "201": { description: accepted by Meta; body has message uuid + wamid }
        "202": { description: persisted and queued (Meta slow or down) }
        "403": { description: no access to this installation }
        "409": { description: conversation opted out }
        "422": { description: "window_closed | template_not_approved | missing_param" }
```

### 8.2 Events and messages

**Event envelope** (addon to central; one JSON Schema per `event_type` in `central/app/Domain/Events/EventSchema.php`):
```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "title": "wagw.event.v1",
  "type": "object",
  "required": ["event_key", "event_type", "schema_version", "occurred_at", "client", "subject"],
  "properties": {
    "event_key": { "type": "string", "maxLength": 191 },
    "event_type": { "enum": ["client.created", "client.upserted", "invoice.created", "invoice.reminder", "invoice.overdue", "invoice.paid", "payment.failed", "service.activated", "service.suspended", "service.unsuspended", "service.terminated", "domain.registered", "domain.renewed", "domain.expiry_reminder", "ticket.replied"] },
    "schema_version": { "const": 1 },
    "occurred_at": { "type": "string", "format": "date-time" },
    "client": {
      "type": "object",
      "required": ["id", "first_name", "last_name", "email", "status"],
      "properties": {
        "id": { "type": "integer" }, "first_name": { "type": "string" }, "last_name": { "type": "string" },
        "company": { "type": ["string", "null"] }, "email": { "type": "string" }, "country": { "type": ["string", "null"], "maxLength": 2 },
        "phone_raw": { "type": ["string", "null"] }, "whatsapp_raw": { "type": ["string", "null"] },
        "whatsapp_consent": { "enum": ["granted", "denied", "unknown"] }, "status": { "type": "string" }
      },
      "additionalProperties": false
    },
    "subject": {
      "type": "object",
      "description": "Type-specific, allowlisted. Money is {minor:int, currency:ISO4217, formatted:string}. Never passwords, card data, API keys or ticket bodies.",
      "properties": {
        "invoice": { "type": "object", "properties": { "id": {"type":"integer"}, "number": {"type":"string"}, "total": {"$ref":"#/$defs/money"}, "balance": {"$ref":"#/$defs/money"}, "due_date": {"type":"string","format":"date"}, "reminder_type": {"type":"string"} } },
        "service": { "type": "object", "properties": { "id": {"type":"integer"}, "product_name": {"type":"string"}, "domain": {"type":["string","null"]}, "next_due_date": {"type":["string","null"]} } },
        "domain": { "type": "object", "properties": { "id": {"type":"integer"}, "name": {"type":"string"}, "expiry_date": {"type":["string","null"]} } },
        "ticket": { "type": "object", "properties": { "id": {"type":"integer"}, "tid": {"type":"string"}, "subject": {"type":"string"}, "department": {"type":"string"} } },
        "payment": { "type": "object", "properties": { "invoice_id": {"type":"integer"}, "reference": {"type":["string","null"]}, "amount": {"$ref":"#/$defs/money"} } }
      },
      "additionalProperties": false
    }
  },
  "$defs": { "money": { "type": "object", "required": ["minor", "currency", "formatted"], "properties": { "minor": {"type":"integer"}, "currency": {"type":"string","pattern":"^[A-Z]{3}$"}, "formatted": {"type":"string"} } } },
  "additionalProperties": false
}
```

**Event catalog and capture points.** Hook names were checked against developers.whmcs.com hook reference on 2026-12-16 unless marked.
| event_type | Captured from | event_key (dedupe) | Default rule |
|---|---|---|---|
| client.created | `ClientAdd` | `client.created:{userid}` | disabled (welcome; may be classed MARKETING by Meta `[VERIFY]`) |
| client.upserted | `ClientAdd`, `ClientEdit`, addon backfill | `client.upserted:{userid}:{sha1(snapshot)}` | never sends; directory only |
| invoice.created | `InvoiceCreated` (fires after the invoice leaves Draft; **not** `InvoiceCreation`) | `invoice.created:{invoiceid}` | disabled |
| invoice.reminder | `InvoicePaymentReminder` where type is a pre-due reminder `[VERIFY type values]` | `invoice.reminder:{invoiceid}:{type}:{Y-m-d}` | disabled |
| invoice.overdue | `InvoicePaymentReminder` where type is an overdue notice `[VERIFY type values]`; there is **no** dedicated overdue hook | `invoice.overdue:{invoiceid}:{type}` | disabled |
| invoice.paid | `InvoicePaid` | `invoice.paid:{invoiceid}` | disabled |
| payment.failed | `EmailPreSend` with `messagename` in the configurable list (default "Credit Card Payment Failed" `[VERIFY]`); there is **no** payment-failed hook | `payment.failed:{relid}:{Y-m-d}` | disabled |
| service.activated | `AfterModuleCreate` | `service.activated:{serviceid}` | disabled |
| service.suspended | `AfterModuleSuspend` | `service.suspended:{serviceid}:{Y-m-d}` | disabled |
| service.unsuspended | `AfterModuleUnsuspend` | `service.unsuspended:{serviceid}:{Y-m-d}` | disabled |
| service.terminated | `AfterModuleTerminate` | `service.terminated:{serviceid}` | disabled |
| domain.registered | `AfterRegistrarRegistration` `[VERIFY params]` | `domain.registered:{domainid}` | disabled |
| domain.renewed | `AfterRegistrarRenewal` `[VERIFY params]` | `domain.renewed:{domainid}:{new_expiry}` | disabled |
| domain.expiry_reminder | `EmailPreSend` with `messagename` in the configurable list (default "Upcoming Domain Renewal Notice" and "Domain Expiry Notice" `[VERIFY names]`); there is **no** domain-reminder hook | `domain.expiry_reminder:{relid}:{messagename}:{Y-m-d}` | disabled |
| ticket.replied | `TicketAdminReply` | `ticket.replied:{ticketid}:{replyid}` | disabled |

Whether the `AfterModule*` hooks fire for cron-driven suspensions is not documented `[VERIFY on staging]`. If they don't, fall back to `EmailPreSend` on the "Service Suspension Notification" email.

`EmailPreSend` is used **read-only**: it never returns `abortsend` and never adds merge fields. It reads only the allowlisted keys from `mergefields`, then calls `Outbox::record()`.

Delivery guarantee: at-least-once from addon to central, effectively once per `(installation, event_key)` in central, and once per `(event, rule)` toward Meta, except in the unknown-outcome case (ADR-006). Ordering is not guaranteed and not needed: each event is self-contained. Versioning: `schema_version` is bumped only for breaking changes; the central app accepts N and N-1.

**Meta webhook** (inbound, consumed): `entry[].changes[].field` is one of `messages` (with `value.messages[]` and/or `value.statuses[]`, `value.metadata.phone_number_id`, `value.contacts[].wa_id`) or `message_template_status_update`. These are parsed by tolerant readers: unknown fields are ignored and unknown message types are stored as `unsupported`.

### 8.3 External integrations
| Provider | Purpose | Auth | Rate limits | Webhooks (signing, retries) | Idempotency | Sandbox | Docs (date read) |
|---|---|---|---|---|---|---|---|
| Meta WhatsApp Cloud API | Send template, text and media; media fetch; template list; phone info | System user access token (`whatsapp_business_messaging`, `whatsapp_business_management`, `business_management`); Bearer header | 80 msg/s per number by default; messaging limit 250 → 2,000 → 10K → 100K → unlimited unique users per rolling 24 h, **per business portfolio** shared by all numbers; template creation 100/h | GET handshake with `hub.mode`, `hub.verify_token`, `hub.challenge` (echo challenge). POST signed with `X-Hub-Signature-256: sha256=` HMAC-SHA256 of the payload with the App Secret. Retries with exponential backoff up to 7 days `[VERIFY: generic Graph page says 36 h]`. Duplicates possible. No ordering guarantee. Up to 1,000 updates per batch | **None on send.** Use `biz_opaque_callback_data` for correlation (ADR-006) | Test number from the Meta app dashboard `[VERIFY]` | developers.facebook.com: webhooks getting-started, cloud-api webhooks components, send-messages, status webhook reference, throughput, messaging-limits, media, access-tokens, pricing, template fundamentals, all read 2026-12-16 |
| WHMCS (hooks, inside the addon) | Event capture | n/a (in-process) | n/a | n/a | event_key + outbox UNIQUE | Staging WHMCS (dev license `[VERIFY]`) | developers.whmcs.com hooks-reference (client, invoices-and-quotes, module, domain, ticket, cron, everything-else), read 2026-12-16 |
| WHMCS External API | Customer panel, client search fallback | API credential (identifier + secret) under an API role limited to read commands; IP allowlist = central host IP `[VERIFY]` | Not documented; we cap at 2 concurrent calls and cache 5 min | n/a | Read-only | Staging WHMCS | Command names `GetClientsDetails`, `GetClientsProducts`, `GetClientsDomains`, `GetInvoices`, `GetClients` `[VERIFY]` |

Version pinning: `WAGW_META_GRAPH_VERSION=v27.0`, the newest version seen in Meta examples on 2026-12-16 `[VERIFY newer]`. Upgrading means changing one env var and running the contract test (T-11).

Pricing facts used in §10.7, from the Meta pricing page read 2026-12-16:
- Per-message pricing since 2025-07-01, charged on delivery.
- Categories: marketing, utility, authentication, service.
- Utility templates sent inside an open customer service window were free until 2026-09-30 and **are billable from 2026-10-01**.
- Service (free-form) messages: 1,000 free per number per month from 2026-10-01.
- Rate-card changes take effect 2027-01-01.

### 8.4 Error model
Every JSON error uses `{"error":{"code":"snake_case","message":"human text","request_id":"ulid"}}`. Codes include `invalid_signature`, `stale_timestamp`, `nonce_reused`, `unknown_installation`, `installation_disabled`, `validation_failed`, `window_closed`, `template_not_approved`, `missing_param`, `opted_out`, `forbidden`, `throttled`, `meta_unavailable`.

Meta errors are classified by `ErrorClassifier`. The specific codes come from the Meta docs read 2026-12-16; any code not listed there is `[VERIFY]` before relying on it.
| Class | Examples | Action |
|---|---|---|
| retryable | network error before send, HTTP 5xx, 429, error 130429 (throughput), 131057 (throughput upgrade in progress) | `deferred` with backoff |
| messaging_limit | business-initiated limit reached `[VERIFY code]` | `deferred` until the 24 h window frees; alert |
| unknown_outcome | read timeout after the request was written | `unknown` (ADR-006) |
| auth | error 190 (token invalid) `[VERIFY]`, 200 (permissions) | stop the sender for 15 min, alert immediately, keep queued |
| terminal | invalid recipient, template paused/disabled/not found, parameter mismatch, re-engagement required outside the window `[VERIFY codes]` | `failed` with code and title; visible in /notifications |

## 9. Cross-cutting Concerns

### 9.1 Security
- **Authentication**:
  - **Addon to central**: HMAC-SHA256 request signing per installation (canonical string in §8.1), ±300 s clock tolerance, a nonce stored in `used_nonces` for 10 min, and constant-time comparison. A previous secret stays valid 24 h after rotation.
  - **Meta to central**: `X-Hub-Signature-256` verified over the raw body *before* JSON parsing; the GET handshake uses the verify token.
  - **Admins**: Laravel session auth with argon2id hashes; secure, HttpOnly, SameSite=Lax cookies on the subdomain only; session ID regenerated on login; 8 h idle timeout. TOTP for super admins is Later.
  - **SSO**: a 60 s token signed with a *separate* SSO key per installation, POSTed and single-use (ADR-009).
  - **Central to WHMCS**: External API credential under a read-only role, with an IP allowlist.
- **Authorization model**:
  - Roles are `super_admin` (all installations, settings) and `agent` (assigned installations: read, reply, link, archive, retry).
  - Every conversation, message, media, customer-panel, link and retry action goes through `ConversationPolicy` → `installation_id ∈ admin.visibleInstallationIds()`.
  - Conversations with `installation_id IS NULL` (shared number, ADR-007) are visible only to admins who can see every installation the contact matched; unmatched ones only to super admins or agents with access to all installations.
  - Link targets must belong to an installation the admin can see. The composite FK enforces same-installation linking.
- **Secrets management**:
  - `.env` sits in `~/wagw/shared/.env` (mode 600), outside every document root, symlinked into each release.
  - DB-stored secrets are encrypted with Laravel Crypt (APP_KEY).
  - The Meta token is never sent to the browser, logged or included in errors.
  - The addon secret is stored in WHMCS addon config as a password field `[VERIFY: WHMCS encrypts password-type addon settings]`.
  - Rotation: installation secrets from the UI; the Meta token by changing the env var and running `wagw:doctor`.
- **Web hardening**:
  - CSRF on all dashboard POSTs.
  - Blade auto-escaping. Message bodies are rendered as text, never HTML; links are made clickable by a safe linkifier.
  - CSP `default-src 'self'` with no inline scripts.
  - `X-Frame-Options: DENY`, HSTS, and `Referrer-Policy: same-origin`.
  - Eloquent/PDO prepared statements only.
  - Throttles: `/login` 5/min, `/sso/whmcs` 10/min, `/api/v1/*` 600/min per installation, `/webhooks/meta` 3,000/min.
  - Upload limit for replies 16 MB; MIME allowlist (jpeg, png, pdf).
- **Threat model (STRIDE-lite)**:

| Threat | Vector | Mitigation | Task |
|---|---|---|---|
| Spoofing | Forged events posted to /api/v1/events to make us message arbitrary numbers | HMAC with per-installation secret; recipients come only from the WHMCS client snapshot, never from free-form fields; rules default to disabled | T-05, T-09 |
| Spoofing | Forged Meta webhooks injecting fake inbound messages or statuses | X-Hub-Signature-256 over the raw body; reject before parse | T-14 |
| Tampering / replay | Captured signed request replayed | Timestamp window + nonce table; event_key dedupe | T-05 |
| Repudiation | Admin denies sending a reply or linking a contact | `audit_logs` with admin_id, IP and action; `messages.sent_by_admin_id` | T-04 |
| Information disclosure | Agent of installation 1 reads installation 2 conversations | Scoped queries + policy + composite FK + IsolationTest | T-04, T-17, T-23 |
| Information disclosure | Hosting passwords from welcome-email merge fields forwarded to WhatsApp | Addon allowlist per event type; mapper unit test asserts no `password`-like keys | T-07 |
| Information disclosure | Media files fetched by URL guessing | Media stored outside the docroot; served by an authenticated controller with a policy check | T-15 |
| Information disclosure | Secrets in logs or the web root | `.env` outside the docroot, log redaction processor, `hostcheck` asserts the docroot doesn't expose `/.env` | T-01, T-02 |
| Denial of service | Webhook flood or large payloads exhaust LVE entry processes | Body cap 1 MB, throttle, persist-only work in the request | T-14 |
| Elevation of privilege | SSO token reuse or leakage via URL or referrer | POST only, 60 s TTL, jti single-use, explicit admin mapping (no auto-provisioning) | T-20 |
| Elevation of privilege | Session fixation or CSRF on reply/link | Session regeneration, CSRF tokens, SameSite cookies | T-04 |

### 9.2 Reliability
- **Timeouts**: addon to central 5 s connect / 15 s total; central to Meta 5 s / 20 s for sends and 60 s for media download; central to WHMCS API 5 s / 10 s. No call is made without explicit timeouts.
- **Retries**: classified per §8.4, exponential backoff with jitter, capped attempts, `dead` and `failed` rows visible in the UI with a manual retry.
- **No transaction across a network call**: persist intent, commit, call, persist result.
- **Outbox at the edge**: a WHMCS hook does nothing but `INSERT IGNORE`, wrapped in `try/catch Throwable`, so a failure is logged to `mod_wagw_log` and never thrown into WHMCS.
- **Leases instead of SKIP LOCKED**, so the design works on any MySQL or MariaDB:
  1. `UPDATE t SET claim_token=:tok, claimed_until=NOW()+INTERVAL 2 MINUTE, status='processing' WHERE status IN (…) AND next_attempt_at<=NOW() AND (claimed_until IS NULL OR claimed_until<NOW()) ORDER BY priority, id LIMIT :n`
  2. `SELECT … WHERE claim_token=:tok`

  On top of that, a global `GET_LOCK('wagw_runner', 0)` makes overlapping cron runs exit at once.
- **Time budget**: the runner stops starting new work after 45 s. The addon dispatcher stops after 40 s.
- **Graceful degradation**:
  - Central down: the outboxes buffer indefinitely and Meta retries webhooks.
  - Meta down: messages stay `deferred` and inbound stops.
  - WHMCS API down: the customer panel shows directory data only.
  - Meta token invalid: the sender pauses and an alert fires.
- **Reconciliation**:
  - Messages `accepted` for more than 48 h with no status are flagged `status_unknown` in the UI. Meta offers no message-status query API `[VERIFY]`, so this is detection only.
  - Templates are re-synced daily, so missed template webhooks self-heal.
  - Installation heartbeats are checked every run.
  - The addon alerts on outbox rows pending more than 24 h.
- **Messaging-limit guard**:
  - `MessagingLimitGuard` counts distinct business-initiated recipients over the rolling 24 h across the portfolio and compares the count with `WAGW_META_MESSAGING_LIMIT`.
  - Above 90% it defers priority 6–9 messages. At 100% it defers everything except priority 1–2.
  - Template messages to recipients with an open window don't count, because they aren't business-initiated `[VERIFY]`.

### 9.3 Observability
- **Logs**:
  - Laravel daily log files in `storage/logs` as JSON lines: `request_id`, `installation_id`, `message_uuid`, `wamid`, `event_key`.
  - A Monolog processor masks phone numbers and emails and drops `body`, `text`, `token` and `secret` keys.
  - Logs are kept 14 days.
- **Metrics** are stored in `system_status` and computed from tables:
  - queue depth by status, oldest queued age, sends per hour by outcome, delivered/read rates
  - webhook lag (received to processed), unmatched conversation count
  - per-installation heartbeat age, runner last success and duration
  - messaging-limit usage, Meta error counts by class
- **Traces**: N/A, a single process. The correlation ID is carried as `event_key` and then `message.uuid` (also `biz_opaque_callback_data`) and then `wamid`.
- **SLOs**:
  - 99% of notifications accepted by Meta within 10 min of the WHMCS event, measured weekly.
  - 99% of inbound messages visible within 2 min.

| Alert | Condition | Severity | Runbook |
|---|---|---|---|
| Runner stalled | `runner.last_success` older than 10 min | page (email) | Check cPanel cron entry and `storage/logs`; run `php artisan wagw:run -v` manually |
| Installation silent | No heartbeat from an installation for 30 min | page | Check addon cron on that WHMCS; addon page Test Connection |
| Meta auth failure | Any `auth` class error | page | Regenerate system-user token, update `.env`, `php artisan wagw:doctor` |
| Failure spike | More than 5% of sends failed in 1 h (min 20 sends) | warn | Open /notifications filtered by failed; check template status |
| Template paused or disabled | Template webhook or daily sync | warn | Rules using it are auto-disabled; fix in WhatsApp Manager, re-enable |
| Messaging limit | Usage above 90% | warn | Check tier in WhatsApp Manager; low-priority messages are deferred |
| Webhook silence | Sends accepted in the last 2 h but zero webhooks received | page | Check Meta app webhook subscription and the URL; check the signature secret |
| Dead letters | Any `dead` event or webhook row | warn | Inspect `last_error`; fix; requeue from /monitoring |
| Outbox backlog | Heartbeat reports a backlog above 500 or oldest pending above 1 h | warn | Central reachable? signature errors in the addon log? |

Alerts go out by email through the host's mail (`WAGW_ALERT_EMAIL`), at most once an hour per alert. They also show as a banner on every dashboard page.

### 9.4 Performance
- Inbox query: `conversations` filtered by `installation_id IN (…)`, `archived_at IS NULL`, ordered by `last_message_at`, keyset pagination (no OFFSET), page size 30. It uses `ix_inbox`.
- Poll: one query for conversations with `updated_at > cursor` (index `ix_poll`) plus messages with `id > last_seen` for the open conversation. The response stays under 20 KB.
- Search: `FULLTEXT` on `messages.body` and `whmcs_clients` names and emails. Phone search normalizes the input to E.164 and does an exact match.
- Visibility-aware polling: every 10 s while visible, 60 s while hidden, and paused after 30 min idle. 3 admins come to about 0.3 RPS.
- The runner processes in batches (events 100, webhooks 200, sends until the budget runs out). The planner reads rules and templates once per batch.
- Memory: the runner should stay under 128 MB. Check it with `memory_get_peak_usage` in the heartbeat.

## 10. Infrastructure and Deployment

### 10.1 Topology
```text
cPanel account (WHMCS-1)
~/public_html/                     WHMCS-1 (unchanged) + modules/addons/wagw/
~/wagw/
   releases/20261216-1200/         central app release (vendor included)
   current -> releases/...         symlink; subdomain docroot = ~/wagw/current/public  [VERIFY symlinked docroot allowed]
   shared/.env                     600
   shared/storage/                 logs, media, backups, framework cache
MySQL: <cpaneluser>_wagw           (central DB, own DB user with only this DB)
Cron (cPanel):
   * * * * *   cd ~/wagw/current && php artisan schedule:run >> /dev/null 2>&1
   * * * * *   php ~/public_html/modules/addons/wagw/cron/dispatch.php >> /dev/null 2>&1
WHMCS-2 host
   modules/addons/wagw/ + cron:  * * * * * php <whmcs2>/modules/addons/wagw/cron/dispatch.php
```
If the host enforces a minimum cron interval above 1 minute, use it. The latency targets in §3.2 then move to the 12-minute row. The addon also dispatches from WHMCS's own `AfterCronJob` hook as a fallback (WHMCS's system cron typically runs every 5 min `[VERIFY]`).

### 10.2 Environments
| Env | Purpose | Data | URL / host |
|---|---|---|---|
| local | Development | Seeded fakes; `FakeGateway` | `http://wagw.test` (Laragon, Herd or Docker on the dev machine) |
| staging | End-to-end with real Meta | Meta test phone number, staging WHMCS (dev license `[VERIFY]`), separate DB | `messages-staging.example.com` on the same cPanel account `[ASSUMPTION]` |
| production | Live | Real | `messages.example.com` `[OPEN: exact subdomain]` |

### 10.3 Deployment definition
```yaml
# deploy/ — no containers on shared cPanel; build artifact + rsync/SFTP
build:                       # .github/workflows/ci.yml
  - composer install --no-dev --optimize-autoloader --working-dir=central
  - php central/artisan test
  - composer install --working-dir=whmcs-addon && composer test --working-dir=whmcs-addon
  - tar czf central-$SHA.tgz central (excluding tests, .env, storage)
  - zip addon-$SHA.zip whmcs-addon/modules
deploy (deploy/deploy.sh, run from CI or the dev machine over SSH/SFTP):
  - upload central-$SHA.tgz → ~/wagw/releases/$TS; link shared/.env and shared/storage
  - php artisan wagw:backup --label=predeploy
  - php artisan down --secret=$BYPASS   # webhook route stays up (excluded from maintenance)
  - php artisan migrate --force
  - php artisan config:cache && php artisan route:cache && php artisan view:cache
  - ln -sfn releases/$TS current        # atomic switch
  - php artisan up
  - smoke: curl -fsS https://messages.example.com/up (Laravel health route) and a signed GET /api/v1/status
  - keep last 3 releases
limits: { php_memory: 256M (web) / 256M (cli), runner_budget_s: 45, max_body: 1M webhook / 16M upload }
```
If SSH isn't available on the plan, the same steps run through cPanel Git Version Control with `.cpanel.yml` deploy tasks `[VERIFY: composer availability]`, or by uploading the artifact over SFTP and opening a one-time, secret-protected migrate URL. That last option is a last resort.

Addon deploy: upload `modules/addons/wagw/` to each WHMCS, activate under System Settings → Addon Modules, and paste the installation ID and secret from the central app's Installations page.

### 10.4 Configuration
| Env var | Purpose | Example | Secret? | Required in |
|---|---|---|---|---|
| `APP_KEY` | Laravel encryption key (encrypts DB secrets) | `base64:…` | yes | all |
| `APP_URL` | Public base URL | `https://messages.example.com` | no | all |
| `APP_ENV` / `APP_DEBUG` | Environment / debug (false in prod) | `production` / `false` | no | all |
| `DB_HOST` `DB_DATABASE` `DB_USERNAME` `DB_PASSWORD` | Central DB | `localhost` / `cpuser_wagw` | password yes | all |
| `SESSION_DRIVER` `CACHE_STORE` `QUEUE_CONNECTION` | Drivers | `database` / `database` / `sync` (unused) | no | all |
| `WAGW_META_GRAPH_VERSION` | Pinned Graph API version | `v27.0` | no | all |
| `WAGW_META_ACCESS_TOKEN` | System user token | `EAAG…` | yes | staging, prod |
| `WAGW_META_APP_SECRET` | Webhook signature key | `…` | yes | staging, prod |
| `WAGW_META_VERIFY_TOKEN` | Webhook handshake token | random 32 chars | yes | staging, prod |
| `WAGW_META_WABA_ID` | WhatsApp Business Account ID for template sync | `1234567890` | no | staging, prod |
| `WAGW_META_MESSAGING_LIMIT` | Current portfolio tier for the guard | `250` | no | all |
| `WAGW_RUNNER_BUDGET_SECONDS` | Runner time budget | `45` | no | all |
| `WAGW_POLL_INTERVAL_MS` | Dashboard poll interval | `10000` | no | all |
| `WAGW_MEDIA_MAX_BYTES` | Inbound media size cap | `26214400` | no | all |
| `WAGW_ALERT_EMAIL` | Ops alert recipient | `ops@example.com` | no | prod |
| `MAIL_MAILER` / `MAIL_FROM_ADDRESS` | Host mail for alerts | `sendmail` / `wagw@example.com` | no | prod |
| `WAGW_BACKUP_PASSPHRASE` | Dump encryption key | random | yes | prod |
| `WAGW_OFFSITE_*` | Off-site target settings `[OPEN]` | – | yes | prod |

Addon config fields (stored in WHMCS): `central_url`, `installation_id`, `signing_secret` (password), `sso_secret` (password), `capture_enabled` (kill switch), `whatsapp_number_field_id`, `whatsapp_consent_field_id`, `payment_failed_templates`, `domain_reminder_templates` (EmailPreSend name lists), `dispatch_batch_size` (50).

### 10.5 CI/CD
GitHub Actions on push:
1. PHP lint and `php-cs-fixer --dry-run`
2. `php artisan test` (sqlite in-memory for unit tests, a MySQL 8 service for feature tests, so the lease SQL and FULLTEXT are exercised)
3. Addon `composer test` against WHMCS stubs
4. Build artifacts

A weekly scheduled job runs the Meta contract test against the test number (`php artisan test --group=contract`). Deploy is manual (`workflow_dispatch`) to staging, then production.

Rollback: `ln -sfn releases/PREVIOUS_TS current`. Migrations are additive (§7.5), so the old code runs against the new schema. If a migration must be reverted, restore the `predeploy` dump.

### 10.6 Backup and disaster recovery
- **Nightly at 02:30**: `wagw:backup` runs `mysqldump --single-transaction` of the central DB, gzipped and encrypted (`openssl enc -aes-256-cbc -pbkdf2` with `WAGW_BACKUP_PASSPHRASE`; if the `openssl` CLI is unavailable, PHP sodium does it). It goes to `shared/storage/backups`, keeping 7 daily and 4 weekly copies, then copies off-site `[OPEN: target; e.g. an SFTP account on the WHMCS-2 host or S3-compatible storage]`.
- **Media**: weekly tar of `storage/app/media` (incremental by date folder), off-site.
- **Host backups** (cPanel/JetBackup) are a second layer, not the plan.
- **Each WHMCS** is already backed up with its own DB. The outbox is inside it.
- **Restore drill, quarterly, on staging**:
  1. Restore the latest dump into the staging DB.
  2. Point staging at it.
  3. Run `wagw:doctor`.
  4. Open five conversations.
  5. Record the time taken (target: within 4 h RTO).
- **Disaster: WHMCS-1 account lost**:
  1. Restore WHMCS-1 per the host's plan.
  2. Redeploy central from CI and restore the dump.
  3. Point the Meta webhook at the same URL.
  4. The addons drain their outboxes automatically.
  5. Meta redelivers webhooks.
  6. Events accepted between the dump and the crash may be re-ingested on replay. Run `wagw:replay --from=DUMP_TIME`, which **skips** events whose messages were accepted according to Meta status webhooks received after the restore. Some duplicate sends remain possible; the risk is accepted (R-3).

### 10.7 Cost estimate
| Component | Monthly cost |
|---|---|
| Hosting, DB, cron, TLS | 0 extra (existing cPanel account) |
| Meta messages | About 25,000 utility templates a month × the per-message utility rate for the recipients' market `[VERIFY rate card]`. Free-form replies inside the window are service messages (1,000 free per number a month, then billed per rate card). Marketing-classified templates cost more; keep every template UTILITY |
| Off-site backup | About USD 0–5, depending on the target `[OPEN]` |
| Engineering | MVP about 6–8 agent-assisted weeks for 1–2 engineers `[ASSUMPTION]` |

## 11. Architecture Decision Records

### ADR-001: Architecture style and framework: Laravel modular monolith (lean profile) plus a plain-PHP WHMCS addon
- **Status**: Accepted 2026-12-16 by the owner (Q-1)
- **Context**:
  - The brief offers plain PHP (A) or a framework (B).
  - The hosting is cPanel with PHP, MySQL and cron.
  - The builders are 1–2 engineers plus coding agents.
  - The security surface includes sessions, CSRF, encryption of tokens at rest, webhook signature checks, rate limiting and migrations.
- **Options considered**:
  1. **Plain PHP with a few Composer libs**. Smallest footprint (about 2–5 MB), no framework upgrades. But we would hand-build routing, sessions, CSRF, encryption, validation, migrations, the scheduler, rate limiting and the test harness: about 15 security-relevant subsystems that coding agents would invent ad hoc. Testing and onboarding are harder.
  2. **Laravel, lean profile**. Database drivers for session, cache and locks; scheduler from cron; Eloquent; migrations; Crypt; throttling; Pest/PHPUnit. About 50–70 MB and roughly 8–12k files in `vendor`, so inode use matters on shared plans `[VERIFY quota]`. A boot costs about 20–40 ms and about 20 MB of memory per request, fine at under 3 RPS. Pinned to Laravel 13 (composer constraint `php ^8.3`, checked 2026-12-16), so the host needs PHP 8.3+; Laravel 12 still allows PHP 8.2, but its security support is due to end around 2027-02 `[VERIFY]`, too soon for a new build. A yearly major release means one planned upgrade a year.
  3. **Slim 4 or a similar micro-framework plus components**. Medium footprint, but we would still assemble auth, CSRF, migrations (Phinx), scheduling and encryption from separate packages. More decisions, less agent familiarity.
  4. **Node.js or Python app through cPanel "Setup App" (Passenger)**. Processes are reaped when idle, there is a second runtime to operate, and nothing gained over PHP here.
  5. **Microservices** (separate webhook, sender and dashboard apps). Rejected per the Segment lesson.
- **Decision**: Option 2 for the central app, constrained to: no Redis, no Horizon, no Reverb, no Octane, no `queue:work`; database session and cache; the scheduler run by cron; Blade with precompiled Bootstrap 5 assets committed to `public/assets` (no Node on the host). The WHMCS addon stays **plain PHP**, because WHMCS already provides its framework (Capsule, hooks, admin UI) and bundling Laravel into WHMCS is unsafe.
- **Consequences**:
  - Positive: security primitives are standard; agents know the conventions; there are tests from day one.
  - Negative: vendor size and inodes; a yearly upgrade; framework conventions must be bent for "queue in domain tables" (documented in §14).
  - Follow-ups: T-01 checks the inode headroom; if it's insufficient, Option 3 is the fallback and this ADR is revised.

### ADR-002: Primary datastore: one MySQL/MariaDB database; queue state lives in domain tables
- **Status**: Proposed
- **Context**: The hosting offers MySQL/MariaDB; Redis is not available. The load is about 5,000 writes a day. We need failure inspection in the UI.
- **Options considered**:
  1. One MySQL DB, with domain tables carrying status, lease and backoff columns.
  2. MySQL plus Laravel's `jobs` table (database queue driver) driven by `queue:work --stop-when-empty` from cron.
  3. SQLite file. Concurrency between web and cron writers is poor, and there are no FULLTEXT or composite FKs as used here.
  4. Redis. Unavailable.
- **Decision**: Option 1. One database, `wagw_central`, separate from both WHMCS databases. Laravel's `jobs` table is not used, because its payloads are opaque serialized closures that can't be filtered by installation or retried selectively from the UI.
- **Consequences**:
  - Positive: one backup, transactional consistency between a message and its state, and SQL-visible queues.
  - Negative: we own the lease logic. It is written once in a shared `Lease` helper and covered by a concurrency test.

### ADR-003: Asynchronous processing without daemons: cron-driven runner plus inline-after-ack
- **Status**: Proposed
- **Context**: No persistent workers are allowed. Webhooks must be acknowledged within about 250 ms median. Inbox latency should feel live.
- **Options considered**:
  1. Cron every minute → `schedule:run` → `wagw:run` with `withoutOverlapping()`, GET_LOCK, lease claims and a 45 s budget.
  2. The same plus **inline-after-ack** for webhooks: after persisting and sending the 200, call `fastcgi_finish_request()` (PHP-FPM) or `litespeed_finish_request()` (LiteSpeed), then process the just-stored row with the same claim logic.
  3. Process webhooks fully inside the request before responding. This risks Meta timeouts and retries, and holds LVE entry processes longer.
  4. A long-polling loop inside one cron run (up to 59 s). Fragile and process-killer-prone.
- **Decision**: Option 1 plus Option 2. Inline processing is opportunistic. If neither finish-request function exists (T-01 tells us), cron alone handles it and §3.2's 75 s figure applies. The event intake also triggers inline planning after the response when it can.
- **Consequences**:
  - Positive: works on any cPanel; a near-real-time inbox when PHP-FPM or LiteSpeed is present.
  - Negative: the worst-case latency is bound to the cron interval.
  - Evolution: §16.

### ADR-004: WHMCS event capture: outbox, event-specific hooks, `EmailPreSend` for events without hooks, and rules held centrally
- **Status**: Proposed
- **Context**:
  - The brief lists 14 events.
  - The verified WHMCS hook reference (2026-12-16) has hooks for client add, invoice created and paid, payment reminders, module create, suspend, unsuspend and terminate, registrar register and renew, and ticket admin reply.
  - It has **no** hook for overdue (only `InvoicePaymentReminder` with a `type`), payment failed, or domain-expiry reminders.
  - `EmailPreSend` "runs prior to any templated email being sent", with `messagename`, `relid` and `mergefields`.
- **Options considered**:
  1. Dedicated hooks only. This can't cover payment failed or domain expiry.
  2. `EmailPreSend` only, for everything. Uniform and it follows WHMCS's own schedule. But it depends on the email being enabled and on customizable template names, and it gets fired by manual resends.
  3. **Hybrid**: dedicated hooks where they exist, and `EmailPreSend` for payment-failed and domain-expiry, with configurable template-name lists.
  4. Polling WHMCS tables from cron. Couples to the private schema.
- **Decision**: Option 3. Every hook handler only builds an allowlisted envelope and runs `INSERT IGNORE` into `mod_wagw_outbox`. A dispatcher (its own cron script plus `AfterCronJob` as a fallback) posts batches. **Rules live only in the central app.** The addon captures every supported event when `capture_enabled` is on, and the central app marks events with no enabled rule as `ignored`. That is cheap at this volume and avoids two places to configure.
- **Consequences**:
  - Positive: hooks never block; duplicate firings are harmless.
  - Negative: some events depend on WHMCS emails being enabled; this is documented on the addon page. Event payloads are sent even for disabled rules (allowlisted data only).
  - Follow-up: staging verification of the `InvoicePaymentReminder` `type` values and of the `AfterModule*` behaviour under cron (T-07).

### ADR-005: Addon-to-central authentication: HMAC request signing with timestamp and nonce
- **Status**: Proposed
- **Context**: WHMCS-2 calls over the public internet. The brief asks for HMAC plus replay protection.
- **Options considered**:
  1. A static bearer API key. Replayable if leaked in logs, with no integrity check on the body.
  2. HMAC-SHA256 over the canonical request with timestamp and nonce.
  3. mTLS. Not configurable on shared cPanel.
  4. OAuth client credentials. Overkill for two known clients.
- **Decision**: Option 2 (header spec in §8.1). One secret per installation; a 24 h dual-secret rotation window; nonces kept 10 min.
- **Consequences**: Clocks must be within ±300 s; the status endpoint reports skew so the addon page can warn.

### ADR-006: Meta Cloud API integration: direct, pinned version, and an unknown-outcome protocol instead of an idempotency key
- **Status**: Accepted 2026-12-17 (with the Q-10 amendment)
- **Context**: Meta's send endpoint has **no idempotency key** (send-messages doc, read 2026-12-16). A timeout after the request was written can't tell "not sent" from "sent". Status webhooks echo `biz_opaque_callback_data`.
- **Options considered**:
  1. Retry blindly on timeout. Duplicate notifications.
  2. Never retry on timeout; mark failed. Lost notifications.
  3. **Unknown-outcome protocol**: send with `biz_opaque_callback_data = message.uuid`; on a timeout after write, mark `unknown`; if a status webhook with that uuid arrives, attach the wamid and resolve; if nothing arrives within 15 min, requeue **once**; a second timeout returns to `unknown` and becomes `failed` (needs a human) only after another 15-min callback window, so a late callback can still resolve it (Q-10, decided 2026-12-17). At most 2 sends.
  4. A third-party BSP with idempotency. Forbidden by the brief.
- **Decision**: Option 3. Plus: one `CloudApiGateway` adapter behind a `WhatsAppGateway` interface; Graph version pinned by env; a system-user token; template sync daily and on webhook.
- **Consequences**: The duplicate risk is narrowed to "Meta accepted but sent no status webhook within 15 min" (rare). The residual risk is accepted (R-3). The sender must classify "timeout before write" (safe to retry) separately from "timeout after write" using cURL error codes (connect timeout vs operation timeout).

### ADR-007: WhatsApp number topology
- **Status**: Accepted 2026-12-16: one shared number (Option 3), decided by the owner (Q-2)
- **Context**: The brief asks us to evaluate two numbers, two numbers in one WABA, or one shared number. Messaging limits are per **business portfolio** and shared across numbers. Webhook metadata carries `phone_number_id`, which routes deterministically only when each installation has its own number.
- **Options considered**:
  1. **Two numbers, two WABAs, two portfolios**. Separate limits and branding, but double the verification and admin overhead.
  2. **Two numbers in one WABA, one portfolio**. One template set, one token, one webhook; routing by `phone_number_id`; each number has its own display name and quality rating; the messaging limit is shared.
  3. **One shared number**. Cheapest to run. But inbound routing becomes ambiguous when a phone exists in both WHMCS installations, templates can't carry per-brand display names, and a client sees one sender for two businesses.
- **Decision**: **Option 3, one shared number** (owner decision). One WABA, one number, one `whatsapp_numbers` row with `installation_id = NULL`, one token, one webhook. The rules that follow from it:
  1. **Outbound**: every notification carries `messages.installation_id` from its event, so the installation is always known for outbound.
  2. **Conversations**: there is one per (number, WA contact), as `uq_conv` already enforces. A client who exists in both installations has a single thread, and each message in it carries its own `installation_id`.
  3. **Inbound routing**: the wa_id is matched against `whmcs_clients` in **both** installations.
     - Exactly one installation matches, with exactly one client: `installation_id` is set and the status is `matched`.
     - One installation matches but with several clients: the status is `ambiguous`, with `installation_id` set.
     - Both installations match: the conversation becomes a **cross-installation conversation**. `installation_id` stays NULL, the status is `matched` or `ambiguous`, and the panel shows each matched client.
     - No match: the status is `unmatched` and `installation_id` stays NULL.
     - Inbound messages inherit the conversation's `installation_id`; if it is NULL, they take the installation of the latest outbound message in the thread within the last 7 days, otherwise NULL.
  4. **Visibility** (`ConversationPolicy`):
     - A conversation with `installation_id` set follows the normal rule.
     - A NULL conversation that matched clients is visible to admins who can see **every** installation it matched.
     - An unmatched NULL conversation is visible only to super admins, or to agents with access to all installations. They triage it in the Unmatched view by linking a client, which sets `installation_id`. (Q-13, decided 2026-12-17: agents granted every installation keep this access.) After linking, messages in the thread that carry another installation's `installation_id` stay hidden from admins who cannot see that installation, in the thread, live updates, media, the list preview and search (Q-11, decided 2026-12-17).
  5. **Branding**: a single display name for both businesses `[OPEN: which name, Q-9]`. Each installation gets its own templates (e.g. `invoice_paid_inst1`, `invoice_paid_inst2`) or a brand-name parameter, and rules already select a template per installation.
  6. **Opt-out**: STOP on the shared number opts the contact out for **both** installations (`conversations.opted_out_at` is per number).
- **Consequences**:
  - Positive: one number to register, verify and keep at good quality; one set of templates to get approved.
  - Negative: the 24-hour customer service window is shared. A reply about installation 1 opens the window for messages from installation 2 too, which is harmless.
  - Negative: clients of both businesses see one sender name.
  - Negative: more conversations need manual triage. R-7 goes up and is mitigated by the stricter visibility rule above plus IsolationTest cases for cross-installation threads (T-23).
  - Migration: moving to two numbers later is data-compatible. Add a second `whatsapp_numbers` row with `installation_id` set; existing threads stay on the shared number.

### ADR-008: Customer data: push-synced directory plus on-demand WHMCS External API; no shared database access
- **Status**: Proposed
- **Context**: Matching inbound senders needs phone-to-client lookup across both installations, fast and offline-tolerant. The customer panel needs services, domains and invoices, but the brief says not to replicate everything.
- **Options considered**:
  1. Central reads WHMCS-1's database directly. Rejected: shared-DB coupling, and no equivalent for WHMCS-2.
  2. Live WHMCS API lookup on every inbound message. Slow; fails when WHMCS is down; WHMCS has no phone search `[VERIFY]`.
  3. **A directory snapshot pushed by the addon** (client block in every event plus `client.upserted` on `ClientEdit` and a paged backfill), and **live External API reads** for the panel with a 5-min cache.
- **Decision**: Option 3. The directory holds only identity and contact fields and consent.
- **Consequences**: A new WHMCS API credential and role per installation, with an IP allowlist. The directory can be minutes stale (acceptable for matching). A manual link always wins over automatic matching.
- **Addendum (2026-12-20, 0.2.7): on-demand sync and the Contacts page.** A Contacts page lists the directory (scoped by `Admin::visibleInstallationIds()`) and the WhatsApp contacts of visible conversations, with a client profile page. **Sync now** (`ClientSync`) reads `GetClientsDetails` and refreshes name, company, email, country, main phone and status, stamping a separate `api_synced_at`. It never touches `whatsapp_e164`, `whatsapp_consent`, `synced_at` or `snapshot_hash`: the API cannot see the addon's custom fields, and `synced_at` orders addon pushes, so a consent change delivered after a sync is never treated as stale. The push-synced directory stays the source for matching and consent. WHMCS API failures now carry specific codes (`auth_failed`, `ip_not_allowed`, `permission_denied`, `blocked` for an HTML firewall or bot page) and a plain explanation; WHMCS's own error text is still never kept. One retry after a dropped connection or a 502/503/504.

### Installation lifecycle addendum (2026-12-20, 0.2.7)
A super admin can delete an installation (Settings > Installations, typing its name to confirm), for a WHMCS site that is gone or was added by mistake. `InstallationRegistry::delete` runs in one transaction with no network call. WhatsApp history is never deleted: the installation's conversations become unassigned (unmatched), and their messages lose only the installation, rule and event references. Notifications not yet sent are marked failed through `MessageStatusMachine`. Its numbers become shared. Its rules, directory clients, received events, nonces and access grants are deleted, and an audit entry records the counts. Disabling is still the reversible option.

### ADR-009: Dashboard authentication: local accounts first, then WHMCS SSO by single-use POSTed token
- **Status**: Proposed
- **Context**: The brief prefers SSO from WHMCS but allows an independent login. WHMCS's documented SSO (`CreateSsoToken`) is for logging *into* WHMCS, not out of it; we must mint our own token.
- **Options considered**:
  1. Independent login only.
  2. SSO only. Locks you out when WHMCS is down, and offers no break-glass.
  3. **Both**: local login (MVP), then SSO (Phase 5). The token is HMAC-signed with a per-installation SSO key: `{iss: installation public_id, adm: whmcs_admin_id, iat, exp: iat+60, jti}`. The addon reads the admin id via `WHMCS\Session::get('adminid')`. It is sent by an auto-submitting POST form, never in a URL.
- **Decision**: Option 3. SSO requires an explicit `admin_whmcs_identities` mapping created by a super admin, with no auto-provisioning. The dashboard's own roles and access always apply.
- **Consequences**: One extra mapping step per admin. The token never appears in server logs or Referer headers.

### ADR-010: Live dashboard updates by visibility-aware polling
- **Status**: Proposed
- **Context**: The brief wants a live feel without WebSockets. Shared hosting limits concurrent entry processes, so long-lived SSE connections would consume them.
- **Options considered**:
  1. Fixed AJAX polling.
  2. Polling with a cursor and visibility backoff.
  3. SSE. Ties up one PHP process per open tab.
  4. A hosted pub/sub (Pusher or Ably). An external paid service; violates the "no extra service" spirit.
- **Decision**: Option 2. Every 10 s while visible, 60 s hidden, paused after 30 min idle; the interval is configurable.
- **Consequences**: Up to 10 s of display lag; about 0.3 RPS of load.

### ADR-011: Deployment topology: subdomain docroot to the app's `public/`, release directories, the app outside `public_html`
- **Status**: Proposed
- **Context**: The brief wants the app on its own subdomain with its own docroot, separated from WHMCS files, with secrets outside the web root.
- **Options considered**:
  1. App inside `public_html/messages/`. Risks exposing `.env` and `storage` through misconfiguration.
  2. **App in `~/wagw/` with the subdomain docroot set to `~/wagw/current/public`**.
  3. A separate cPanel account. An additional subscription; forbidden.
- **Decision**: Option 2, with atomic symlink releases. If the host refuses a symlinked docroot, point the docroot at `~/wagw/app/public` and deploy in place with `php artisan down` around it.
- **Consequences**: Only `public/index.php` and assets are web-reachable. T-01 checks that `/.env` and `/storage` return 404.
- **Addendum (2026-12-19, 0.2.5): cron jobs and CloudLinux Isolates.** On a host with CloudLinux website isolation, PHP running for the website sees a private copy of the home folder (`~/.cagefs/websites/<id>/home`), so a browser install puts `~/wagw` where cron and Terminal can't see it. The cron job for such a site runs inside the site's isolation with `cagefs_enter_site <domain> <php> ~/wagw/current/artisan schedule:run` (tested on the production host: exit 0), so it sees exactly the files the website sees, through every upgrade. The browser installers write their own cron line (marker comment, idempotent, older wagw line replaced) when PHP may run `crontab`, and otherwise show it to copy. A symlink from the real `~/wagw` to the isolated copy is a manual fallback only. From 0.2.13 the job is `artisan wagw:cron`, which runs the scheduled tasks in-process: `schedule:run` needs ext-dom for its output and proc_open for each task, and shared hosts lack either. The addon lives in the WHMCS web folder, which isolation doesn't copy, so its cron line needs no wrapper.

### ADR-012: Recipient and consent policy
- **Status**: Proposed, decision needed (Q-3)
- **Context**: The brief doesn't mention opt-in. WhatsApp's business policy requires opt-in before business-initiated messages `[VERIFY current wording]`. WHMCS stores one phone number that may not be on WhatsApp.
- **Options considered**:
  1. Send to every client's phone. A policy and quality-rating risk; blocks and reports lower the quality rating and the limits.
  2. **Explicit opt-in** through a WHMCS client custom field ("WhatsApp notifications: Yes/No") plus an optional "WhatsApp number" custom field. Rules default to `consent_required = 1`; STOP or "unsubscribe" inbound sets `conversations.opted_out_at`.
  3. Implied consent for existing clients, with an opt-out link. A legal question for the operator.
- **Decision**: Option 2 as the default; the operator may switch a rule to `consent_required = 0` only after Q-3 is answered. Recipient order: WhatsApp custom field, then the main phone (per rule policy). Normalized with libphonenumber using the client's country.
- **Consequences**: Coverage at launch depends on collecting consent (e.g. the client area, a checkbox at order, an email campaign). Messages are `skipped` with reason `no_consent`, visible in /notifications.

### ADR-013: Meta credentials editable in the dashboard, stored encrypted in the database
- **Status**: Accepted (2026-12-17, requested by the operator, who has File Manager but limited Terminal access)
- **Context**: §10.4 put the Meta access token, app secret, verify token and WABA ID in `.env` only. Changing them meant editing `.env` on the server and running `php artisan config:cache`, and registering a number needed `php artisan wagw:number:add`. §14 already allows secrets in "`.env` or encrypted DB columns".
- **Options considered**:
  1. Keep `.env` only. Safest surface, but every change needs server access and a cache rebuild.
  2. **Dashboard settings in an encrypted `app_settings` table**, loaded over the `.env` values at boot; `.env` stays the fallback.
  3. Move all secrets to the database. Also covers `APP_KEY` and DB credentials, which cannot work (they are needed to reach the database).
- **Decision**: Option 2. `App\Domain\Settings\MetaSettings` stores `access_token`, `app_secret`, `verify_token` and `waba_id` encrypted with `APP_KEY` (Laravel `Crypt`), and `AppServiceProvider::boot` copies the stored values over `config('wagw.meta.*')` before the gateway is built. Settings > WhatsApp (super admins, `can:manage-settings`) is write-only for secrets: the page shows whether each value is set, where it comes from (dashboard or `.env`) and who changed it when, never the value. A new verify token is shown once. Every change is audited without values. The page loads no script, like Settings > Installations. The same page lists the WABA's phone numbers and registers one (`NumberRegistry`, shared with `wagw:number:add`).
- **Addendum (2026-12-17, 0.2.1)**: The page also walks through what Meta needs before it delivers anything ("Register and connect"): `MetaOnboarding` checks and creates the app's subscription to the WABA (`GET`/`POST /{waba-id}/subscribed_apps`), registers a number with the Cloud API (`POST /{phone-number-id}/register` with the 6-digit two-step PIN; the PIN is never stored, flashed to the session or logged, and the route is throttled because Meta allows 10 attempts per 72 h), and self-tests the public webhook URL with Meta's user agent to detect hosting firewalls or bot challenges answering instead of the app. Endpoints checked against Meta's docs on 2026-12-17 (registration reference; WhatsApp webhooks guide for `subscribed_apps`).
- **Consequences**: Any super admin can change where messages go, so the role stays small. Losing or rotating `APP_KEY` makes the stored values unreadable: they are ignored (the `.env` fallback applies) and must be entered again. Backups contain the values encrypted. One small indexed read per request. No migration rewrites existing data (additive table).

### ADR-014: Submit the recommended templates to Meta from the dashboard
- **Status**: Accepted (2026-12-19, requested by the operator). Amends the §1 scope line and the §12 pushback "No template authoring inside the app".
- **Context**: The app ships 14 recommended UTILITY templates (`resources/templates/whatsapp-library.json`), one per notifiable event. Operators had to retype each into WhatsApp Manager, a slow and error-prone step (placeholders out of order, examples missing) before any notification could go out. Meta exposes template creation on the same token scope the app already uses for sync (`whatsapp_business_management`).
- **Options considered**:
  1. Keep sync-only. No new write path to Meta, but the slow manual step stays.
  2. **Submit only the library templates, then sync.** One button; Meta still reviews each; the app never edits or deletes templates and never authors free-form ones.
  3. Full template authoring and editing in the app. Duplicates WhatsApp Manager, and drift between the two editors is likely.
- **Decision**: Option 2. `App\Domain\Templates\TemplateSubmitter` syncs first, then creates each library template whose name and language are not yet on the WABA (any status) with `POST /{waba-id}/message_templates` (`WhatsAppGateway::createTemplate`; header, body with one example per positional placeholder, footer; `parameter_format: positional`), then syncs again so the new templates appear with Meta's status. Meta remains the source of truth: `message_templates` is only written by `TemplateSync`. One refusal does not stop the others; refusals are shown to the admin and the action is audited (`templates_submitted`, names only). The route is `can:manage-settings` and throttled to 3 per minute. Request shapes checked against Meta's templates overview, components and create-template reference on 2026-12-19; Meta allows 100 creations per hour per account, well above 14. `[VERIFY]` Meta documents no error for a duplicate name and language, which is why existing templates are skipped by name and language rather than relying on Meta to refuse them.
- **Consequences**: A super admin can create templates on the business account from the dashboard, limited to the reviewed library wording. A template Meta re-categorises (for example UTILITY to MARKETING) arrives through the normal sync with its new category. Editing or deleting templates stays in WhatsApp Manager.
- **Addendum (2026-12-20, 0.2.8): rules link themselves.** `RuleAutoLinker` gives each rule with no template its recommended template once that is APPROVED (library language first), with the library's parameter map, and fills blank parameter slots of a rule that already uses a library template. It runs when Settings > Rules opens, after a template sync and when a webhook reports a template approved, and saving a rule fills blank slots the same way. A slot an admin mapped is never changed, a template edited in WhatsApp Manager (placeholders no longer match) is never linked, and no rule is enabled automatically: sending still needs an admin to turn the rule on.

### ADR-015: Invoice PDFs on invoice notifications, and a View invoice link
- **Status**: Accepted 2026-12-20, decided by the owner ("build both").
- **Context**: Invoice notifications were text only. Customers want the invoice itself, and a way to open it. One WhatsApp template set serves both WHMCS installations, so a template cannot hold either site's URL. WhatsApp attaches a PDF to a template only through a DOCUMENT header, which is filled at send time with a Meta media id.
- **Options considered**:
  1. **Button only**: a URL button to the client area. Small, but no PDF.
  2. **PDF only**: the addon makes the PDF, central attaches it.
  3. **Both** (chosen): PDF header and View invoice button on new `*_pdf` library templates.
- **Decision**:
  - **View invoice**: the button URL is `{APP_URL}/i/{{1}}`. `{{1}}` is a 24-character token: the installation and invoice ids, signed with an HMAC derived from `APP_KEY` (`InvoiceLink`). `GET /i/{token}` redirects only to that installation's own `viewinvoice.php?id=N` (active installations, https URLs only), so it cannot be forged or used as an open redirect. WHMCS asks the customer to sign in. The planner adds `subject.invoice.link` to the envelope; the button maps to it.
  - **PDF**: the addon's cron dispatcher (never a hook) generates the PDF with WHMCS's `pdfInvoice()` `[VERIFY]` and posts it to `POST /api/v1/documents` (HMAC-signed, base64, at most 3 MB of PDF) before posting the batch that holds the event, once per event. Central checks it is a PDF and stores it under the media root (`invoice_documents`, deduped by sha256). The planner marks the message with the invoice to attach, plus the rendered text fallback. `OutboundSender` uploads the PDF to Meta (media id cached 25 of its 30 days) and adds the header `{"type":"header","parameters":[{"type":"document","document":{"id","filename"}}]}` `[VERIFY]`. While the PDF is missing it waits (deferred, attempt not counted) up to `WAGW_DOCUMENT_WAIT_MINUTES` (10), then sends the text template instead, or fails if none is approved.
  - **Templates**: five `*_pdf` library templates (invoice created, reminder, overdue, paid, payment failed), each naming its text template as `fallback`. Submitting them needs a Resumable Upload handle for a sample PDF (`resources/templates/sample-invoice.pdf`, made-up data), so Settings > WhatsApp gains an optional Meta app ID. `RuleAutoLinker` moves a rule from the text template to the approved PDF version only while its map is still the library's; enabled state is kept. If Meta later pauses, rejects or disables the PDF template, its rules move back to the text template and stay on (audited `rule_fell_back`) instead of being switched off; they move to the PDF version again once it is re-approved. Without an approved text version the rule is switched off as before.
- **Consequences**: A new data category leaves WHMCS: the invoice PDF holds the client's billing details. This goes beyond the §8.2 field allowlist, so it is opt-out per WHMCS site (addon setting "Do not send invoice PDFs"). Central keeps PDFs `WAGW_DOCUMENT_KEEP_DAYS` (35), outside the docroot, never logs their content, and deletes them with their installation. Generating PDFs costs the WHMCS cron a few hundred ms each, bounded by the run budget.

### ADR-016: Name the visitor's internet provider on the sign-in page
- **Status**: Accepted 2026-12-22, decided by the owner ("Add the lookup").
- **Context**: The sign-in notice shows the visitor's IP address and network. Reverse DNS alone names few mobile networks.
- **Options considered**: reverse DNS only; a local IP-to-ASN database file (large, needs regular updates); Team Cymru's free IP-to-ASN service over DNS (chosen).
- **Decision**: `App\Support\ConnectionInfo` asks Team Cymru by DNS TXT, through the server's resolver, for the network announcing the address and then for that network's name. Only the address block is sent (/24 for IPv4, /48 for IPv6). Answers are cached for a day; without one, the reverse DNS name is used and kept for an hour. The lookup runs only in `GET /login/network`, never while the login page or a sign-in is handled.
- **Consequences**: A third party (and the DNS resolvers between) can see that somebody in an address block opened the page. No email, full address or account data is sent. The name is information only and never decides access. If the service stops, the page falls back to reverse DNS.

## 12. Risks and Trade-offs

| ID | Risk | Likelihood | Impact | Mitigation | Owner / Task |
|---|---|---|---|---|---|
| R-1 | Meta messaging limit (250 unique users per 24 h for a new portfolio, shared by both numbers) is exceeded by invoice runs | High at launch | High: reminders deferred by hours or days | Verify the business before go-live (raises to 2,000); phase rollout (enable low-volume rules first); `MessagingLimitGuard` with priorities; monitor tier | Operator / T-13, T-21 |
| R-2 | Shared host restricts cron frequency, kills long CLI runs or caps entry processes | Medium | Medium: slower notifications, inbox lag | T-01 host check decides intervals; 45 s budgets; inline-after-ack; evolution trigger to a VPS (§16) | T-01 |
| R-3 | Duplicate WhatsApp message after a timeout once Meta has already accepted (no idempotency key) | Low | Medium: a client gets the same reminder twice | Unknown-outcome protocol (ADR-006); a single requeue at most | T-13 |
| R-4 | Template rejected, paused or recategorised (utility → marketing) | Medium | Medium: notifications stop or cost more | Daily sync plus webhook; auto-disable rules with an alert; keep templates transactional, without promotional wording | T-11 |
| R-5 | Single host: if the WHMCS-1 account is down, the central app is down | Medium | Medium | Outboxes buffer; Meta retries webhooks (up to 7 days `[VERIFY]`); nightly off-site backups; 4 h RTO runbook | T-22 |
| R-6 | A WHMCS upgrade changes hook parameters, email template names or merge fields | Medium | Medium | Mapper tests against recorded hook payloads; addon logs schema mismatches; staging WHMCS upgraded first | T-07 |
| R-7 | Wrong customer match or cross-installation data exposure (higher with the shared number, ADR-007) | Medium | High: privacy breach | No auto-pick on ambiguity; composite FK; policy tests; manual link audited | T-16, T-23 |
| R-8 | Secret leakage (Meta token, signing secrets) on a shared host | Low | High | `.env` 600 outside the docroot; DB secrets encrypted with APP_KEY; rotation procedures; no secrets in logs | T-02, T-05 |
| R-9 | No valid consent, giving a WhatsApp policy breach or data-protection complaint | Medium | High: number quality drops, possible ban | ADR-012 opt-in default; STOP handling; Q-3 | Operator / T-12 |
| R-10 | Utility messages are billable even inside the window from 2026-10-01; cost is higher than expected | High | Low–Medium | Rules default off; cost visible from `pricing` on status webhooks (stored `billable`, `pricing_category`); monthly count on /monitoring | T-15, T-21 |
| R-11 | Laravel vendor size exceeds the inode or disk quota | Low | Medium | T-01 measures headroom; fallback per ADR-001 | T-01 |
| R-12 | Meta moves users to business-scoped user IDs (BSUID) instead of phone numbers | Low–Medium | Medium: matching by phone weakens | `wa_contacts.bsuid` column; matcher falls back to manual link | T-15 |

**Trade-offs accepted knowingly**:
- Notification latency of minutes, not seconds, in exchange for no daemons.
- 99.5% availability on a single shared host.
- The directory snapshot can be minutes stale.
- A narrow duplicate-send window.
- The addon sends allowlisted payloads even for disabled rules.
- Laravel's footprint in exchange for vetted security primitives.

## 13. Implementation Plan (for coding agents)

### 13.1 Phases
- **Phase 0, Host check (blocks everything)**: T-01. Its report may change ADR-001, ADR-003 and §10.1 cron intervals.
- **Phase 1, Foundation**: T-02 to T-05. The central skeleton, schema, admin auth and installation API.
- **Phase 2, WHMCS integration**: T-06 to T-10. Addon, capture, dispatch, ingestion and directory.
- **Phase 3, Outbound notifications**: T-11 to T-13. Meta adapter, templates, planner and sender.
- **Phase 4, Inbound messaging**: T-14 to T-16. Webhook pipeline, processing and matching.
- **Phase 5, Dashboard**: T-17 to T-20. Inbox, replies, customer panel and SSO.
- **Phase 6, Hardening**: T-21 to T-23. Monitoring, backups, isolation and failure tests, then go-live with rules enabled gradually.

### 13.2 Task list
| ID | Task | Files (create/modify) | Depends on | Acceptance criteria | Verify with |
|---|---|---|---|---|---|
| T-01 | Host capability check (FR-20) §10.1 §3.2 ADR-003 ADR-011 | `tools/hostcheck/hostcheck.php` (create) | – | One CLI run prints: PHP CLI and web versions, extensions (pdo_mysql, curl, openssl, sodium, mbstring, intl, fileinfo, json), memory and execution limits, MySQL/MariaDB version, `fastcgi_finish_request` and `litespeed_finish_request` availability, outbound HTTPS to graph.facebook.com, disk and inode headroom, mysqldump/openssl binaries. Docroot exposure test instructions. Output JSON + human summary | `php tools/hostcheck/hostcheck.php --cli` |
| T-02 | Central skeleton, lean Laravel profile ADR-001 ADR-011 §10.4 §9.3 | `central/composer.json`, `central/config/**`, `central/bootstrap/**`, `central/.env.example`, `central/routes/web.php`, `central/routes/api.php`, `central/routes/console.php`, `.github/workflows/ci.yml`, `deploy/deploy.sh`, `deploy/cron.txt` (create) | T-01 | Database drivers for session/cache; no Redis packages; log redaction processor; security headers middleware; `/up` health route; CI runs lint + tests; `.env.example` lists every §10.4 var | `cd central && php artisan test` |
| T-03 | Schema migrations §7.1 §7.2 ADR-002 | `central/database/migrations/2026_12_16_000001_create_core_tables.php` (create), models under `central/app/Domain/**` (create) | T-02 | All §7.1 tables, keys, FKs (including the composite isolation FK) and indexes; models with casts; `MessageStatusMachine` with the rank table; `Lease` helper with a concurrency test (two claimers never get the same row) | `cd central && php artisan test --filter=SchemaTest` |
| T-04 | Admin auth, roles, scoping, audit (FR-15) §9.1 ADR-009 | `central/app/Http/Controllers/Auth/LoginController.php`, `central/app/Domain/Admin/Admin.php`, `central/app/Domain/Admin/ConversationPolicy.php`, `central/app/Domain/Audit/Audit.php`, `central/resources/views/auth/login.blade.php`, `central/app/Http/Controllers/Settings/AdminController.php`, `central/resources/views/settings/admins.blade.php` (create) | T-03 | Login throttled and audited; argon2id; session regenerated; super_admin vs agent; `visibleInstallationIds()`; `artisan wagw:admin:create` for the first super admin | `cd central && php artisan test --filter=AuthTest` |
| T-05 | Installations, HMAC API, status/heartbeat/stats FR-3 FR-19 §8.1 §9.1 ADR-005 | `central/app/Domain/Integrations/HmacSigner.php`, `central/app/Domain/Integrations/InstallationRegistry.php`, `central/app/Http/Middleware/VerifyInstallationSignature.php`, `central/app/Http/Controllers/Api/HeartbeatController.php`, `central/app/Http/Controllers/Api/StatusController.php`, `central/app/Http/Controllers/Settings/InstallationController.php`, `central/resources/views/settings/installations.blade.php` (create) | T-04 | Valid signature passes; wrong secret, stale timestamp, reused nonce and unknown installation each give 401 with distinct codes; the previous secret works for 24 h after rotation; the new secret is shown once; status reports clock skew | `cd central && php artisan test --filter=HmacTest` |
| T-06 | Addon skeleton: config, activate, admin page, test connection, logs, unread FR-3 FR-19 §10.4 §7.1 | `whmcs-addon/modules/addons/wagw/wagw.php`, `whmcs-addon/modules/addons/wagw/templates/admin.tpl`, `whmcs-addon/modules/addons/wagw/lib/Outbox/Outbox.php`, `whmcs-addon/modules/addons/wagw/lib/Dispatch/Client.php`, `whmcs-addon/composer.json` (create) | T-05 | Activation creates `mod_wagw_outbox` and `mod_wagw_log` idempotently; the config validates the URL (https only) and secret length; Test Connection shows the installation name and clock skew or a clear error; the log viewer is paginated; unread count shown; addon function names verified against the WHMCS addon docs `[VERIFY]` | `cd whmcs-addon && composer test -- --filter OutboxTest` |
| T-07 | Event capture hooks and mapper (FR-1) §8.2 ADR-004 §3.4 | `whmcs-addon/modules/addons/wagw/hooks.php`, `whmcs-addon/modules/addons/wagw/lib/Capture/EventMapper.php`, `whmcs-addon/modules/addons/wagw/lib/Capture/ClientSnapshot.php`, `whmcs-addon/tests/EventMapperTest.php` (create) | T-06 | Every §8.2 event mapped with its event_key; money converted to minor units by string math (no float); allowlist enforced (test feeds merge fields containing `service_password` and asserts it is absent); hooks wrapped in try/catch Throwable; `EmailPreSend` never modifies the email; staging note records the real `InvoicePaymentReminder` type values | `cd whmcs-addon && composer test -- --filter EventMapperTest` |
| T-08 | Dispatcher cron + AfterCronJob fallback + backfill (FR-2) §9.2 ADR-004 | `whmcs-addon/modules/addons/wagw/lib/Dispatch/Dispatcher.php`, `whmcs-addon/modules/addons/wagw/cron/dispatch.php`, `whmcs-addon/tests/DispatcherTest.php` (create) | T-07 | GET_LOCK single runner; batches of 50; per-event results applied; backoff 1 min doubling to 60 min; 40 s budget; heartbeat each run; client backfill pages 200 clients per run as `client.upserted`; prunes old rows | `cd whmcs-addon && composer test -- --filter DispatcherTest` |
| T-09 | Event ingestion endpoint (FR-2) §8.1 §8.2 ADR-004 | `central/app/Http/Controllers/Api/EventController.php`, `central/app/Domain/Events/EventIngestor.php`, `central/app/Domain/Events/EventSchema.php`, `central/tests/Feature/EventIngestionTest.php` (create) | T-05 | Batch above 50 gives 413; each event validated against its schema; duplicates return `duplicate`; invalid events `rejected` with a reason while the rest are accepted; one transaction per event, not per batch | `cd central && php artisan test --filter=EventIngestionTest` |
| T-10 | Contact directory and phone normalization FR-6 FR-9 §7.3 ADR-008 ADR-012 | `central/app/Domain/Contacts/PhoneNormalizer.php`, `central/app/Domain/Contacts/DirectoryUpserter.php` (create) | T-09 | Upsert only when the snapshot hash changes; E.164 via libphonenumber with the client's country; invalid numbers stored raw with NULL e164; consent field mapped | `cd central && php artisan test --filter=ContactDirectoryTest` |
| T-11 | Meta adapter, error classifier, template sync FR-5 FR-7 §8.3 §8.4 ADR-006 | `central/app/Domain/WhatsApp/WhatsAppGateway.php`, `central/app/Domain/WhatsApp/CloudApiGateway.php`, `central/app/Domain/WhatsApp/ErrorClassifier.php`, `central/app/Domain/WhatsApp/FakeGateway.php`, `central/app/Domain/Templates/TemplateSync.php`, `central/app/Http/Controllers/Settings/TemplateController.php`, `central/resources/views/settings/templates.blade.php`, `central/app/Console/Commands/DoctorCommand.php` (create) | T-03 | Pinned version from env; explicit timeouts; connect-timeout vs operation-timeout distinguished; recorded fixtures for success and error payloads; templates upserted with status; `wagw:doctor` validates token and phone numbers; contract test group runs against the test number | `cd central && php artisan test --filter=CloudApiGatewayTest` |
| T-12 | Notification rules and planner FR-4 FR-5 FR-6 §7.2 ADR-012 ADR-004 | `central/app/Domain/Notifications/NotificationRule.php`, `central/app/Domain/Notifications/NotificationPlanner.php`, `central/app/Domain/Notifications/RecipientResolver.php`, `central/app/Domain/Templates/TemplateRenderer.php`, `central/app/Domain/Events/EventProcessor.php`, `central/app/Http/Controllers/Settings/RuleController.php`, `central/resources/views/settings/rules.blade.php` (create) | T-10, T-11 | All rules seeded disabled per installation; rule preview renders sample payload; planner produces exactly one message per (event, rule) even when run twice; skip reasons recorded; consent and opt-out respected; template must be APPROVED | `cd central && php artisan test --filter=NotificationPlannerTest` |
| T-13 | Outbound sender + runner + messaging-limit guard (FR-7) §9.2 §7.2 ADR-003 ADR-006 | `central/app/Domain/Outbound/OutboundSender.php`, `central/app/Domain/Notifications/MessagingLimitGuard.php`, `central/app/Console/Commands/RunCommand.php`, `central/tests/Unit/OutboundSenderTest.php` (create) | T-12 | Lease claim; priority order; 45 s budget; backoff schedule; unknown-outcome protocol incl. single requeue; auth errors pause sending 15 min; guard defers by priority; `runner.last_success` written | `cd central && php artisan test --filter=OutboundSenderTest` |
| T-14 | Meta webhook endpoint (FR-8) §6.2 §8.3 ADR-003 | `central/app/Http/Controllers/Webhook/MetaWebhookController.php`, `central/app/Http/Middleware/VerifyMetaSignature.php`, `central/tests/Feature/WebhookTest.php` (create) | T-03 | GET echoes challenge only with the correct verify token; POST: signature checked on raw bytes before parse; 1 MB cap; stored with payload_sha256 dedupe; 200 in under 250 ms p95 locally; inline processing after finish-request when available; route excluded from maintenance mode and CSRF | `cd central && php artisan test --filter=WebhookTest` |
| T-15 | Webhook processing: inbound, statuses, templates, media FR-7 FR-8 FR-14 §6.2 §6.3 §7.2 | `central/app/Domain/Webhooks/WebhookProcessor.php`, `central/app/Domain/Webhooks/InboundMessageHandler.php`, `central/app/Domain/Webhooks/StatusHandler.php`, `central/app/Domain/Webhooks/TemplateStatusHandler.php`, `central/app/Domain/Webhooks/MediaFetcher.php`, `central/app/Domain/Conversations/ConversationService.php`, `central/app/Domain/Conversations/CustomerServiceWindow.php` (create) | T-14, T-13 | Duplicate wamid ignored; out-of-order statuses keep the highest rank; unknown-outcome resolution via callback data; pricing fields stored; template pause auto-disables rules; media downloaded with bearer token, size-capped, stored outside docroot; STOP sets opted_out_at; window anchor updated | `cd central && php artisan test --filter=WebhookProcessingTest` |
| T-16 | Contact matching and manual link (FR-9) §6.2 §7.3 ADR-007 ADR-008 | `central/app/Domain/Contacts/ContactMatcher.php`, `central/app/Http/Controllers/Dashboard/ContactLinkController.php`, `central/app/Domain/Integrations/WhmcsApiClient.php` (create) | T-15 | Shared number (ADR-007): matches across both installations and applies the routing rules there (one installation → set; both → cross-installation thread with `installation_id` NULL); 0 gives unmatched, 2+ gives ambiguous (never auto-picked); manual link audited and never overwritten by automatic matching; search scoped to visible installations; External API fallback search | `cd central && php artisan test --filter=ContactMatcherTest` |
| T-17 | Inbox, conversation view, polling, read/unread/archive FR-10 FR-11 FR-13 §8.1 §9.4 ADR-010 | `central/app/Http/Controllers/Dashboard/InboxController.php`, `central/app/Http/Controllers/Dashboard/PollController.php`, `central/app/Http/Controllers/Dashboard/ConversationController.php`, `central/app/Http/Controllers/Dashboard/MediaController.php`, `central/resources/views/inbox.blade.php`, `central/resources/views/conversation.blade.php`, `central/public/assets/app.js` (create) | T-16 | Filters (all, unread, read, unmatched, installation 1, installation 2), search by name, phone and content; keyset pagination; window status and countdown; delivery ticks distinguish accepted, delivered and read; responsive at 360 px; poll backs off when hidden | `cd central && php artisan test --filter=InboxTest` |
| T-18 | Admin replies: text in window, template outside, media FR-11 FR-14 §6.4 §8.1 | `central/app/Http/Controllers/Dashboard/ReplyController.php` (create), `central/resources/views/conversation.blade.php` (modify) | T-17 | The server rejects free text when the window is closed (422 window_closed) even if the UI is bypassed; template picker with params; persisted before the send; 201 or 202 semantics; image/pdf upload to Meta then send by media id (Later flag) | `cd central && php artisan test --filter=ReplyTest` |
| T-19 | Customer information panel (FR-12) §7.4 ADR-008 | `central/app/Http/Controllers/Dashboard/CustomerPanelController.php` (create), `central/app/Domain/Integrations/WhmcsApiClient.php` (modify) | T-17 | Shows name, installation, client id, email, phone, status, services, domains, unpaid invoices, profile link; 5 min cache; WHMCS down gives a directory-only panel with a notice; read-only API role documented | `cd central && php artisan test --filter=CustomerPanelTest` |
| T-20 | SSO from WHMCS FR-16 FR-19 §6.5 ADR-009 | `whmcs-addon/modules/addons/wagw/lib/Sso/SsoToken.php` (create), `whmcs-addon/modules/addons/wagw/wagw.php` (modify), `central/app/Http/Controllers/Auth/SsoController.php`, `central/app/Domain/Admin/SsoVerifier.php` (create) | T-18, T-06 | Token TTL 60 s, jti single-use, POST only; unmapped admin gets 403 with an audit entry; replayed token gets 403; session regenerated | `cd central && php artisan test --filter=SsoTest` |
| T-21 | Monitoring page, notification history, alerts (FR-17) §9.3 | `central/app/Domain/Monitoring/HealthSnapshot.php`, `central/app/Domain/Monitoring/AlertEvaluator.php`, `central/app/Http/Controllers/Dashboard/MonitoringController.php`, `central/app/Http/Controllers/Dashboard/NotificationController.php`, `central/resources/views/monitoring.blade.php`, `central/resources/views/notifications.blade.php` (create) | T-13, T-15 | Every §9.3 alert implemented and de-duplicated hourly; monitoring separates accepted from delivered from read; manual retry only for eligible rows; monthly billable count | `cd central && php artisan test --filter=MonitoringTest` |
| T-22 | Backups, prune, replay (FR-18) §10.6 §7.6 | `central/app/Console/Commands/BackupCommand.php`, `central/app/Console/Commands/PruneCommand.php` (create) | T-13 | Encrypted dump with rotation; off-site copy behind an interface (target per Q-5); prune in batches; `wagw:replay --from` skips events whose messages are accepted; restore drill documented | `cd central && php artisan test --filter=BackupTest` |
| T-23 | Isolation, concurrency and failure-injection suite FR-7 FR-8 FR-9 FR-15 §9.1 §9.2 §15 | `central/tests/Feature/IsolationTest.php` (create), `central/tests/Unit/OutboundSenderTest.php` (modify) | T-20, T-21 | Agent of installation 1 gets 403 on every installation 2 route; a shared-number thread matching both installations is hidden from single-installation agents; unmatched threads are visible to super admins only; two runners in parallel never double-send; webhook duplicate and out-of-order fixtures pass; Meta timeout after write gives at most one duplicate send; WHMCS-down and central-down scenarios recover | `cd central && php artisan test --group=hardening` |

### 13.3 Handoff
Generated by `scripts/handoff.py`: agent rule files, `tasks/T-xx.md` (each with a ready-to-paste prompt), `tasks/README.md` (waves) and `tasks.json` (status). Don't hand-edit them; change this document and re-run.

## 14. Agent Guardrails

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

## 15. Testing Strategy

| Level | Scope | Tooling | Runs in CI? |
|---|---|---|---|
| Unit | Mapper allowlist and money conversion, HMAC canonicalization, phone normalization, status machine, error classifier, renderer, window calculator, limit guard | Pest/PHPUnit; addon PHPUnit with WHMCS stubs | yes |
| Integration | Lease claiming against MySQL 8, ingestion, planner idempotency, webhook pipeline with recorded Meta fixtures (valid, invalid signature, duplicate, out-of-order, unknown types, media) | Laravel feature tests, MySQL service container | yes |
| Contract / sandbox | Send a template, text and media to the Meta test number; template sync; media download | `php artisan test --group=contract` with real token | scheduled (weekly) |
| E2E | Staging WHMCS: create client, invoice, mark paid, suspend; message arrives; reply from the phone appears in the inbox; reply from the dashboard | Manual checklist + scripted WHMCS API actions | pre-release |
| Load | Simulate 2,000 queued notifications and 50 webhooks a minute on staging; measure drain time, LVE CPU/IO and memory | Artisan seeder + staging host | pre-launch |
| Failure injection | Meta timeout after write; Meta 500; central down for 2 h (outbox backlog drains); WHMCS API down; two runners concurrently; clock skew 400 s | FakeGateway modes, test doubles, manual on staging | yes (unit/feature) + pre-launch |

## 16. Evolution Path

| Trigger (measured) | Next step | Prepared by (seam already in place) |
|---|---|---|
| Notification p95 above 10 min for 2 weeks, or a burst drain above 30 min | Parallel sends with `Http::pool` (4 concurrent) in the sender | `OutboundSender` sends through `WhatsAppGateway`; leases are already concurrency-safe |
| Host kills runs, cron limited to 15 min or more, or LVE throttling seen in T-01 / load test | Move the central app to a small VPS (Docker Compose or Coolify) with a real queue worker; keep the same code and DB schema | Runner logic is in domain services; Laravel queue driver swap; no cPanel-specific code outside `deploy/` |
| A third WHMCS installation | Add an installation row + addon install; no code change | `installations` table, per-installation rules, secrets and scoping |
| More than 5 admins working conversations concurrently | Assignment, internal notes, collision indicator | `conversations` can gain `assigned_admin_id`; audit already records actors |
| Inbound volume above 2,000 a day or search slow (p95 above 1 s) | Partition `messages` by year or move search to a dedicated index | FULLTEXT indexes isolated in `ConversationService::search` |
| Meta adds an idempotency key | Use it and drop the unknown-outcome wait | `CloudApiGateway::send` single place |

## 17. Assumptions, Open Questions, Verification Items

Implementation deltas from this document (all 23 tasks built 2026-12-17) are recorded in [AS_BUILT.md](AS_BUILT.md).

### Assumptions
- About 2,500 active clients per installation; about 850 notifications a day, 1,500 on invoice-run days; about 150 inbound messages a day; 3 admins.
- The cPanel account is shared hosting with no root. The design is valid with root too.
- The host offers at least one-minute cron, PHP CLI 8.2+, MySQL 8 / MariaDB 10.6+, and outbound HTTPS. T-01 confirms.
- Both WHMCS installations run WHMCS 9.x; the central app needs PHP 8.3+ on the WHMCS-1 account (Laravel 13).
- A Meta Business portfolio and phone numbers can be created and verified by the operator.
- 1–2 engineers plus coding agents.
- Retention: messages 3 years, media 1 year.
- A staging subdomain on the same account is acceptable.

### Open questions
| ID | Question | Who decides | Blocks |
|---|---|---|---|
| Q-1 | ~~Approve Laravel (lean profile) over plain PHP?~~ **Decided 2026-12-16: Laravel approved** (ADR-001) | Owner | – |
| Q-2 | ~~Number topology?~~ **Decided 2026-12-16: one shared number** (ADR-007) | Owner | – |
| Q-9 | Which display name does the shared number use, and do templates carry the brand as a parameter or exist per installation? | Business owner | T-11 template setup |
| Q-3 | Consent model: explicit opt-in via custom field (default), or another lawful basis? How will existing clients opt in? Which country's data-protection law applies? | Business owner + legal | Enabling any rule in production (T-12 go-live) |
| Q-4 | Is the Meta business verified? Which messaging-limit tier applies today? | Business owner | Go-live of invoice rules (R-1) |
| Q-5 | Off-site backup target (SFTP on the WHMCS-2 host, S3-compatible bucket, other)? | Owner | T-22 |
| Q-6 | Exact subdomain and which WHMCS-1 domain hosts it? | Owner | T-02 deploy |
| Q-7 | Which events should be enabled at launch, and in what order (recommended: invoice.paid, service.activated, ticket.replied first; reminders after the tier reaches 2,000+)? | Business owner | Go-live |
| Q-8 | Is SSO required for the first release, or is local login acceptable until Phase 5? | Owner | T-20 scheduling |
| Q-10 | ~~ADR-006 amendment for a second timeout?~~ **Decided 2026-12-17: accepted** (one more 15-min callback window before `failed`; at most 2 sends) | Owner | – |
| Q-11 | ~~Other installation's messages in a linked shared thread?~~ **Decided 2026-12-17: hidden** from admins who cannot see that installation (`ConversationPolicy::scopeVisibleMessages`) | Owner | – |
| Q-12 | ~~SSO clock leeway?~~ **Decided 2026-12-17: 10 s** (a token is accepted at most 70 s after issue; both hosts run NTP) | Owner | – |
| Q-13 | ~~Who sees unmatched threads?~~ **Decided 2026-12-17: super admins and agents granted every installation** (ADR-007) | Owner | – |

### To verify
- Meta webhook retry duration for WhatsApp (7 days per the throughput doc vs 36 h on the generic Graph page).
- Latest Graph API version (v27.0 seen 2026-12-16).
- Exact error codes: messaging limit reached, token invalid, re-engagement, invalid recipient.
- Whether template messages to recipients with an open window count toward the messaging limit.
- Whether "welcome" templates get classed as MARKETING.
- WhatsApp Business opt-in policy wording.
- Meta test number availability; whether Meta has any message-status query API.
- Phone numbers must not be active on the WhatsApp app before Cloud API registration.
- BSUID rollout and when `wa_id` might be absent.
- WHMCS `InvoicePaymentReminder` type values; whether `AfterModule*` hooks fire for cron-automated actions.
- `AfterRegistrarRegistration` / `AfterRegistrarRenewal` parameters.
- Exact WHMCS email template names for payment-failed and domain renewal notices.
- ~~WHMCS addon function names~~ (verified 2026-12-16); upgrade semantics; whether password-type addon settings are encrypted and `decrypt()` returns the plaintext.
- Staging: GET_LOCK on the WHMCS connection, how often WHMCS runs `AfterCronJob`, whether `init.php` boots from crontab, whether WhatsApp/consent custom fields are saved before `ClientAdd` fires, `WHMCS\Session::get('adminid')` for SSO, the `EmailPreSend` relid meanings, Meta webhook/media sha256 format.
- WHMCS External API command names, API roles and IP restriction.
- WHMCS system cron frequency recommendation.
- Laravel current version and its PHP requirement.
- Host: symlinked docroot, composer availability, cron minimum interval, inode quota, finish-request support.

### Not inspected
- WHMCS-1 and WHMCS-2 installations (version, custom hooks, custom fields, email templates in use) `[UNVERIFIED]`.
- The cPanel account's real limits and PHP/MySQL versions `[UNVERIFIED]`. T-01 inspects them.
- The Meta Business Manager setup `[UNVERIFIED]`.

## 18. Glossary and References
- **WABA**: WhatsApp Business Account. **Portfolio**: Meta business portfolio, the unit of messaging limits.
- **wamid**: WhatsApp message ID returned on send and in status webhooks. **wa_id**: the sender's WhatsApp ID (digits). **BSUID**: business-scoped user ID.
- **Customer service window (CSW)**: 24 h from the user's last inbound message, during which free-form messages are allowed.
- **Outbox**: a table written locally and relayed later, so the producer never blocks on the network.
- **Lease**: a claim token with an expiry on a work row, giving safe concurrent processing without SKIP LOCKED.
- **Unknown outcome**: a send whose request reached Meta but whose response was lost.
- References (read 2026-12-16):
  - Meta: developers.facebook.com/docs/graph-api/webhooks/getting-started; /docs/whatsapp/cloud-api/webhooks/components; /documentation/business-messaging/whatsapp/messages/send-messages; …/webhooks/reference/messages/status; /docs/whatsapp/throughput; …/whatsapp/messaging-limits; /docs/whatsapp/cloud-api/reference/media; …/whatsapp/access-tokens; /docs/whatsapp/pricing; /docs/whatsapp/business-management-api/message-templates; …/webhooks/reference/message_template_status_update
  - WHMCS: developers.whmcs.com/hooks/hook-index/; /hooks-reference/{client, invoices-and-quotes, module, domain, ticket, cron, everything-else}/; /addon-modules/; /api/internal-api/; docs.whmcs.com/releases/9-1/9-1-release-notes; docs.whmcs.com/9-1/customization/single-sign-on-into-whmcs/
  - Patterns: Segment "Centrifuge" (2018), Segment "Goodbye Microservices" (2018), Shopify "Deconstructing the Monolith" (2019), Slack "Scaling Slack's Job Queue" (2020), Chris Richardson, microservices.io "Transactional outbox".
