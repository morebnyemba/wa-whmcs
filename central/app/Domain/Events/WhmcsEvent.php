<?php

namespace App\Domain\Events;

use App\Domain\Conversations\Message;
use App\Domain\Integrations\Installation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An event accepted from a WHMCS addon; unique per (installation, event_key). */
class WhmcsEvent extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'occurred_at' => 'datetime',
            'next_attempt_at' => 'datetime',
            'claimed_until' => 'datetime',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    public function installation(): BelongsTo
    {
        return $this->belongsTo(Installation::class);
    }

    /** Notifications planned for this event: the automatic one and any manual resends. */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class, 'whmcs_event_id');
    }
}
