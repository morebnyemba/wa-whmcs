<?php

namespace App\Console\Commands;

use App\Domain\Admin\Admin;
use App\Domain\Admin\AdminAccounts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Creates a dashboard admin from the shell, used for the first super admin (T-04, runbook §10).
 * The password is asked for interactively (never passed on the command line, so it stays out of shell history).
 */
class CreateAdminCommand extends Command
{
    protected $signature = 'wagw:admin:create
        {email : Login email}
        {--name= : Display name (defaults to the part of the email before @)}
        {--role=super_admin : super_admin or agent}
        {--installation=* : Installation id(s) an agent may see}';

    protected $description = 'Create a dashboard admin (the first super admin, or an agent)';

    public function handle(AdminAccounts $accounts): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $role = (string) $this->option('role');
        $name = (string) ($this->option('name') ?: strstr($email, '@', true) ?: $email);

        $validator = Validator::make(
            ['email' => $email, 'role' => $role, 'name' => $name, 'installations' => (array) $this->option('installation')],
            [
                'installations.*' => ['integer', 'exists:installations,id'],
                'email' => ['required', 'email', 'max:190', 'unique:admins,email'],
                'role' => ['required', 'in:'.implode(',', Admin::ROLES)],
                'name' => ['required', 'max:120'],
            ],
        );
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $password = (string) $this->secret('Password (min '.AdminAccounts::MIN_PASSWORD_LENGTH.' characters)');
        if (mb_strlen($password) < AdminAccounts::MIN_PASSWORD_LENGTH) {
            $this->error('The password must be at least '.AdminAccounts::MIN_PASSWORD_LENGTH.' characters.');

            return self::FAILURE;
        }
        if ($password !== (string) $this->secret('Repeat the password')) {
            $this->error('The passwords do not match.');

            return self::FAILURE;
        }

        $installations = $role === Admin::ROLE_AGENT ? array_map('intval', (array) $this->option('installation')) : [];

        $admin = $accounts->save(
            ['email' => $email, 'name' => $name, 'role' => $role, 'status' => Admin::STATUS_ACTIVE, 'password' => $password],
            installationIds: $installations,
        );

        $this->info("Created {$admin->role} {$admin->email} (id {$admin->id}).");

        return self::SUCCESS;
    }
}
