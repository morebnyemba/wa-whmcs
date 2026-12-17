<?php

namespace App\Domain\Audit;

use App\Domain\Admin\Admin;
use App\Logging\RedactSensitiveData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * The one way to write `audit_logs` (§9.1 repudiation, FR-15). Append-only.
 *
 * Actions in use: login, login_failed, login_locked, logout, sso_login, admin_saved, reply_sent,
 * contact_linked, rule_changed, secret_rotated, retry_requested.
 *
 * Meta must never hold message bodies or secrets: keys listed in RedactSensitiveData::DROP_KEYS are
 * dropped before writing. Admin and IP default to the signed-in admin and the current request.
 */
class Audit
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public static function record(
        string $action,
        ?Model $subject = null,
        array $meta = [],
        ?int $installationId = null,
        ?Admin $admin = null,
        ?string $ip = null,
    ): AuditLog {
        $admin ??= self::currentAdmin();
        if ($installationId === null && $subject !== null && $subject->getAttribute('installation_id') !== null) {
            $installationId = (int) $subject->getAttribute('installation_id');
        }

        return AuditLog::create([
            'admin_id' => $admin?->getKey(),
            'installation_id' => $installationId,
            'action' => Str::limit($action, 64, ''),
            'subject_type' => $subject ? Str::limit(Str::snake(class_basename($subject)), 48, '') : null,
            'subject_id' => $subject?->getKey(),
            'meta' => $meta === [] ? null : self::clean($meta),
            'ip' => $ip ?? self::currentIp(),
        ]);
    }

    /**
     * @param  array<mixed>  $meta
     * @return array<mixed>
     */
    private static function clean(array $meta): array
    {
        foreach ($meta as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), RedactSensitiveData::DROP_KEYS, true)) {
                unset($meta[$key]);
            } elseif (is_array($value)) {
                $meta[$key] = self::clean($value);
            }
        }

        return $meta;
    }

    private static function currentAdmin(): ?Admin
    {
        $user = Auth::user();

        return $user instanceof Admin ? $user : null;
    }

    private static function currentIp(): ?string
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return null;
        }

        return request()->ip();
    }
}
