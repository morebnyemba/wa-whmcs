<?php

namespace App\Domain\Contacts;

use App\Domain\Integrations\Installation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Directory snapshot of a WHMCS client (identity + contact + consent only; not a CRM). */
class WhmcsClient extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['consent_updated_at' => 'datetime', 'synced_at' => 'datetime', 'whmcs_client_id' => 'integer'];
    }

    public function installation(): BelongsTo
    {
        return $this->belongsTo(Installation::class);
    }

    public function fullName(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }
}
