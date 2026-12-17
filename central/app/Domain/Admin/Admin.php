<?php

namespace App\Domain\Admin;

use App\Domain\Integrations\Installation;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A dashboard admin (§7.1 `admins`, §9.1, FR-15).
 *
 * Roles: `super_admin` sees every installation and manages settings; `agent` sees only the
 * installations granted in `admin_installation_access`. Passwords are argon2id hashes
 * (config/hashing.php); `password_hash` NULL means the admin can only sign in by SSO (ADR-009).
 * There is no "remember me" token: sessions end after the 8 h idle timeout.
 *
 * @property int $id
 * @property string $email
 * @property string $name
 * @property string|null $password_hash
 * @property string $role
 * @property string $status
 */
class Admin extends Authenticatable
{
    public const ROLE_SUPER_ADMIN = 'super_admin';

    public const ROLE_AGENT = 'agent';

    public const ROLES = [self::ROLE_SUPER_ADMIN, self::ROLE_AGENT];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_DISABLED = 'disabled';

    protected $table = 'admins';

    protected $guarded = ['id'];

    protected $hidden = ['password_hash'];

    /** @var list<int>|null per-instance cache; call forgetVisibleInstallations() after changing access */
    private ?array $visibleInstallationIdsCache = null;

    protected function casts(): array
    {
        return [
            'password_hash' => 'hashed',
            'last_login_at' => 'datetime',
        ];
    }

    public function installations(): BelongsToMany
    {
        return $this->belongsToMany(Installation::class, 'admin_installation_access', 'admin_id', 'installation_id');
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === self::ROLE_SUPER_ADMIN;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * Installations this admin may see. Super admins: every installation. Agents: their grants.
     * A disabled admin sees nothing.
     *
     * @return list<int>
     */
    public function visibleInstallationIds(): array
    {
        if ($this->visibleInstallationIdsCache !== null) {
            return $this->visibleInstallationIdsCache;
        }

        if (! $this->isActive()) {
            $ids = [];
        } elseif ($this->isSuperAdmin()) {
            $ids = Installation::query()->orderBy('id')->pluck('id')->all();
        } else {
            $ids = $this->installations()->orderBy('installations.id')->pluck('installations.id')->all();
        }

        return $this->visibleInstallationIdsCache = array_values(array_map('intval', $ids));
    }

    public function canSeeInstallation(?int $installationId): bool
    {
        return $installationId !== null && in_array($installationId, $this->visibleInstallationIds(), true);
    }

    /**
     * True when the admin can see every installation that exists: super admins, or agents granted all
     * of them. Such admins may see unmatched shared-number conversations (ADR-007).
     */
    public function canSeeAllInstallations(): bool
    {
        if (! $this->isActive()) {
            return false;
        }
        if ($this->isSuperAdmin()) {
            return true;
        }

        $all = Installation::query()->pluck('id')->map(fn ($id) => (int) $id)->all();

        return $all !== [] && array_diff($all, $this->visibleInstallationIds()) === [];
    }

    public function forgetVisibleInstallations(): void
    {
        $this->visibleInstallationIdsCache = null;
    }

    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }

    /** Remember-me is not offered; an empty name disables the token entirely. */
    public function getRememberTokenName(): string
    {
        return '';
    }
}
