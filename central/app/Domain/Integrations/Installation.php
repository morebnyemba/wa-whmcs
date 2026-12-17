<?php

namespace App\Domain\Integrations;

use Illuminate\Database\Eloquent\Model;

/** A connected WHMCS installation (§7.1 installations). Secrets are encrypted with APP_KEY. */
class Installation extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['signing_secret_enc', 'signing_secret_prev_enc', 'sso_secret_enc',
        'whmcs_api_identifier_enc', 'whmcs_api_secret_enc'];

    protected function casts(): array
    {
        return [
            'signing_secret_enc' => 'encrypted',
            'signing_secret_prev_enc' => 'encrypted',
            'sso_secret_enc' => 'encrypted',
            'whmcs_api_identifier_enc' => 'encrypted',
            'whmcs_api_secret_enc' => 'encrypted',
            'prev_secret_expires_at' => 'datetime',
            'last_heartbeat_at' => 'datetime',
            'last_event_at' => 'datetime',
            'outbox_backlog' => 'integer',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
