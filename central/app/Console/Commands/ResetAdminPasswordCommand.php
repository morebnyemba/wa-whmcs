<?php

namespace App\Console\Commands;

use App\Domain\Admin\Admin;
use App\Domain\Admin\AdminAccounts;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Resets a dashboard admin's password from the shell (forgotten password, no email reset flow by design).
 * The password is asked for interactively, never passed on the command line, so it stays out of shell history.
 * Also clears the sign-in lockout and ends the admin's sessions; --activate re-enables a disabled account.
 */
class ResetAdminPasswordCommand extends Command
{
    protected $signature = 'wagw:admin:password
        {email : Login email of the admin}
        {--activate : Also re-enable the account if it is disabled}';

    protected $description = "Reset a dashboard admin's password (clears the sign-in lockout and ends their sessions)";

    public function handle(AdminAccounts $accounts): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $admin = Admin::query()->where('email', $email)->first();
        if ($admin === null) {
            $this->error('No admin with that email.');

            return self::FAILURE;
        }

        $password = (string) $this->secret('New password (min '.AdminAccounts::MIN_PASSWORD_LENGTH.' characters)');
        if ($password !== (string) $this->secret('Repeat the password')) {
            $this->error('The passwords do not match.');

            return self::FAILURE;
        }

        try {
            $accounts->resetPassword($admin, $password, (bool) $this->option('activate'), 'cli');
        } catch (ValidationException $e) {
            $this->error(collect($e->errors())->flatten()->first());

            return self::FAILURE;
        }

        $this->info("Password reset for {$admin->email}.".($admin->isActive() ? '' : ' The account is still disabled (use --activate).'));

        return self::SUCCESS;
    }
}
