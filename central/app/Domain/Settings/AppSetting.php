<?php

namespace App\Domain\Settings;

use App\Domain\Admin\Admin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One dashboard-edited setting (ADR-013). `value` is ciphertext from Crypt::encryptString: read it only
 * through MetaSettings, which decrypts it. Never serialised to the browser.
 */
class AppSetting extends Model
{
    protected $table = 'app_settings';

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    public const CREATED_AT = null;

    protected $fillable = ['key', 'value', 'updated_by_admin_id'];

    protected $hidden = ['value'];

    protected function casts(): array
    {
        return ['updated_at' => 'datetime'];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'updated_by_admin_id');
    }
}
