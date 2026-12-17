<?php

namespace App\Domain\Audit;

use Illuminate\Database\Eloquent\Model;

/** Append-only audit entry. Never store message bodies or secrets in meta. */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }
}
