<?php

namespace App\Http\Controllers\Settings;

use App\Domain\Admin\Admin;
use App\Domain\Admin\AdminAccounts;
use App\Domain\Integrations\Installation;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** /settings/admins: admins, roles, installation access and SSO mappings (super_admin only, §8.1). */
class AdminController extends Controller
{
    public function index(): View
    {
        $admins = Admin::query()->with('installations')->orderBy('name')->get();
        $sso = DB::table('admin_whmcs_identities')->get()->groupBy('admin_id');

        return view('settings.admins', [
            'admins' => $admins,
            'installations' => Installation::query()->orderBy('id')->get(['id', 'name']),
            'ssoByAdmin' => $sso->map(fn ($rows) => $rows->pluck('whmcs_admin_id', 'installation_id')->all())->all(),
            'roles' => Admin::ROLES,
        ]);
    }

    public function store(Request $request, AdminAccounts $accounts): RedirectResponse
    {
        $admin = $request->filled('id') ? Admin::query()->findOrFail((int) $request->input('id')) : null;

        $data = $request->validate([
            'id' => ['nullable', 'integer'],
            'email' => ['required', 'string', 'email', 'max:190',
                Rule::unique('admins', 'email')->ignore($admin?->id)],
            'name' => ['required', 'string', 'max:120'],
            'role' => ['required', Rule::in(Admin::ROLES)],
            'status' => ['required', Rule::in([Admin::STATUS_ACTIVE, Admin::STATUS_DISABLED])],
            'password' => ['nullable', 'string', 'min:'.AdminAccounts::MIN_PASSWORD_LENGTH, 'max:1024'],
            'installation_ids' => ['array'],
            'installation_ids.*' => ['integer', Rule::exists('installations', 'id')],
            'sso' => ['array'],
            'sso.*' => ['nullable', 'integer', 'min:1'],
        ]);

        $sso = [];
        foreach ($data['sso'] ?? [] as $installationId => $whmcsAdminId) {
            if (Installation::query()->whereKey((int) $installationId)->exists()) {
                $sso[(int) $installationId] = $whmcsAdminId === null ? null : (int) $whmcsAdminId;
            }
        }

        /** @var Admin $actor */
        $actor = $request->user();
        $saved = $accounts->save(
            $data,
            $admin,
            $data['role'] === Admin::ROLE_SUPER_ADMIN ? [] : array_map('intval', $data['installation_ids'] ?? []),
            $sso,
            $actor,
        );

        return redirect()->route('settings.admins')->with('status', "Saved {$saved->email}.");
    }
}
