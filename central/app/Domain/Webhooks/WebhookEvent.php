<?php

namespace App\Domain\Webhooks;

use Illuminate\Database\Eloquent\Model;

/** A raw Meta webhook delivery, stored before acknowledging; deduplicated by payload hash. */
class WebhookEvent extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'next_attempt_at' => 'datetime',
            'claimed_until' => 'datetime',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }
}
