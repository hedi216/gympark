<?php

namespace App\Services;

use App\Support\ApiException;
use App\Support\Db;
use App\Support\Guid;
use App\Support\Jwt;
use App\Support\Password;
use App\Support\Str;
use App\Support\Time;
use Illuminate\Support\Facades\DB as Sql;
use Symfony\Component\HttpFoundation\Cookie;

class AuthService
{
    public const COOKIE = 'gympark_access';

    /** Account joined with the names of its profile. */
    public static function accounts()
    {
        return Sql::table('UserAccounts as a')
            ->leftJoin('Members as m', 'm.Id', '=', 'a.MemberId')
            ->leftJoin('StaffUsers as s', 's.Id', '=', 'a.StaffUserId')
            ->select('a.*', 'm.MemberNumber', 'm.IsSuspended as MemberSuspended')
            ->selectRaw('coalesce(m.`FirstName`, s.`FirstName`, \'\') as `FirstName`, coalesce(m.`LastName`, s.`LastName`, \'\') as `LastName`');
    }

    public static function userDto(object $a): array
    {
        return [
            'id' => $a->Id, 'email' => $a->Email, 'role' => $a->Role, 'mustChangePassword' => (bool) $a->MustChangePassword,
            'memberId' => $a->MemberId, 'firstName' => $a->FirstName, 'lastName' => $a->LastName,
        ];
    }

    public function current(string $userId): object
    {
        return self::accounts()->where('a.Id', $userId)->first() ?? throw new ApiException(401, 'Session expirée.');
    }

    private function expired(object $account): bool
    {
        return $account->MustChangePassword && $account->TemporaryPasswordExpiresAt !== null
            && Time::parse($account->TemporaryPasswordExpiresAt) <= Time::now();
    }

    /** Resolves the cookie to the current database state of its session; token claims are never trusted for roles. */
    public function resolve(?string $token): ?object
    {
        $claims = Jwt::read($token);
        if (! Guid::valid($claims['jti'] ?? null)) {
            return null;
        }
        $session = Sql::table('AuthSessions')->where('Id', $claims['jti'])->first();
        if ($session === null || $session->RevokedAt !== null || Time::parse($session->ExpiresAt) <= Time::now()) {
            return null;
        }
        $account = self::accounts()->where('a.Id', $session->UserAccountId)->first();
        if ($account === null || ! $account->IsActive || (int) $session->Version !== (int) $account->SessionVersion
            || $account->MemberSuspended || $this->expired($account)) {
            return null;
        }
        $account->SessionId = $session->Id;

        return $account;
    }

    /** @return array{0: array, 1: Cookie} */
    public function login(string $identifier, string $password): array
    {
        $account = self::accounts()->where(fn ($q) => $q->where('a.NormalizedEmail', Str::normalizeEmail($identifier))
            ->orWhere('a.Username', Str::lower(Str::trim($identifier))))->first();
        if ($account === null) {
            Password::hash($password); // Same work as a real check: no account enumeration by timing.
            throw new ApiException(401, 'Email ou mot de passe incorrect.');
        }
        if ($account->LockedUntil !== null && Time::parse($account->LockedUntil) > Time::now()) {
            throw new ApiException(429, 'Trop de tentatives. Réessayez dans 15 minutes.');
        }
        $valid = Password::verify($account->PasswordHash, $password);
        if (! $account->IsActive || $account->MemberSuspended || ! $valid) {
            Db::transaction(function () use ($account) {
                $row = Sql::table('UserAccounts')->where('Id', $account->Id)->lockForUpdate()->first();
                $attempts = $row->FailedLoginAttempts + 1;
                $update = ['FailedLoginAttempts' => $attempts];
                if ($attempts >= 5) {
                    $update = ['FailedLoginAttempts' => 0, 'LockedUntil' => Time::db(Time::now()->addMinutes(15))];
                }
                Sql::table('UserAccounts')->where('Id', $account->Id)->update($update);
            });
            throw new ApiException(401, 'Email ou mot de passe incorrect.');
        }
        if ($this->expired($account)) {
            throw new ApiException(401, 'Le mot de passe temporaire a expiré. Demandez une réinitialisation à l’accueil.');
        }
        // Suspended application: valid credentials open no session, except the Super Admin's.
        if ($account->Role !== 'SUPER_ADMIN' && ServiceGate::isSuspended('app')) {
            $body = \App\Http\Middleware\GymSession::suspended($account->Role);
            throw new ApiException(503, $body['title'], $body['code']);
        }
        Sql::table('UserAccounts')->where('Id', $account->Id)
            ->update(['FailedLoginAttempts' => 0, 'LockedUntil' => null, 'LastLoginAt' => Time::stamp()]);

        return [self::userDto($account), $this->issue($account)];
    }

    private function issue(object $account): Cookie
    {
        $expires = Time::now()->addHour();
        $session = Db::insert('AuthSessions', ['UserAccountId' => $account->Id, 'Version' => $account->SessionVersion, 'ExpiresAt' => Time::db($expires), 'RevokedAt' => null]);
        $token = Jwt::issue(['sub' => $account->Id, 'jti' => $session->Id], $expires->getTimestamp());

        return $this->cookie($token, $expires->getTimestamp());
    }

    public function cookie(string $value, int $expires): Cookie
    {
        $secure = config('gym.secure_cookie');
        $secure = $secure === null || $secure === ''
            ? ! app()->environment('local', 'testing')
            : filter_var($secure, FILTER_VALIDATE_BOOLEAN);

        return new Cookie(self::COOKIE, $value, $expires, '/api', null, $secure, true, false, Cookie::SAMESITE_LAX);
    }

    /** @return array{0: array, 1: Cookie} */
    public function change(string $userId, string $current, string $new, string $confirm): array
    {
        $a = $this->current($userId);
        if ($this->expired($a)) {
            throw new ApiException(401, 'Le mot de passe temporaire a expiré.');
        }
        if (! Password::verify($a->PasswordHash, $current)) {
            throw new ApiException(400, 'Le mot de passe actuel est incorrect.');
        }
        if ($new !== $confirm) {
            throw new ApiException(400, 'Les nouveaux mots de passe ne correspondent pas.');
        }
        Password::validate($new);
        if ($current === $new) {
            throw new ApiException(400, 'Choisissez un mot de passe différent.');
        }
        $hash = Password::hash($new);

        return Db::transaction(function () use ($a, $hash) {
            Sql::table('UserAccounts')->where('Id', $a->Id)->update([
                'PasswordHash' => $hash, 'MustChangePassword' => false, 'TemporaryPasswordExpiresAt' => null,
                'SessionVersion' => $a->SessionVersion + 1, 'UpdatedAt' => Time::stamp(), 'FailedLoginAttempts' => 0, 'LockedUntil' => null,
            ]);
            $account = $this->current($a->Id);

            return [self::userDto($account), $this->issue($account)];
        });
    }

    public function logout(string $sessionId): void
    {
        Sql::table('AuthSessions')->where('Id', $sessionId)->update(['RevokedAt' => Time::stamp()]);
    }
}
