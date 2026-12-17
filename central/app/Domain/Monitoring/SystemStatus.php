<?php

namespace App\Domain\Monitoring;

use Illuminate\Database\Eloquent\Model;

/** Key/value health facts (runner.last_success, meta.last_ok, ...). */
class SystemStatus extends Model
{
    public const CREATED_AT = null;

    protected $table = 'system_status';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['value' => 'array'];
    }

    public static function put(string $key, array $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
