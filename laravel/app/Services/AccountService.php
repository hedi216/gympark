<?php

namespace App\Services;

use App\Support\ApiException;
use App\Support\Db;
use App\Support\Guid;
use App\Support\Password;
use App\Support\Str;
use App\Support\Time;
use Illuminate\Support\Facades\DB as Sql;

class AccountService
{
    /** The provider's role. Never created, edited, listed or reset through the employee and member APIs below. */
    public const SUPER_ADMIN = 'SUPER_ADMIN';

    public const ADMIN = 'ADMIN';

    public const EMPLOYEE = 'EMPLOYEE';

    public const MEMBER = 'MEMBER';

    public static function dto(object $a): array
    {
        return [
            'id' => $a->Id, 'email' => $a->Email, 'role' => $a->Role, 'isActive' => (bool) $a->IsActive,
            'mustChangePassword' => (bool) $a->MustChangePassword, 'memberId' => $a->MemberId, 'memberNumber' => $a->MemberNumber,
            'firstName' => $a->FirstName, 'lastName' => $a->LastName, 'phone' => $a->Phone,
            'createdAt' => Time::iso($a->CreatedAt), 'lastLoginAt' => Time::iso($a->LastLoginAt), 'username' => $a->Username,
        ];
    }

    /** "nom.prenom": compound names are written together, so the only dot separates the two. */
    public function suggest(?string $first, ?string $last): string
    {
        $part = fn (?string $name) => substr(str_replace('.', '', Str::slug((string) $name)), 0, 40) ?: 'gympark';
        $root = $part($last).'.'.$part($first);
        $value = $root;
        $suffix = 1;
        while (Sql::table('UserAccounts')->where('Username', $value)->exists()) {
            $value = $root.(++$suffix);
        }

        return $value;
    }

    public static function updateSearch(string $accountId): void
    {
        $a = AuthService::accounts()->where('a.Id', $accountId)->first();
        Sql::table('UserAccounts')->where('Id', $accountId)
            ->update(['SearchText' => Str::slug("$a->FirstName $a->LastName $a->Username $a->Phone $a->Email")]);
    }

    private function username(?string $username, ?string $first, ?string $last, ?string $except = null, ?string $current = null): string
    {
        $value = Str::blank($username) ? $this->suggest($first, $last) : Str::lower(Str::trim($username));
        // An account created before this rule keeps its username as long as nobody changes it.
        if ($value !== $current && (! preg_match('/^[a-z0-9]+\.[a-z0-9]+$/D', $value) || strlen($value) > 100)) {
            throw new ApiException(400, 'Le username doit suivre le format nom.prenom : un seul point, sans espaces, accents ni tirets.');
        }
        if (Sql::table('UserAccounts')->where('Username', $value)->when($except, fn ($q) => $q->where('Id', '!=', $except))->exists()) {
            throw new ApiException(409, 'Ce username est déjà utilisé.');
        }

        return $value;
    }

    public function list(string $role, ?string $search, ?bool $active, int $page, int $pageSize, bool $sanctioned): array
    {
        $page = max($page, 1);
        $pageSize = min(max($pageSize, 1), 100);
        $query = AuthService::accounts();
        $role === self::EMPLOYEE ? $query->whereIn('a.Role', [self::EMPLOYEE, self::ADMIN]) : $query->where('a.Role', $role);
        if ($active !== null) {
            $query->where('a.IsActive', $active);
        }
        if ($sanctioned) {
            $policy = Sql::table('SpinPolicies')->where('Id', 1)->first();
            if (! $policy->SanctionsEnabled) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereExists(fn ($q) => $q->from('SpinMemberCounters as c')->whereColumn('c.MemberId', 'a.MemberId')
                    ->where('c.SanctionAbsences', '>=', $policy->SanctionThreshold));
            }
        }
        if (! Str::blank($search)) {
            // The slug only contains [a-z0-9.], so it cannot carry LIKE wildcards.
            $query->where('a.SearchText', 'like', '%'.Str::slug($search).'%');
        }
        $total = (clone $query)->count();
        $offset = min(($page - 1) * $pageSize, PHP_INT_MAX);
        $rows = $query->orderByDesc('a.CreatedAt')->orderBy('a.Id')->offset($offset)->limit($pageSize)->get();

