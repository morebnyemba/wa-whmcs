<?php

namespace App\Domain\Integrations;

use App\Domain\Admin\Admin;
use App\Domain\Audit\Audit;
use App\Domain\Contacts\ContactMatcher;
use App\Domain\Conversations\Message;
use App\Domain\Conversations\MessageStatusMachine;
use App\Domain\Documents\InvoiceDocuments;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The one service for WHMCS installations (§5.4 central.integrations): lookup by public id, secrets,
 * secret rotation with a 24 h overlap (ADR-005), API nonces and heartbeats, and deletion (0.2.7).
 */
class InstallationRegistry
{
    /** The previous signing secret stays valid this long after a rotation (ADR-005). */
    public const PREVIOUS_SECRET_TTL_HOURS = 24;

    /** Generated secrets are 32 random bytes as 64 lowercase hex characters. */
    public const SECRET_BYTES = 32;

    public function findByPublicId(string $publicId): ?Installation
    {
        if ($publicId === '' || strlen($publicId) > 26) {
            return null;
        }

        return Installation::query()->where('public_id', $publicId)->first();
    }

    /**
     * Creates an installation with fresh signing and SSO secrets. The plain secrets are returned once and
     * never shown again (only encrypted copies are stored).
     *
     * @return array{installation: Installation, signing_secret: string, sso_secret: string}
     */
    public function create(string $name, string $whmcsBaseUrl, ?Admin $actor = null): array
    {
        $signing = self::generateSecret();
        $sso = self::generateSecret();

        $installation = Installation::create([
            'public_id' => (string) Str::ulid(),
            'name' => $name,
            'whmcs_base_url' => rtrim($whmcsBaseUrl, '/'),
            'signing_secret_enc' => $signing,
            'sso_secret_enc' => $sso,
            'status' => 'active',
        ]);

        Audit::record('installation_created', $installation, ['name' => $name], $installation->id, $actor);

        return ['installation' => $installation, 'signing_secret' => $signing, 'sso_secret' => $sso];
    }

    /**
     * Updates editable fields. WHMCS API credentials are write-only: null or '' keeps the stored value.
     *
     * @param  array{name?: string, whmcs_base_url?: string, status?: string, whmcs_api_identifier?: ?string, whmcs_api_secret?: ?string}  $data
     */
    public function update(Installation $installation, array $data, ?Admin $actor = null): Installation
    {
        $changed = [];
        foreach (['name', 'whmcs_base_url', 'status'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                $value = $field === 'whmcs_base_url' ? rtrim((string) $data[$field], '/') : (string) $data[$field];
                if ($installation->getAttribute($field) !== $value) {
                    $installation->setAttribute($field, $value);
                    $changed[] = $field;
                }
            }
        }
        foreach (['whmcs_api_identifier' => 'whmcs_api_identifier_enc', 'whmcs_api_secret' => 'whmcs_api_secret_enc'] as $key => $column) {
            if (($data[$key] ?? '') !== '' && $data[$key] !== null) {
                $installation->setAttribute($column, (string) $data[$key]);
                $changed[] = $key;
            }
        }

        if ($changed !== []) {
            $installation->save();
            Audit::record('installation_updated', $installation, ['fields' => $changed], $installation->id, $actor);
        }

        return $installation;
    }

