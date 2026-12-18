<?php

namespace App\Services;

use App\Support\Db;
use App\Support\Password;
use App\Support\Str;
use Illuminate\Support\Facades\DB as Sql;
use RuntimeException;

class BootstrapService
{
    public function __construct(private AccountService $accounts) {}

    /** Idempotent: imports unlinked legacy profiles, then creates the first administrator if none exists. */
    public function initialize(): int
    {
        return Db::transaction(function () {
            Db::lock('bootstrap');
            $members = Sql::table('Members')->whereNotExists(fn ($q) => $q->from('UserAccounts')->whereColumn('UserAccounts.MemberId', 'Members.Id'))->get();
            $staff = Sql::table('StaffUsers')->whereNotExists(fn ($q) => $q->from('UserAccounts')->whereColumn('UserAccounts.StaffUserId', 'StaffUsers.Id'))->get();
            $emails = $members->pluck('Email')->concat($staff->pluck('Email'));
            $all = Sql::table('UserAccounts')->pluck('NormalizedEmail')->concat($emails->map(fn ($e) => Str::normalizeEmail($e)));
            if ($emails->contains(fn ($e) => ! filter_var(Str::trim($e), FILTER_VALIDATE_EMAIL)) || $all->duplicates()->isNotEmpty()) {
                throw new RuntimeException('Legacy profiles have missing, invalid, or duplicate normalized emails. Resolve them before account import; no profiles were modified.');
            }
            foreach ($members as $m) {
                $this->import($m->Email, AccountService::MEMBER, ['MemberId' => $m->Id, 'Phone' => $m->Phone, 'IsActive' => ! $m->IsSuspended], Password::hash(Password::temporary()));
            }
            foreach ($staff as $s) {
                $role = (int) $s->Role === 0 ? AccountService::ADMIN : AccountService::EMPLOYEE;
                $trusted = str_starts_with($s->PasswordHash, 'AQAAAA');
                $hash = $trusted ? $s->PasswordHash : Password::hash(Password::temporary());
                if ($role === AccountService::ADMIN && ! $trusted) {
                    $recovery = (string) config('gym.bootstrap_password');
                    if ($recovery === '') {
                        throw new RuntimeException('The legacy administrator needs a reset. Set GYMPARK_BOOTSTRAP_ADMIN_TEMP_PASSWORD once before importing.');
                    }
                    Password::validate($recovery);
                    $hash = Password::hash($recovery);
                }
                $this->import($s->Email, $role, ['StaffUserId' => $s->Id, 'IsActive' => (bool) $s->Active], $hash);
            }
            foreach (Sql::table('UserAccounts')->where('SearchText', '')->pluck('Id') as $id) {
                AccountService::updateSearch($id);
            }
            if (! Sql::table('UserAccounts')->where('Role', AccountService::ADMIN)->exists()) {
                $this->createAdministrator();
            }
            $this->createSuperAdministratorIfRequested();

            return $members->count() + $staff->count();
        });
    }

    private function import(string $email, string $role, array $columns, string $hash): void
    {
        $email = Str::trim($email);
        $account = Db::insert('UserAccounts', $columns + [
            'Email' => $email, 'NormalizedEmail' => Str::normalizeEmail($email), 'Role' => $role, 'PasswordHash' => $hash,
            'MustChangePassword' => true, 'SessionVersion' => 0, 'FailedLoginAttempts' => 0, 'SearchText' => '',
            'Username' => $this->accounts->suggest(explode('@', $email)[0], null),
        ]);
        AccountService::updateSearch($account->Id);
    }

    private function createAdministrator(): void
    {
        $email = config('gym.bootstrap_email') ?? (app()->environment('local', 'testing') ? 'admin@gympark.local' : null);
        $password = (string) config('gym.bootstrap_password');
        if ($email === null || ! str_contains($email, '@') || $password === '') {
            throw new RuntimeException('Provide GYMPARK_BOOTSTRAP_ADMIN_EMAIL and GYMPARK_BOOTSTRAP_ADMIN_TEMP_PASSWORD for first setup. Credentials are never logged.');
        }
        Password::validate($password);
        $result = $this->accounts->create(['email' => $email, 'firstName' => null, 'lastName' => null, 'phone' => null, 'username' => null, 'isActive' => true, 'isAdmin' => false], AccountService::ADMIN, null);
        Sql::table('UserAccounts')->where('Id', $result['account']['id'])->update(['PasswordHash' => Password::hash($password)]);
    }

    /** Part of gym:install: only when both settings are present and no Super Admin exists yet. */
    private function createSuperAdministratorIfRequested(): void
    {
        $email = (string) config('gym.super_admin_email');
        $password = (string) config('gym.super_admin_password');
        if ($email === '' && $password === '') {
            return;
        }
        if (Sql::table('UserAccounts')->where('Role', AccountService::SUPER_ADMIN)->exists()) {
            return;
        }
        $this->superAdministrator($email, $password, false);
    }

    /**
     * Creates the provider account (forced password change at first sign-in) or, with $reset, re-arms its password.
     * Server-side only: no HTTP route reaches this, and no administrator can do it.
     *
     * @return string 'created' | 'reset'
     */
    public function superAdministrator(string $email, string $password, bool $reset): string
    {
        $email = Str::trim($email);
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
            throw new RuntimeException('Provide GYMPARK_SUPER_ADMIN_EMAIL and GYMPARK_SUPER_ADMIN_TEMP_PASSWORD. Credentials are never logged.');
        }
        Password::validate($password);
        $normalized = Str::normalizeEmail($email);

        return Db::transaction(function () use ($email, $normalized, $password, $reset) {
            Db::lock('bootstrap');
            $existing = Sql::table('UserAccounts')->where('NormalizedEmail', $normalized)->first();
            if ($reset) {
                if ($existing === null || $existing->Role !== AccountService::SUPER_ADMIN) {
                    throw new RuntimeException('No Super Admin account has this e-mail address.');
                }
                Sql::table('UserAccounts')->where('Id', $existing->Id)->update([
                    'PasswordHash' => Password::hash($password), 'MustChangePassword' => true, 'TemporaryPasswordExpiresAt' => null,
                    'SessionVersion' => $existing->SessionVersion + 1, 'FailedLoginAttempts' => 0, 'LockedUntil' => null, 'IsActive' => true,
                ]);
                BillingAudit::write(null, 'SuperAdminPasswordReset', 'Account', $existing->Id, ['email' => $email]);

                return 'reset';
            }
            if ($existing !== null) {
                throw new RuntimeException('This e-mail address already belongs to another account. Use a dedicated address for the Super Admin.');
            }
            $account = Db::insert('UserAccounts', [
                'Email' => $email, 'NormalizedEmail' => $normalized, 'Role' => AccountService::SUPER_ADMIN, 'PasswordHash' => Password::hash($password),
                'MustChangePassword' => true, 'IsActive' => true, 'SessionVersion' => 0, 'FailedLoginAttempts' => 0, 'SearchText' => '',
                'Username' => $this->accounts->suggest('studio', 'comeleon'), 'Phone' => '',
            ]);
            BillingAudit::write(null, 'SuperAdminCreated', 'Account', $account->Id, ['email' => $email]);

            return 'created';
        });
    }
}
