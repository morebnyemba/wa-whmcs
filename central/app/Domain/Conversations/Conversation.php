<?php

namespace App\Domain\Conversations;

use App\Domain\Contacts\WaContact;
use App\Domain\Contacts\WhmcsClient;
use App\Domain\Integrations\Installation;
use App\Domain\WhatsApp\WhatsappNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One thread per (number, WA contact). installation_id NULL = unmatched or both installations (ADR-007). */
class Conversation extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'last_inbound_at' => 'datetime',
            'last_message_at' => 'datetime',
            'opted_out_at' => 'datetime',
            'archived_at' => 'datetime',
            'unread_count' => 'integer',
        ];
    }

    public function whatsappNumber(): BelongsTo
    {
        return $this->belongsTo(WhatsappNumber::class);
    }

    public function waContact(): BelongsTo
    {
        return $this->belongsTo(WaContact::class);
    }

    public function installation(): BelongsTo
    {
        return $this->belongsTo(Installation::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(WhmcsClient::class, 'whmcs_client_ref_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }
}
