<?php

namespace App\Domain\Contacts;

use App\Domain\Conversations\Conversation;
use App\Domain\Integrations\Installation;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Directory snapshot of a WHMCS client (identity + contact + consent only; not a CRM). */
class WhmcsClient extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'consent_updated_at' => 'datetime', 'synced_at' => 'datetime', 'api_synced_at' => 'datetime',
            'whmcs_client_id' => 'integer',
        ];
    }

    public function installation(): BelongsTo
    {
        return $this->belongsTo(Installation::class);
    }

    /** Conversations linked to this client (matched or manual). */
    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class, 'whmcs_client_ref_id');
    }

    /** When the directory row was last refreshed: the newer of an addon push and a "Sync now". */
    public function lastSyncedAt(): ?CarbonInterface
    {
        $push = $this->synced_at !== null && $this->synced_at->year > 2000 ? $this->synced_at : null;
        $api = $this->api_synced_at;
        if ($push === null || $api === null) {
            return $push ?? $api;
        }

        return $api->greaterThan($push) ? $api : $push;
    }

    public function fullName(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }
}
