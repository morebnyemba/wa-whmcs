<?php

namespace App\Domain\Admin;

use App\Domain\Contacts\WhmcsClient;
use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\Message;
use Illuminate\Database\Eloquent\Builder;

/**
 * The single authorization rule for conversations and everything hanging off them: messages, media,
 * the customer panel, linking, archiving and retries (§9.1, ADR-007).
 *
 * - installation_id set: visible when it is in admin.visibleInstallationIds().
 * - installation_id NULL and matched/ambiguous/manual (a client of several installations on the shared
 *   number): visible only when the admin can see EVERY installation involved, i.e. every installation
 *   whose WHMCS client matches the contact's wa_id plus every installation a message in the thread carries.
 * - installation_id NULL with no installation involved (unmatched): super admins, or agents who can see
 *   all installations.
 *
 * Inside a visible conversation, a message that carries another installation's installation_id is hidden
 * from admins who cannot see that installation (Q-11, decided 2026-12-17): a thread linked to one
 * installation may still hold notifications sent for another. Messages with installation_id NULL stay
 * visible. Use scopeVisibleMessages() for message queries and messageVisibleTo() for a single message.
 *
 * Both roles may read, reply, link, archive and retry inside what they can see (§9.1). Disabled admins
 * are denied everything. Use via Gate: `Gate::authorize('reply', $conversation)`,
 * `Gate::authorize('link', [$conversation, $client])`; for messages and media authorize their conversation.
 */
class ConversationPolicy
{
    public function before(Admin $admin): ?bool
    {
        return $admin->isActive() ? null : false;
    }

    public function view(Admin $admin, Conversation $conversation): bool
    {
        return $this->canSee($admin, $conversation);
    }

    public function reply(Admin $admin, Conversation $conversation): bool
    {
        return $this->canSee($admin, $conversation);
    }

    public function archive(Admin $admin, Conversation $conversation): bool
    {
        return $this->canSee($admin, $conversation);
    }

    public function retry(Admin $admin, Conversation $conversation): bool
    {
        return $this->canSee($admin, $conversation);
    }

    /** Link targets must belong to an installation the admin can see (the composite FK does the rest). */
    public function link(Admin $admin, Conversation $conversation, ?WhmcsClient $client = null): bool
    {
        if (! $this->canSee($admin, $conversation)) {
            return false;
        }

        return $client === null || $admin->canSeeInstallation((int) $client->installation_id);
    }

    public function canSee(Admin $admin, Conversation $conversation): bool
    {
        if (! $admin->isActive()) {
            return false;
        }

        if ($conversation->installation_id !== null) {
            return $admin->canSeeInstallation((int) $conversation->installation_id);
        }

        if ($admin->canSeeAllInstallations()) {
            return true;
        }

        $involved = self::involvedInstallationIds($conversation);
        if ($involved === []) {
            return false; // unmatched: only admins who can see every installation
        }

        return array_diff($involved, $admin->visibleInstallationIds()) === [];
    }

    /**
     * Installations a shared-number (installation_id NULL) conversation touches: WHMCS clients whose phone
     * or WhatsApp number equals the contact's wa_id, plus the installation of every message in the thread.
     *
     * @return list<int>
     */
    public static function involvedInstallationIds(Conversation $conversation): array
    {
        $ids = Message::query()
            ->where('conversation_id', $conversation->id)
            ->whereNotNull('installation_id')
            ->distinct()
            ->pluck('installation_id')
            ->all();

        $waId = $conversation->waContact?->wa_id;
        if ($waId !== null && $waId !== '') {
            $e164 = '+'.ltrim($waId, '+');
            $ids = array_merge($ids, WhmcsClient::query()
                ->where(fn (Builder $q) => $q->where('phone_e164', $e164)->orWhere('whatsapp_e164', $e164))
                ->distinct()
                ->pluck('installation_id')
                ->all());
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }

    /**
     * Restricts a messages query to messages the admin may read inside conversations they can see: no
     * filter for admins who see every installation; otherwise installation_id NULL or visible.
     *
     * @param  Builder<Message>  $query
     * @return Builder<Message>
     */
    public static function scopeVisibleMessages(Builder $query, Admin $admin): Builder
    {
        if ($admin->canSeeAllInstallations()) {
            return $query;
        }

        $column = $query->getModel()->qualifyColumn('installation_id');
        $visible = $admin->visibleInstallationIds();

        return $query->where(fn (Builder $q) => $visible === []
            ? $q->whereNull($column)
            : $q->whereNull($column)->orWhereIn($column, $visible));
    }

    /** Whether a single message may be shown to the admin (its conversation must be authorized separately). */
    public static function messageVisibleTo(Admin $admin, Message $message): bool
    {
        return $message->installation_id === null
            || $admin->canSeeAllInstallations()
            || $admin->canSeeInstallation((int) $message->installation_id);
    }

    /**
     * Restricts a conversations query to what the admin may list. Admins who see every installation get
     * no filter; everyone else gets `installation_id IN (visible)`. NULL conversations are left out for
     * them (conservative: with two installations a NULL thread always involves both or none); open one
     * through view() for the exact rule.
     *
     * @param  Builder<Conversation>  $query
     * @return Builder<Conversation>
     */
    public static function scopeVisible(Builder $query, Admin $admin): Builder
    {
        if ($admin->canSeeAllInstallations()) {
            return $query;
        }

        $column = $query->getModel()->qualifyColumn('installation_id');
        $visible = $admin->visibleInstallationIds();

        return $visible === [] ? $query->whereRaw('1 = 0') : $query->whereIn($column, $visible);
    }
}
