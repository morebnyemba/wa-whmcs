<?php

namespace App\Domain\Templates;

use Illuminate\Database\Eloquent\Model;

/** Mirror of an approved Meta template (synced, never authored here). */
class MessageTemplate extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['components_json' => 'array', 'synced_at' => 'datetime'];
    }

    public function isSendable(): bool
    {
        return $this->meta_status === 'APPROVED';
    }
}
