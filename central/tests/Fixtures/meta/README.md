Recorded Meta Graph API payloads used by CloudApiGatewayTest, TemplateSyncTest and DoctorCommandTest.
Shapes follow the Meta Cloud API reference pages listed in ARCHITECTURE.md §8.3 (read 2026-12-16).
Ids, numbers and trace ids are anonymised. Re-record from the test number when the Graph version changes
(run `php artisan test --group=contract`).

webhook_*.json are signed Meta webhook deliveries (inbound message, status update) used by WebhookTest (T-14).