        return ['items' => $rows->map(fn ($a) => self::dto($a))->all(), 'total' => $total, 'page' => $page, 'pageSize' => $pageSize];
    }

    public function find(string $id, string $role): object
    {
        $a = AuthService::accounts()->where('a.Id', $id)->first();
        $matches = $a !== null && ($role === self::EMPLOYEE ? in_array($a->Role, [self::EMPLOYEE, self::ADMIN], true) : $a->Role === $role);

        return $matches ? $a : throw new ApiException(404, 'Compte introuvable.');
    }

    private function temporaryPasswordColumns(string $password): array
    {
        $hours = min(max((int) config('gym.temporary_password_hours'), 1), 8760);

        return [
            'PasswordHash' => Password::hash($password), 'MustChangePassword' => true,
            'TemporaryPasswordExpiresAt' => Time::db(Time::now()->addHours($hours)),
            'LockedUntil' => null, 'FailedLoginAttempts' => 0,
        ];
    }

    private function audit(string $action, object $account, ?string $actor, string $details = ''): void
    {
        if ($actor !== null) {
            Audit::write($actor, $action, 'Account', $account->Id, $account->MemberId, null, $details);
        }
    }

    private function emailTaken(string $normalized, ?string $except = null): bool
    {
        return Sql::table('UserAccounts')->where('NormalizedEmail', $normalized)->when($except, fn ($q) => $q->where('Id', '!=', $except))->exists();
    }

    /** @param array{email:string,firstName:?string,lastName:?string,phone:?string,username:?string,isActive:bool,isAdmin:bool} $input */
    public function create(array $input, string $role, ?string $creator): array
    {
        return Db::transaction(function () use ($input, $role, $creator) {
            Db::lock('accounts');
            $normalized = Str::normalizeEmail($input['email']);
            if ($this->emailTaken($normalized)) {
                throw new ApiException(409, 'Cet email est déjà utilisé.');
            }
            if ($role === self::EMPLOYEE && $input['isAdmin']) {
                $role = self::ADMIN;
            }
            $email = Str::trim($input['email']);
            $first = Str::trim($input['firstName']);
            $last = Str::trim($input['lastName']);
            $username = $this->username($input['username'], $input['firstName'] ?? explode('@', $input['email'])[0], $input['lastName']);
            $phone = Str::trim($input['phone']);
            $memberId = $staffId = null;
            if ($role === self::MEMBER) {
                $memberId = Db::insert('Members', [
                    'MemberNumber' => 'GP-'.strtoupper(str_replace('-', '', Guid::create())), 'FirstName' => $first, 'LastName' => $last,
                    'Phone' => $phone, 'Email' => $email, 'PasswordHash' => '', 'ReferralCode' => str_replace('-', '', Guid::create()),
                    'Level' => 0, 'IsSuspended' => ! $input['isActive'], 'PreferredLanguage' => 'fr', 'MarketingConsent' => false, 'HallOfFameVisible' => false,
                ])->Id;
            } else {
                $staffId = Db::insert('StaffUsers', [
                    'FirstName' => $first, 'LastName' => $last, 'Email' => $email, 'PasswordHash' => '',
                    'Active' => $input['isActive'], 'Role' => $role === self::ADMIN ? 0 : 2,
                ])->Id;
            }
            $temporary = Password::temporary();
            $account = Db::insert('UserAccounts', [
                'Email' => $email, 'NormalizedEmail' => $normalized, 'Role' => $role, 'CreatedByUserId' => $creator,
                'Username' => $username, 'Phone' => $phone, 'IsActive' => $input['isActive'], 'SessionVersion' => 1,
                'MemberId' => $memberId, 'StaffUserId' => $staffId, 'SearchText' => '',
            ] + $this->temporaryPasswordColumns($temporary));
            self::updateSearch($account->Id);
            $this->audit('AccountCreated', $account, $creator, "Role: $role; Active: ".($input['isActive'] ? 'True' : 'False'));

            return ['account' => self::dto($this->find($account->Id, $role === self::ADMIN ? self::EMPLOYEE : $role)), 'temporaryPassword' => $temporary];
        });
    }

    private function protectLastAdmin(object $account, bool $active, string $role): void
    {
        if ($account->Role === self::ADMIN && $account->IsActive && (! $active || $role !== self::ADMIN)
            && ! Sql::table('UserAccounts')->where('Id', '!=', $account->Id)->where('Role', self::ADMIN)->where('IsActive', true)->exists()) {
            throw new ApiException(409, 'Le dernier administrateur actif ne peut pas être désactivé ou rétrogradé.');
        }
    }

    public function edit(string $id, string $role, array $input, string $actor): array
    {
        return Db::transaction(function () use ($id, $role, $input, $actor) {
            Db::lock('accounts');
            $a = $this->find($id, $role);
            $normalized = Str::normalizeEmail($input['email']);
            if ($this->emailTaken($normalized, $id)) {
                throw new ApiException(409, 'Cet email est déjà utilisé.');
            }
            $newRole = $role === self::MEMBER ? self::MEMBER : ($input['isAdmin'] ? self::ADMIN : self::EMPLOYEE);
            $active = $input['isActive'];
            $this->protectLastAdmin($a, $active, $newRole);
            $this->audit('AccountUpdated', $a, $actor, Audit::json(['before' => $this->pascal(self::dto($a)), 'after' => $this->pascal($input)]));
            if ($a->Role !== $newRole) {
                $this->audit('RoleChanged', $a, $actor, "$a->Role → $newRole");
            }
            if ((bool) $a->IsActive !== $active) {
                $this->audit($active ? 'AccountActivated' : 'AccountDeactivated', $a, $actor);
            }
            $username = $this->username($input['username'] ?? $a->Username, $input['firstName'], $input['lastName'], $id, $a->Username);
            $email = Str::trim($input['email']);
            $first = Str::trim($input['firstName']);
            $last = Str::trim($input['lastName']);
            $phone = Str::trim($input['phone']);
            Sql::table('UserAccounts')->where('Id', $id)->update([
                'Username' => $username, 'Email' => $email, 'NormalizedEmail' => $normalized, 'Phone' => $phone, 'Role' => $newRole,
                'IsActive' => $active, 'SessionVersion' => $a->SessionVersion + 1, 'UpdatedAt' => Time::stamp(), 'UpdatedByUserId' => $actor,
            ]);
            if ($a->MemberId !== null) {
                Sql::table('Members')->where('Id', $a->MemberId)->update(['Email' => $email, 'FirstName' => $first, 'LastName' => $last, 'Phone' => $phone, 'IsSuspended' => ! $active]);
            }
            if ($a->StaffUserId !== null) {
                Sql::table('StaffUsers')->where('Id', $a->StaffUserId)->update(['Email' => $email, 'FirstName' => $first, 'LastName' => $last, 'Active' => $active, 'Role' => $newRole === self::ADMIN ? 0 : 2]);
            }
            self::updateSearch($id);

            return self::dto(AuthService::accounts()->where('a.Id', $id)->first());
        });
    }

    private function pascal(array $values): array
    {
        return array_combine(array_map('ucfirst', array_keys($values)), $values);
    }

    public function setActive(string $id, string $role, bool $active, string $actor): array
    {
        return Db::transaction(function () use ($id, $role, $active, $actor) {
            Db::lock('accounts');
            $a = $this->find($id, $role);
            $this->protectLastAdmin($a, $active, $a->Role);
            Sql::table('UserAccounts')->where('Id', $id)->update(['IsActive' => $active, 'SessionVersion' => $a->SessionVersion + 1, 'UpdatedAt' => Time::stamp(), 'UpdatedByUserId' => $actor]);
            if ($a->MemberId !== null) {
                Sql::table('Members')->where('Id', $a->MemberId)->update(['IsSuspended' => ! $active]);
            }
            if ($a->StaffUserId !== null) {
                Sql::table('StaffUsers')->where('Id', $a->StaffUserId)->update(['Active' => $active]);
            }
            $this->audit($active ? 'AccountActivated' : 'AccountDeactivated', $a, $actor);
            self::updateSearch($id);

            return self::dto(AuthService::accounts()->where('a.Id', $id)->first());
        });
    }

    /**
     * The password of somebody else's account is never chosen by hand: a random temporary one replaces it,
     * and its owner must change it at the next sign-in. One's own password only changes through auth/change-password.
     */
    public function reset(string $id, string $role, string $actor): array
    {
        return Db::transaction(function () use ($id, $role, $actor) {
            Db::lock('accounts');
            $a = $this->find($id, $role);
            if ($a->Id === $actor) {
                throw new ApiException(409, 'Votre propre mot de passe ne se réinitialise pas. Changez-le depuis « Mon mot de passe ».');
            }
            $temporary = Password::temporary();
            Sql::table('UserAccounts')->where('Id', $id)->update(
                ['SessionVersion' => $a->SessionVersion + 1, 'UpdatedAt' => Time::stamp(), 'UpdatedByUserId' => $actor] + $this->temporaryPasswordColumns($temporary));
            $this->audit('PasswordReset', $a, $actor);

            return ['account' => self::dto(AuthService::accounts()->where('a.Id', $id)->first()), 'temporaryPassword' => $temporary];
        });
    }
}