    /**
     * Deletes an installation for good (0.2.7, ADR-005 addendum): for a WHMCS site that is gone or was added
     * by mistake. One transaction, no network call. WhatsApp history is kept, never deleted:
     * - conversations that belonged to it become unassigned (installation and client link cleared, unmatched);
     * - its messages stay in those threads with installation, rule and event references cleared; notifications
     *   still waiting to be sent are marked failed through MessageStatusMachine, so nothing is sent for it;
     * - its WhatsApp numbers become shared numbers;
     * - its rules, client directory, received events, nonces and admin access grants are deleted;
     * - an audit entry records who deleted what (audit rows are kept).
     * The WHMCS addon on that site gets "unknown installation" from then on.
     *
     * @return array<string, int> counts of what changed, for the confirmation message
     */
    public function delete(Installation $installation, ?Admin $actor = null): array
    {
        $id = (int) $installation->id;
        $name = (string) $installation->name;
        $publicId = (string) $installation->public_id;

        $counts = DB::transaction(function () use ($id) {
            DB::table('installations')->where('id', $id)->lockForUpdate()->first();
            $now = Carbon::now()->format('Y-m-d H:i:s');
            $clientIds = DB::table('whmcs_clients')->where('installation_id', $id)->pluck('id')->all();
            $ruleIds = DB::table('notification_rules')->where('installation_id', $id)->pluck('id')->all();

            // Notifications not sent yet: fail them, so the runner never sends for a deleted installation.
            $pending = Message::query()->where('installation_id', $id)->where('direction', 'out')
                ->whereIn('status', ['queued', 'deferred'])->get();
            $cancelled = 0;
            foreach ($pending as $message) {
                if (MessageStatusMachine::transition($message, 'failed', [
                    'next_attempt_at' => null, 'error_code' => null, 'error_title' => 'Installation deleted',
                ])) {
                    $cancelled++;
                }
            }

            $messages = DB::table('messages')->where('installation_id', $id)
                ->update(['installation_id' => null, 'rule_id' => null, 'whmcs_event_id' => null, 'updated_at' => $now]);
            if ($ruleIds !== []) {
                DB::table('messages')->whereIn('rule_id', $ruleIds)->update(['rule_id' => null]);
            }
            DB::table('messages')->whereIn('whmcs_event_id', DB::table('whmcs_events')->select('id')->where('installation_id', $id))
                ->update(['whmcs_event_id' => null]);

            $unassign = ['installation_id' => null, 'whmcs_client_ref_id' => null,
                'match_status' => ContactMatcher::STATUS_UNMATCHED, 'updated_at' => $now];
            $conversations = DB::table('conversations')->where('installation_id', $id)->update($unassign);
            if ($clientIds !== []) {
                $conversations += DB::table('conversations')->whereIn('whmcs_client_ref_id', $clientIds)->update($unassign);
            }

            $numbers = DB::table('whatsapp_numbers')->where('installation_id', $id)->update(['installation_id' => null]);
            $clients = DB::table('whmcs_clients')->where('installation_id', $id)->delete();
            $events = DB::table('whmcs_events')->where('installation_id', $id)->delete();
            $rules = DB::table('notification_rules')->where('installation_id', $id)->delete();
            DB::table('used_nonces')->where('installation_id', $id)->delete();
            DB::table('admin_installation_access')->where('installation_id', $id)->delete();
            DB::table('admin_whmcs_identities')->where('installation_id', $id)->delete();
            DB::table('installations')->where('id', $id)->delete();

            return compact('conversations', 'messages', 'cancelled', 'numbers', 'clients', 'events', 'rules');
        });

        $counts['documents'] = app(InvoiceDocuments::class)->forgetInstallation($id); // files: after the commit

        Audit::record('installation_deleted', null, ['installation_id' => $id, 'name' => $name, 'public_id' => $publicId] + $counts, null, $actor);

        return $counts;
    }

    /**
     * Replaces the signing secret. The old one keeps working for PREVIOUS_SECRET_TTL_HOURS so the addon
     * can be updated without downtime. A second rotation inside that window drops the older secret.
     * Returns the new plain secret, to be shown once.
     */
    public function rotateSecret(Installation $installation, ?Admin $actor = null): string
    {
        $new = self::generateSecret();

        DB::transaction(function () use ($installation, $new) {
            $installation->forceFill([
                'signing_secret_prev_enc' => $installation->signing_secret_enc,
                'prev_secret_expires_at' => Carbon::now()->addHours(self::PREVIOUS_SECRET_TTL_HOURS),
                'signing_secret_enc' => $new,
            ])->save();
        });

        Audit::record('secret_rotated', $installation, [
            'previous_valid_until' => $installation->prev_secret_expires_at?->toIso8601String(),
        ], $installation->id, $actor);

        return $new;
    }

    /**
     * Secrets that currently verify a signature: the current one, plus the previous one until it expires.
     *
     * @return list<string>
     */
    public function validSecrets(Installation $installation): array
    {
        $secrets = [(string) $installation->signing_secret_enc];
        $prev = $installation->signing_secret_prev_enc;
        if ($prev !== null && $prev !== '' && $installation->prev_secret_expires_at?->isFuture()) {
            $secrets[] = (string) $prev;
        }

        return array_values(array_filter($secrets, fn (string $s) => $s !== ''));
    }

    /**
     * Marks a nonce as used. Returns false when it was already used and has not expired yet.
     * Portable: insertOrIgnore on the (scope, installation_id, nonce) primary key.
     */
    public function consumeNonce(Installation $installation, string $nonce, string $scope = 'api', int $ttlSeconds = HmacSigner::NONCE_TTL_SECONDS): bool
    {
        $now = Carbon::now();
        $key = ['scope' => $scope, 'installation_id' => $installation->id, 'nonce' => $nonce];

        // An expired row for the same nonce no longer blocks it.
        DB::table('used_nonces')->where($key)->where('expires_at', '<', $now)->delete();

        return DB::table('used_nonces')->insertOrIgnore($key + ['expires_at' => $now->copy()->addSeconds($ttlSeconds)]) === 1;
    }

    /** Deletes expired nonces (all scopes). Called opportunistically by the API middleware and usable from the runner. */
    public function pruneExpiredNonces(): int
    {
        return DB::table('used_nonces')->where('expires_at', '<', Carbon::now())->delete();
    }

    public function recordHeartbeat(Installation $installation, ?string $addonVersion, ?int $outboxBacklog): void
    {
        // Fields the addon left out keep their stored value.
        $installation->forceFill(array_filter([
            'last_heartbeat_at' => Carbon::now(),
            'addon_version' => $addonVersion,
            'outbox_backlog' => $outboxBacklog,
        ], fn ($v) => $v !== null))->save();
    }

    public static function generateSecret(): string
    {
        return bin2hex(random_bytes(self::SECRET_BYTES));
    }
}
