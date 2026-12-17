<?php

namespace App\Domain\Conversations;

use App\Domain\Events\WhmcsEvent;
use App\Domain\Notifications\NotificationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Inbound or outbound message; outbound rows are also the send queue.
 * Status changes go ONLY through MessageStatusMachine (§14), so status/status_rank are guarded.
 */
class Message extends Model
{
    protected $guarded = ['id', 'status', 'status_rank'];

    protected function casts(): array
    {
        return [
            'template_params' => 'array',
            'next_attempt_at' => 'datetime',
            'claimed_until' => 'datetime',
            'accepted_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
            'failed_at' => 'datetime',
            'status_rank' => 'integer',
            'priority' => 'integer',
            'attempts' => 'integer',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function whmcsEvent(): BelongsTo
    {
        return $this->belongsTo(WhmcsEvent::class);
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(NotificationRule::class, 'rule_id');
    }

    public function statusEvents(): HasMany
    {
        return $this->hasMany(MessageStatusEvent::class);
    }

    public function media(): HasMany
    {
        return $this->hasMany(Media::class);
    }
}
