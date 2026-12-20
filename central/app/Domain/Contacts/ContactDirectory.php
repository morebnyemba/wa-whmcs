<?php

namespace App\Domain\Contacts;

use App\Domain\Admin\Admin;
use App\Domain\Admin\ConversationPolicy;
use App\Domain\Conversations\Conversation;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * The Contacts page (0.2.7): a read-only view over the whmcs_clients directory and the WhatsApp contacts
 * of visible conversations. Every query is scoped by Admin::visibleInstallationIds() (clients) or
 * ConversationPolicy::scopeVisible (WhatsApp contacts).
 */
class ContactDirectory
{
    public const PER_PAGE = 25;

    public const FILTERS = ['all', 'whatsapp', 'consent', 'no_consent', 'conversations'];

    /**
     * WHMCS clients, newest name match first.
     *
     * @param  array{q?: string, installation?: ?int, filter?: string}  $f
     */
    public function clients(Admin $admin, array $f): LengthAwarePaginator
    {
        $query = WhmcsClient::query()->with('installation')->withCount('conversations');
        $visible = $admin->visibleInstallationIds();
        $query->whereIn('installation_id', $visible === [] ? [0] : $visible);

        if (! empty($f['installation'])) {
            $query->where('installation_id', (int) $f['installation']);
        }

        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') {
            $query->where(function (Builder $w) use ($q) {
                $like = self::like($q).'%';
                $w->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like)
                    ->orWhere('company', 'like', $like)->orWhere('email', 'like', $like);
                $parts = preg_split('/\s+/', $q, 2);
                if (count($parts) === 2) {
                    $w->orWhere(fn (Builder $n) => $n->where('first_name', 'like', self::like($parts[0]).'%')
                        ->where('last_name', 'like', self::like($parts[1]).'%'));
                }
                $digits = preg_replace('/\D+/', '', $q) ?? '';
                if (strlen($digits) >= 4) {
                    $w->orWhere('phone_e164', 'like', '%'.$digits.'%')->orWhere('whatsapp_e164', 'like', '%'.$digits.'%');
                }
                if (ctype_digit($q)) {
                    $w->orWhere('whmcs_client_id', (int) $q);
                }
            });
        }

        match ($f['filter'] ?? 'all') {
            'whatsapp' => $query->whereNotNull('whatsapp_e164'),
            'consent' => $query->where('whatsapp_consent', DirectoryUpserter::CONSENT_GRANTED),
            'no_consent' => $query->where('whatsapp_consent', '!=', DirectoryUpserter::CONSENT_GRANTED),
            'conversations' => $query->has('conversations'),
            default => null,
        };

        return $query->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->paginate(self::PER_PAGE)->withQueryString();
    }

    /**
     * WhatsApp contacts: one row per visible conversation, most recent first.
     *
     * @param  array{q?: string, installation?: ?int}  $f
     */
    public function whatsapp(Admin $admin, array $f): LengthAwarePaginator
    {
        $query = Conversation::query()->select('conversations.*')->with(['waContact', 'client', 'installation']);
        ConversationPolicy::scopeVisible($query, $admin);
        if (! empty($f['installation'])) {
            $query->where('conversations.installation_id', (int) $f['installation']);
        }
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') {
            $digits = preg_replace('/\D+/', '', $q) ?? '';
            $query->whereHas('waContact', function (Builder $w) use ($q, $digits) {
                $w->where('profile_name', 'like', '%'.self::like($q).'%');
                if (strlen($digits) >= 4) {
                    $w->orWhere('wa_id', 'like', '%'.$digits.'%');
                }
            });
        }

        return $query->orderByDesc('conversations.last_message_at')->orderByDesc('conversations.id')
            ->paginate(self::PER_PAGE)->withQueryString();
    }

    /** Conversations linked to a client that this admin may open. */
    public function conversationsOf(Admin $admin, WhmcsClient $client)
    {
        $query = Conversation::query()->with(['waContact', 'installation'])->where('whmcs_client_ref_id', $client->id);
        ConversationPolicy::scopeVisible($query, $admin);

        return $query->orderByDesc('last_message_at')->limit(20)->get();
    }

    private static function like(string $value): string
    {
        return addcslashes($value, '\\%_');
    }
}
