<?php

namespace App\Domain\Contacts;

use App\Domain\Admin\Admin;
use App\Domain\Audit\Audit;
use App\Domain\Integrations\WhmcsApiClient;
use App\Domain\Integrations\WhmcsApiException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * "Sync now" for one client (0.2.7, ADR-008 addendum): reads the client from the WHMCS External API on
 * demand and refreshes the directory row, then refetches services, domains and invoices (skipping the cache).
 *
 * What it changes: name, company, email, country, main phone (raw + E.164) and status, plus api_synced_at.
 * What it never changes: whatsapp_e164 and whatsapp_consent (the API does not carry the addon's custom
 * fields; they keep coming from addon pushes), synced_at and snapshot_hash (they order addon pushes, so a
 * consent change delivered after a sync is never mistaken for stale).
 *
 * The network call happens before the short row-locking transaction, never inside it.
 */
class ClientSync
{
    public function __construct(
        private readonly WhmcsApiClient $whmcs,
        private readonly PhoneNormalizer $phones,
    ) {}

    /**
     * @return array{ok: bool, reason: ?string, message: string, changed: list<string>}
     */
    public function sync(WhmcsClient $client, ?Admin $admin = null): array
    {
        $installation = $client->installation;
        if ($installation === null) {
            return self::result(false, 'not_configured', 'This client\'s installation no longer exists.');
        }

        try {
            $snapshot = $this->whmcs->getClient($installation, (int) $client->whmcs_client_id);
        } catch (WhmcsApiException $e) {
            return self::result(false, $e->reason, WhmcsApiClient::explain($e->reason));
        }
        if ($snapshot === null) {
            return self::result(false, 'not_found', 'WHMCS has no client #'.$client->whmcs_client_id.' any more. It may have been deleted or merged; the directory entry was left as it is.');
        }

        $changed = DB::transaction(function () use ($client, $snapshot) {
            $row = DB::table('whmcs_clients')->where('id', $client->id)->lockForUpdate()->first();
            if ($row === null) {
                return null;
            }
            $country = is_string($snapshot['country']) && preg_match('/^[A-Za-z]{2}$/', $snapshot['country'])
                ? strtoupper($snapshot['country']) : $row->country;
            $phoneRaw = $snapshot['phone_raw'] === null ? null : mb_substr($snapshot['phone_raw'], 0, 64);
            $values = [
                'first_name' => mb_substr((string) $snapshot['first_name'], 0, 100),
                'last_name' => mb_substr((string) $snapshot['last_name'], 0, 100),
                'company' => $snapshot['company'] === null ? null : mb_substr($snapshot['company'], 0, 190),
                'email' => mb_substr((string) $snapshot['email'], 0, 190),
                'country' => $country,
                'phone_raw' => $phoneRaw,
                'phone_e164' => $this->phones->toE164($phoneRaw, $country),
                'client_status' => mb_substr((string) ($snapshot['status'] ?? $row->client_status), 0, 16),
            ];
            $changed = [];
            foreach ($values as $column => $value) {
                if ((string) $row->{$column} !== (string) $value) {
                    $changed[] = $column;
                }
            }
            DB::table('whmcs_clients')->where('id', $client->id)
                ->update($values + ['api_synced_at' => Carbon::now()->utc()->format('Y-m-d H:i:s')]);

            return $changed;
        });
        if ($changed === null) {
            return self::result(false, 'not_found', 'This directory entry was removed while syncing.');
        }

        Audit::record('client_synced', $client->refresh(), ['fields' => $changed], null, $admin);

        // Services, domains and invoices: fetch fresh now so the page shows them straight away.
        $panelNote = '';
        try {
            $this->whmcs->clientPanel($installation, (int) $client->whmcs_client_id, true);
        } catch (WhmcsApiException $e) {
            $this->whmcs->forgetClientPanel((int) $installation->id, (int) $client->whmcs_client_id);
            $panelNote = ' Services and invoices could not be read: '.WhmcsApiClient::explain($e->reason);
        }

        $what = $changed === [] ? 'Already up to date.' : 'Updated: '.implode(', ', array_map(
            fn ($c) => str_replace(['_e164', '_raw', 'client_', '_'], ['', '', '', ' '], $c), $changed)).'.';

        return self::result(true, null, 'Synced from WHMCS. '.$what.$panelNote, $changed);
    }

    /** @return array{ok: bool, reason: ?string, message: string, changed: list<string>} */
    private static function result(bool $ok, ?string $reason, string $message, array $changed = []): array
    {
        return ['ok' => $ok, 'reason' => $reason, 'message' => $message, 'changed' => array_values(array_unique($changed))];
    }
}
