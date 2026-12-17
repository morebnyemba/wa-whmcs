<?php

namespace App\Domain\Admin;

use App\Domain\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Creating and updating admins, their installation access and their SSO mappings (ADR-009).
 * Used by /settings/admins and `artisan wagw:admin:create`. Every save is audited (`admin_saved`).
 */
class AdminAccounts
{
    public const MIN_PASSWORD_LENGTH = 12;

    /**
     * @param  array{email?: string, name?: string, role?: string, status?: string, password?: string|null}  $data
     * @param  list<int>|null  $installationIds  null keeps the current access
     * @param  array<int, int|null>|null  $ssoMappings  installation_id => whmcs_admin_id (null/absent removes); null keeps
     */
    public function save(
        array $data,
        ?Admin $admin = null,
        ?array $installationIds = null,
        ?array $ssoMappings = null,
        ?Admin $actor = null,
    ): Admin {
        $admin ??= new Admin(['role' => Admin::ROLE_AGENT, 'status' => Admin::STATUS_ACTIVE]);
        $creating = ! $admin->exists;

        $this->guardLastSuperAdmin($admin, $data);

        return DB::transaction(function () use ($admin, $data, $installationIds, $ssoMappings, $actor, $creating) {
            foreach (['email', 'name', 'role', 'status'] as $field) {
                if (array_key_exists($field, $data) && $data[$field] !== null) {
                    $admin->{$field} = $field === 'email' ? mb_strtolower(trim($data[$field])) : $data[$field];
                }
            }
            if (! empty($data['password'])) {
                $admin->password_hash = $data['password']; // hashed (argon2id) by the model cast
            }
            $admin->save();

            if ($installationIds !== null) {
                $admin->installations()->sync(array_values(array_unique(array_map('intval', $installationIds))));
            }

            if ($ssoMappings !== null) {
                DB::table('admin_whmcs_identities')->where('admin_id', $admin->id)->delete();
                foreach ($ssoMappings as $installationId => $whmcsAdminId) {
                    if ($whmcsAdminId === null || $whmcsAdminId === '') {
                        continue;
                    }
                    $key = ['installation_id' => (int) $installationId, 'whmcs_admin_id' => (int) $whmcsAdminId];
                    if (DB::table('admin_whmcs_identities')->where($key)->exists()) {
                        throw ValidationException::withMessages([
                            "sso.$installationId" => 'This WHMCS admin is already mapped to another dashboard admin.',
                        ]);
                    }
                    DB::table('admin_whmcs_identities')->insert($key + ['admin_id' => $admin->id]);
                }
            }

            $admin->forgetVisibleInstallations();

            Audit::record('admin_saved', $admin, [
                'created' => $creating,
                'role' => $admin->role,
                'status' => $admin->status,
                'password_changed' => ! empty($data['password']),
                'installation_ids' => $installationIds,
                'sso_installations' => $ssoMappings === null ? null : array_keys(array_filter($ssoMappings)),
            ], admin: $actor);

            return $admin;
        });
    }

    /**
     * Recovery path for a forgotten password (Terminal command or the browser installer, both outside the
     * dashboard): sets the new password, clears the sign-in lockout for the email and ends the admin's sessions.
     * With $reactivate a disabled account is enabled again, so a locked-out sole super admin can get back in.
     */
    public function resetPassword(Admin $admin, string $password, bool $reactivate = false, string $via = 'cli'): Admin
    {
        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw ValidationException::withMessages([
                'password' => 'The password must be at least '.self::MIN_PASSWORD_LENGTH.' characters.',
            ]);
        }

        return DB::transaction(function () use ($admin, $password, $reactivate, $via) {
            $admin->password_hash = $password; // hashed (argon2id) by the model cast
            $wasDisabled = ! $admin->isActive();
            if ($reactivate) {
                $admin->status = Admin::STATUS_ACTIVE;
            }
            $admin->save();

            DB::table('sessions')->where('user_id', $admin->id)->delete();
            RateLimiter::clear('login-lock:'.sha1(mb_strtolower($admin->email)));

            Audit::record('admin_password_reset', $admin, [
                'via' => $via,
                'reactivated' => $reactivate && $wasDisabled,
            ], admin: null);

            return $admin;
        });
    }

    /** Refuses to demote or disable the last active super admin (no lock-out). */
    private function guardLastSuperAdmin(Admin $admin, array $data): void
    {
        if (! $admin->exists || ! $admin->isSuperAdmin() || ! $admin->isActive()) {
            return;
        }
        $demoted = isset($data['role']) && $data['role'] !== Admin::ROLE_SUPER_ADMIN;
        $disabled = isset($data['status']) && $data['status'] !== Admin::STATUS_ACTIVE;
        if (! $demoted && ! $disabled) {
            return;
        }

        $others = Admin::query()
            ->where('role', Admin::ROLE_SUPER_ADMIN)
            ->where('status', Admin::STATUS_ACTIVE)
            ->whereKeyNot($admin->id)
            ->exists();

        if (! $others) {
            throw ValidationException::withMessages(['role' => 'At least one active super admin must remain.']);
        }
    }
}
