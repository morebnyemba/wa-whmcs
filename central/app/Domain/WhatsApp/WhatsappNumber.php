<?php

namespace App\Domain\WhatsApp;

use App\Domain\Integrations\Installation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A registered Cloud API phone number. installation_id NULL = shared by all installations (ADR-007). */
class WhatsappNumber extends Model
{
    protected $guarded = ['id'];

    public function installation(): BelongsTo
    {
        return $this->belongsTo(Installation::class);
    }

    public function isShared(): bool
    {
        return $this->installation_id === null;
    }
}
