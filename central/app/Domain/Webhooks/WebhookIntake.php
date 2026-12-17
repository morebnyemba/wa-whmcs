<?php

namespace App\Domain\Webhooks;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Persist-only intake for a verified Meta webhook delivery (ARCHITECTURE.md §6.2, ADR-003).
 * Exact-duplicate deliveries collapse on webhook_events.payload_sha256 (INSERT IGNORE); item-level
 * dedupe (wamid, status rank) happens later in WebhookProcessor (T-15).
 */
final class WebhookIntake
{
    /**
     * Stores the raw, already signature-checked body. Returns the row id (existing row for a duplicate)
     * and whether this call inserted it.
     *
     * @param  array<string, mixed>  $payload  the decoded $raw
     * @return array{id: int, inserted: bool}
     */
    public function store(string $raw, array $payload): array
    {
        $sha = hash('sha256', $raw);
        $now = now()->format('Y-m-d H:i:s');

        $inserted = DB::table('webhook_events')->insertOrIgnore([
            'payload_sha256' => $sha,
            'phone_number_id' => self::phoneNumberId($payload),
            'payload' => $raw,
            'status' => 'received',
            'attempts' => 0,
            'next_attempt_at' => $now,
            'received_at' => $now,
        ]) === 1;

        $id = (int) DB::table('webhook_events')->where('payload_sha256', $sha)->value('id');
        if ($id === 0) {
            // INSERT IGNORE also swallows non-duplicate errors (MySQL downgrades them to warnings). Never ack
            // a delivery that was not stored: fail with 500 so Meta retries it.
            throw new RuntimeException('Webhook delivery could not be stored.');
        }

        return ['id' => $id, 'inserted' => $inserted];
    }

    /**
     * First entry[].changes[].value.metadata.phone_number_id, if any (tolerant reader).
     *
     * @param  array<string, mixed>  $payload
     */
    public static function phoneNumberId(array $payload): ?string
    {
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) (is_array($entry) ? ($entry['changes'] ?? []) : []) as $change) {
                $id = is_array($change) ? ($change['value']['metadata']['phone_number_id'] ?? null) : null;
                if (is_scalar($id) && (string) $id !== '') {
                    return substr((string) $id, 0, 32);
                }
            }
        }

        return null;
    }
}
