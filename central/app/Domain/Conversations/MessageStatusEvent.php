<?php

namespace App\Domain\Conversations;

use Illuminate\Database\Eloquent\Model;

/** Status history from Meta webhooks; unique per (wamid, status). */
class MessageStatusEvent extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'billable' => 'boolean'];
    }
}
