# Task plan: WHMCS WhatsApp Notification and Messaging Gateway

Generated from `docs/architecture/whmcs-whatsapp-gateway/ARCHITECTURE.md`. Status lives in `tasks.json`.
Tasks in the same wave have no dependencies on each other and can run in parallel (separate branches/agents).

| Wave | Task | Title | Depends on | Verify |
|---|---|---|---|---|
| 1 | [T-01](T-01.md) | Host capability check | – | `php tools/hostcheck/hostcheck.php --cli` |
| 2 | [T-02](T-02.md) | Central skeleton, lean Laravel profile | T-01 | `cd central && php artisan test` |
| 3 | [T-03](T-03.md) | Schema migrations | T-02 | `cd central && php artisan test --filter=SchemaTest` |
| 4 | [T-04](T-04.md) | Admin auth, roles, scoping, audit | T-03 | `cd central && php artisan test --filter=AuthTest` |
| 4 | [T-11](T-11.md) | Meta adapter, error classifier, template sync | T-03 | `cd central && php artisan test --filter=CloudApiGatewayTest` |
| 4 | [T-14](T-14.md) | Meta webhook endpoint | T-03 | `cd central && php artisan test --filter=WebhookTest` |
| 5 | [T-05](T-05.md) | Installations, HMAC API, status/heartbeat/stats | T-04 | `cd central && php artisan test --filter=HmacTest` |
| 6 | [T-06](T-06.md) | Addon skeleton: config, activate, admin page, test connection, logs, unread | T-05 | `cd whmcs-addon && composer test -- --filter OutboxTest` |
| 6 | [T-09](T-09.md) | Event ingestion endpoint | T-05 | `cd central && php artisan test --filter=EventIngestionTest` |
| 7 | [T-07](T-07.md) | Event capture hooks and mapper | T-06 | `cd whmcs-addon && composer test -- --filter EventMapperTest` |
| 7 | [T-10](T-10.md) | Contact directory and phone normalization | T-09 | `cd central && php artisan test --filter=ContactDirectoryTest` |
| 8 | [T-08](T-08.md) | Dispatcher cron + AfterCronJob fallback + backfill | T-07 | `cd whmcs-addon && composer test -- --filter DispatcherTest` |
| 8 | [T-12](T-12.md) | Notification rules and planner | T-10, T-11 | `cd central && php artisan test --filter=NotificationPlannerTest` |
| 9 | [T-13](T-13.md) | Outbound sender + runner + messaging-limit guard | T-12 | `cd central && php artisan test --filter=OutboundSenderTest` |
| 10 | [T-15](T-15.md) | Webhook processing: inbound, statuses, templates, media | T-14, T-13 | `cd central && php artisan test --filter=WebhookProcessingTest` |
| 10 | [T-22](T-22.md) | Backups, prune, replay | T-13 | `cd central && php artisan test --filter=BackupTest` |
| 11 | [T-16](T-16.md) | Contact matching and manual link | T-15 | `cd central && php artisan test --filter=ContactMatcherTest` |
| 11 | [T-21](T-21.md) | Monitoring page, notification history, alerts | T-13, T-15 | `cd central && php artisan test --filter=MonitoringTest` |
| 12 | [T-17](T-17.md) | Inbox, conversation view, polling, read/unread/archive | T-16 | `cd central && php artisan test --filter=InboxTest` |
| 13 | [T-18](T-18.md) | Admin replies: text in window, template outside, media | T-17 | `cd central && php artisan test --filter=ReplyTest` |
| 13 | [T-19](T-19.md) | Customer information panel | T-17 | `cd central && php artisan test --filter=CustomerPanelTest` |
| 14 | [T-20](T-20.md) | SSO from WHMCS | T-18, T-06 | `cd central && php artisan test --filter=SsoTest` |
| 15 | [T-23](T-23.md) | Isolation, concurrency and failure-injection suite | T-20, T-21 | `cd central && php artisan test --group=hardening` |

## Dependency graph

```mermaid
flowchart LR
  T01["T-01: Host capability check"]
  T02["T-02: Central skeleton, lean Laravel profile"]
  T01 --> T02
  T03["T-03: Schema migrations"]
  T02 --> T03
  T04["T-04: Admin auth, roles, scoping, audit"]
  T03 --> T04
  T05["T-05: Installations, HMAC API, status/heartbea"]
  T04 --> T05
  T06["T-06: Addon skeleton: config, activate, admin "]
  T05 --> T06
  T07["T-07: Event capture hooks and mapper"]
  T06 --> T07
  T08["T-08: Dispatcher cron + AfterCronJob fallback "]
  T07 --> T08
  T09["T-09: Event ingestion endpoint"]
  T05 --> T09
  T10["T-10: Contact directory and phone normalizatio"]
  T09 --> T10
  T11["T-11: Meta adapter, error classifier, template"]
  T03 --> T11
  T12["T-12: Notification rules and planner"]
  T10 --> T12
  T11 --> T12
  T13["T-13: Outbound sender + runner + messaging-lim"]
  T12 --> T13
  T14["T-14: Meta webhook endpoint"]
  T03 --> T14
  T15["T-15: Webhook processing: inbound, statuses, t"]
  T14 --> T15
  T13 --> T15
  T16["T-16: Contact matching and manual link"]
  T15 --> T16
  T17["T-17: Inbox, conversation view, polling, read/"]
  T16 --> T17
  T18["T-18: Admin replies: text in window, template "]
  T17 --> T18
  T19["T-19: Customer information panel"]
  T17 --> T19
  T20["T-20: SSO from WHMCS"]
  T18 --> T20
  T06 --> T20
  T21["T-21: Monitoring page, notification history, a"]
  T13 --> T21
  T15 --> T21
  T22["T-22: Backups, prune, replay"]
  T13 --> T22
  T23["T-23: Isolation, concurrency and failure-injec"]
  T20 --> T23
  T21 --> T23
```
