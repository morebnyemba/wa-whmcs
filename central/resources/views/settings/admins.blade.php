@extends('layouts.app', ['active' => 'settings', 'section' => 'admins'])
@section('title', 'Admins')
@section('content')
<div class="container">
    @include('partials.settings-nav', ['section' => 'admins'])
    <x-page-header title="Admins" icon="users" eyebrow="Settings">
        Who can use the dashboard. Super admins see every installation; agents see only the installations ticked for them.
        <x-slot:meta>
            <span class="meta-chip is-blue"><x-icon name="shield" /> <strong>{{ $admins->filter(fn ($a) => $a->isSuperAdmin())->count() }}</strong> super {{ $admins->filter(fn ($a) => $a->isSuperAdmin())->count() === 1 ? 'admin' : 'admins' }}</span>
            <span class="meta-chip"><x-icon name="users" /> <strong>{{ $admins->reject(fn ($a) => $a->isSuperAdmin())->count() }}</strong> {{ $admins->reject(fn ($a) => $a->isSuperAdmin())->count() === 1 ? 'agent' : 'agents' }}</span>
        </x-slot:meta>
        <x-slot:actions><a class="btn" href="#add-admin"><x-icon name="user-plus" /> Add admin</a></x-slot:actions>
    </x-page-header>

    @include('partials.flash')

    <div class="table-wrap">
        <table class="grid">
            <thead>
            <tr><th>Name</th><th>Role</th><th>Status</th><th>Installations</th><th>Last sign-in</th></tr>
            </thead>
            <tbody>
            @foreach ($admins as $admin)
                <tr>
                    <td>
                        <span class="user-chip">
                            <span class="avatar avatar-sm" aria-hidden="true">{{ \App\Domain\Conversations\Inbox::initials((string) $admin->name) }}</span>
                            <span class="who"><strong>{{ $admin->name }}</strong><span>{{ $admin->email }}</span></span>
                        </span>
                    </td>
                    <td><x-status :value="$admin->role" :label="$admin->role === 'super_admin' ? 'super admin' : $admin->role" /></td>
                    <td><x-status :value="$admin->status" /></td>
                    <td class="small">
                        @if ($admin->isSuperAdmin())
                            all
                        @else
                            {{ $admin->installations->pluck('name')->join(', ') ?: 'none' }}
                        @endif
                    </td>
                    <td class="nowrap small">{{ $admin->last_login_at?->toDateTimeString() ?? 'never' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>

    <section class="section">
        @foreach ($admins->concat([null]) as $admin)
            <details class="card" @if ($admin === null) open id="add-admin" @endif>
                <summary>
                    @if ($admin)
                        <x-icon name="user" /> Edit {{ $admin->email }}
                    @else
                        <x-icon name="plus" /> Add an admin
                    @endif
                </summary>
                <form method="POST" action="{{ route('settings.admins.store') }}">
                    @csrf
                    @if ($admin)
                        <input type="hidden" name="id" value="{{ $admin->id }}">
                    @endif

                    <div class="form-grid">
                        <label>Name <input name="name" value="{{ $admin?->name }}" required maxlength="120"></label>
                        <label>Email <input name="email" type="email" value="{{ $admin?->email }}" required maxlength="190"></label>
                        <label>Role
                            <select name="role">
                                @foreach ($roles as $role)
                                    <option value="{{ $role }}" @selected(($admin?->role ?? 'agent') === $role)>{{ $role }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Status
                            <select name="status">
                                @foreach (['active', 'disabled'] as $status)
                                    <option value="{{ $status }}" @selected(($admin?->status ?? 'active') === $status)>{{ $status }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="span-2">{{ $admin ? 'New password (leave empty to keep)' : 'Password (leave empty for SSO-only)' }}
                            <input name="password" type="password" autocomplete="new-password" minlength="12">
                            <span class="hint">At least 12 characters.</span>
                        </label>
                    </div>

                    <fieldset>
                        <legend>Installation access (agents) and WHMCS admin id for SSO</legend>
                        @foreach ($installations as $installation)
                            <div class="row">
                                <label class="check">
                                    <input type="checkbox" name="installation_ids[]" value="{{ $installation->id }}"
                                           @checked($admin && $admin->installations->contains('id', $installation->id))>
                                    {{ $installation->name }}
                                </label>
                                <label>WHMCS admin id
                                    <input name="sso[{{ $installation->id }}]" type="number" min="1"
                                           value="{{ $admin ? ($ssoByAdmin[$admin->id][$installation->id] ?? '') : '' }}">
                                </label>
                            </div>
                        @endforeach
                    </fieldset>

                    <div class="form-actions"><button type="submit">{{ $admin ? 'Save changes' : 'Create admin' }}</button></div>
                </form>
            </details>
        @endforeach
    </section>
</div>
@endsection
