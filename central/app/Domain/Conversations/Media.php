<?php

namespace App\Domain\Conversations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Media attached to a message; files live outside the docroot under storage/app/media. */
class Media extends Model
{
    protected $table = 'media';

    protected $guarded = ['id'];

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
