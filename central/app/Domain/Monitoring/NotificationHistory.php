<?php

namespace App\Domain\Monitoring;

use App\Domain\Admin\Admin;
use App\Domain\Audit\Audit;
use App\Domain\Conversations\Message;
use App\Domain\Outbound\OutboundSender;
use App\Domain\Templates\MessageTemplate;
use App\Domain\WhatsApp\ErrorClassifier;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Notification history and manual retry for /notifications (§8.1, FR-17).
 *
 * Listing is scoped to the admin's installations: admins who can see every installation see every outbound
 * message; others see messages whose installation_id they can see (rows without an installation, e.g.
 * replies in an unmatched shared thread, are left out for them).
 *
 * Retry is allowed only for (§8.1):
 *  - 'deferred': brought forward (next_attempt_at = now); the status does not change, the runner sends it;
 *  - 'failed' whose Meta error code is retryable or a messaging-limit error (ErrorClassifier), when the
 *    conversation has not opted out and, for templates, the template is still APPROVED. Requeued through
 *    OutboundSender::requeueFailed() (MessageStatusMachine failed -> queued).
 * Everything else (terminal codes, window closed, unknown outcome twice, opted out) is not retryable here.
 */
class NotificationHistory
{
    public const PER_PAGE = 50;

    public const STATUSES = ['queued', 'deferred', 'sending', 'unknown', 'accepted', 'delivered', 'read', 'failed', 'skipped'];

    public const KINDS = ['notification', 'reply'];

    public const RETRYABLE_CLASSES = [ErrorClassifier::CLASS_RETRYABLE, ErrorClassifier::CLASS_MESSAGING_LIMIT];

    public function __construct(
        private readonly OutboundSender $sender,
        private readonly ErrorClassifier $classifier,
    ) {}

    /**
     * @param  array{status?: ?string, kind?: ?string, installation?: ?int}  $filters
     */
    public function paginate(Admin $admin, array $filters = []): LengthAwarePaginator
    {
        $query = $this->visible($admin)
            ->with(['whmcsEvent:id,event_type', 'conversation:id,wa_contact_id,opted_out_at', 'conversation.waContact:id,wa_id'])
            ->orderByDesc('id');

        $kind = $filters['kind'] ?? 'notification';
        if (in_array($kind, self::KINDS, true)) {
            $query->where('kind', $kind);
        }
        if (in_array($filters['status'] ?? null, self::STATUSES, true)) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['installation'])) {
            $query->where('installation_id', (int) $filters['installation']);
        }

        return $query->paginate(self::PER_PAGE)->withQueryString();
    }

    /** @return Builder<Message> */
    public function visible(Admin $admin): Builder
    {
        $query = Message::query()->where('direction', 'out');
        if (! $admin->isActive()) {
            return $query->whereRaw('1 = 0');
        }
        if ($admin->canSeeAllInstallations()) {
            return $query;
        }
        $ids = $admin->visibleInstallationIds();

        return $ids === [] ? $query->whereRaw('1 = 0') : $query->whereIn('installation_id', $ids);
    }

    public function canView(Admin $admin, Message $message): bool
    {
        if ($message->direction !== 'out' || ! $admin->isActive()) {
            return false;
        }
        if ($message->installation_id !== null && ! $admin->canSeeInstallation((int) $message->installation_id)) {
            return false;
        }
        $conversation = $message->conversation;

        return $conversation !== null && Gate::forUser($admin)->allows('retry', $conversation);
    }

    /** null when the message may be retried by hand, otherwise the reason it may not. */
    public function retryBlockReason(Message $message): ?string
    {
        if ($message->direction !== 'out') {
            return 'not_outbound';
        }
        if ($message->status === 'deferred') {
            return null;
        }
        if ($message->status !== 'failed') {
            return 'status_not_retryable';
        }
        if ($message->error_code === null
            || ! in_array($this->classifier->classifyCode((int) $message->error_code), self::RETRYABLE_CLASSES, true)) {
            return 'error_not_retryable';
        }
        if ($message->conversation?->opted_out_at !== null) {
            return 'opted_out';
        }
        if ($message->type === 'template') {
            $template = $message->template_id !== null ? MessageTemplate::query()->find($message->template_id) : null;
            if ($template === null || ! $template->isSendable()) {
                return 'template_not_approved';
            }
        }

        return null;
    }

    /** Requeues an eligible message. Returns null on success, otherwise the block reason. */
    public function retry(Admin $admin, Message $message): ?string
    {
        $reason = $this->retryBlockReason($message);
        if ($reason !== null) {
            return $reason;
        }

        $from = (string) $message->status;
        $code = $message->error_code;
        $done = $from === 'deferred'
            ? DB::table('messages')->where('id', $message->getKey())->where('status', 'deferred')
                ->update(['next_attempt_at' => now()->format('Y-m-d H:i:s'), 'updated_at' => now()->format('Y-m-d H:i:s')]) === 1
            : $this->sender->requeueFailed($message);

        if (! $done) {
            return 'status_changed';
        }

        Audit::record('retry_requested', $message, ['from' => $from, 'error_code' => $code], admin: $admin);

        return null;
    }
}
