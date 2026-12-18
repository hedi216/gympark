<?php

namespace Tests\Feature;

use App\Services\BootstrapService;
use App\Support\Password;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AccountsAndSecurityTest extends TestCase
{
    public function test_accounts_usernames_roles_expiry_and_last_admin_are_enforced(): void
    {
        $admin = $this->admin();
        [$staff] = $this->createAccount($admin, 'employees', 'employe');
        $profile = ['firstName' => 'Hédi', 'lastName' => 'Ben Ali', 'phone' => '20123456', 'isActive' => true];
        [$member, $account, $temporary] = $this->createAccount($staff, 'members', 'benali.hedi', $profile);
        $id = $account['id'];
        $this->assertSame('benali.hedi', $account['username']);
        $staff->post('employees', ['email' => 'no@test.local'])->assertStatus(403);
        foreach (['employees', 'spinning/policy', 'spinning/audit', 'settings/pricing'] as $path) {
            $staff->get($path)->assertStatus(403);
        }
        $staff->post('members', ['email' => 'new@test.local', 'username' => 'BENALI.HEDI'])->assertStatus(409);
        $this->assertSame('benali.hedi2', $staff->get('members/suggest-username?firstName=H%C3%A9di&lastName=Ben%20Ali')->json('username'));
        foreach (['Hédi', 'ben', 'benali.hedi', '20123456', 'benali.hedi@test.local'] as $search) {
            $this->assertSame(1, $staff->get('members?search='.rawurlencode($search))->json('total'), $search);
        }
        $member->post("members/$id/reset-password")->assertStatus(403);
        // Nobody chooses the password of another account: only a reset exists.
        $staff->post("members/$id/change-password", ['newPassword' => 'GymPark-SetByStaff-2026!'])->assertStatus(404);
        $member->get('auth/me')->assertOk();
        $reset = $staff->post("members/$id/reset-password")->assertSuccessful()->json('temporaryPassword');
        $member->get('auth/me')->assertStatus(401);
        $restricted = $this->login('benali.hedi', $reset, false);
        $restricted->get('spinning/me')->assertStatus(403);
        $staff->post("members/$id/send-credentials", ['temporaryPassword' => $reset])->assertStatus(503);
        $staff->post("members/$id/deactivate")->assertSuccessful();
        $restricted->get('auth/me')->assertStatus(401);
        $staff->post("members/$id/reactivate")->assertSuccessful();

        $this->travelToInstant($this->now()->addHours(73));
        $this->anonymous()->post('auth/login', ['email' => 'benali.hedi', 'password' => $reset])->assertStatus(401);

        // Sessions are one hour long, so sign in again after the jump in time.
        $admin = $this->login(self::ADMIN, self::CHANGED);
        $first = $admin->get('auth/me')->json();
        [$second, $secondAccount] = $this->createAccount($admin, 'employees', 'admin.second', ['isAdmin' => true]);
        $this->assertSame('ADMIN', $secondAccount['role']);
        // An administrator changes their own password, but only resets the one of another administrator.
        $admin->post("employees/{$first['id']}/reset-password")->assertStatus(409);
        $admin->get('auth/me')->assertOk();
        $this->assertTrue($admin->post("employees/{$secondAccount['id']}/reset-password")->assertSuccessful()->json('account.mustChangePassword'));
        $admin->post("employees/{$secondAccount['id']}/deactivate")->assertSuccessful();
        $second->get('auth/me')->assertStatus(401);
        $admin->post("employees/{$first['id']}/deactivate")->assertStatus(409);
        $admin->put("employees/{$first['id']}", ['email' => self::ADMIN, 'username' => DB::table('UserAccounts')->where('Id', $first['id'])->value('Username'), 'isActive' => true, 'isAdmin' => false])->assertStatus(409);
        $this->assertSame(1, DB::table('UserAccounts')->where('Role', 'ADMIN')->where('IsActive', true)->count());

        $audit = $admin->get('spinning/audit')->assertOk();
        $this->assertStringNotContainsString($reset, $audit->getContent());
        $this->assertStringNotContainsString($temporary, $audit->getContent());
        $this->assertContains('PasswordReset', array_column($audit->json('items'), 'action'));
    }

    public function test_usernames_are_lastname_dot_firstname_with_a_single_dot(): void
    {
        $admin = $this->admin();
        $examples = [
            ['Mohamed Hedi', 'Marzouk', 'marzouk.mohamedhedi'],
            ['Hedi', 'Ben Afia', 'benafia.hedi'],
            ['Ahmed Salah', 'Ben Ammar', 'benammar.ahmedsalah'],
            ['Jean-François', "D'Angelo", 'dangelo.jeanfrancois'],
        ];
        foreach (['members', 'employees'] as $kind) {
            foreach ($examples as $i => [$first, $last, $expected]) {
                $expected .= $kind === 'employees' ? '2' : ''; // the same names a second time
                $query = 'firstName='.rawurlencode($first).'&lastName='.rawurlencode($last);
                $this->assertSame($expected, $admin->get("$kind/suggest-username?$query")->json('username'));
                $created = $admin->post($kind, ['email' => "$kind$i@test.local", 'firstName' => $first, 'lastName' => $last])->assertSuccessful()->json('account');
                $this->assertSame($expected, $created['username']);
            }
        }
        foreach (['mohamed.hedi.marzouk', 'marzouk', 'ben afia.hedi', 'ben-afia.hedi', 'ben_afia.hedi', '.hedi', 'marzouk.', 'marzouk..hedi', 'benafïa.hedi'] as $invalid) {
            $admin->post('members', ['email' => 'invalid@test.local', 'username' => $invalid])->assertStatus(400);
        }
        // A correction typed by the team is kept, in lower case.
        $account = $admin->post('members', ['email' => 'corrected@test.local', 'firstName' => 'Hedi', 'lastName' => 'Marzouk', 'username' => 'Marzouki.Hedi'])->assertSuccessful()->json('account');
        $this->assertSame('marzouki.hedi', $account['username']);
        // An account older than the rule can still be edited, but only renamed to the new format.
        DB::table('UserAccounts')->where('Id', $account['id'])->update(['Username' => 'mohamed.hedi.marzouk']);
        $profile = ['email' => 'corrected@test.local', 'firstName' => 'Hedi', 'lastName' => 'Marzouk', 'phone' => '20000000', 'isActive' => true];
        $admin->put("members/{$account['id']}", $profile + ['username' => 'mohamed.hedi.marzouk'])->assertSuccessful();
        $admin->put("members/{$account['id']}", $profile + ['username' => 'hedi.marzouk.2'])->assertStatus(400);
        $admin->put("members/{$account['id']}", $profile + ['username' => 'marzouk.hedi'])->assertSuccessful();
    }

    public function test_password_hashes_created_by_the_former_dotnet_api_stay_valid(): void
    {
        // Produced by ASP.NET Core Identity (PBKDF2-HMAC-SHA512) in the former API from this test-only password.
        $hash = 'AQAAAAIAAzRQAAAAEJG4xy+piX79loHFdNb6/pZRZcRDN6/U95AjBRdTGEku+AP8jodeyxKQuQMnZZ6jvA==';
        $this->assertTrue(Password::verify($hash, 'DotNet-Compat-Fixture-2026!'));
        $this->assertFalse(Password::verify($hash, 'DotNet-Compat-Fixture-2026?'));
        DB::table('UserAccounts')->where('Role', 'ADMIN')->update(['PasswordHash' => $hash, 'MustChangePassword' => false, 'TemporaryPasswordExpiresAt' => null]);
        $this->anonymous()->post('auth/login', ['email' => self::ADMIN, 'password' => 'DotNet-Compat-Fixture-2026!'])->assertOk();
    }

    public function test_cross_site_requests_are_refused_and_failed_logins_lock_the_account(): void
    {
        $admin = $this->admin();
        $admin->headers = [];
        $admin->post('employees', ['email' => 'x@test.local'])->assertStatus(403);
        $admin->headers = ['HTTP_X_GYMPARK_REQUEST' => '1', 'HTTP_ORIGIN' => 'https://evil.example'];
        $admin->post('employees', ['email' => 'x@test.local'])->assertStatus(403);
        $admin->headers = ['HTTP_X_GYMPARK_REQUEST' => '1', 'HTTP_ORIGIN' => 'http://localhost:5190'];
        $admin->post('employees', ['email' => 'x@test.local'])->assertSuccessful();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->anonymous()->post('auth/login', ['email' => self::ADMIN, 'password' => 'Wrong-Password-1!'])->assertStatus(401);
        }
        $this->anonymous()->post('auth/login', ['email' => self::ADMIN, 'password' => self::CHANGED])->assertStatus(429);
        $this->travelToInstant($this->now()->addMinutes(16));
        $this->anonymous()->post('auth/login', ['email' => self::ADMIN, 'password' => self::CHANGED])->assertOk();
    }

    public function test_production_uses_a_secure_cookie_and_rate_limits_sign_in(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $cookie = $this->anonymous()->post('auth/login', ['email' => self::ADMIN, 'password' => $this->bootstrapPassword])->assertOk()->getCookie('gympark_access', false);
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertSame('/api', $cookie->getPath());
        for ($request = 2; $request <= 20; $request++) {
            $this->anonymous()->post('auth/login', ['email' => 'nobody@test.local', 'password' => 'Wrong-Password-1!'])->assertStatus(401);
        }
        $this->anonymous()->post('auth/login', ['email' => 'nobody@test.local', 'password' => 'Wrong-Password-1!'])->assertStatus(429);
    }

    public function test_legacy_profiles_are_imported_once_and_preserved(): void
    {
        DB::table('Members')->insert(['Id' => '11111111-1111-1111-1111-111111111111', 'CreatedAt' => '2026-01-01 00:00:00', 'Email' => 'legacy@test.local',
            'MemberNumber' => 'LEGACY-001', 'FirstName' => 'Legacy', 'LastName' => 'Profile', 'ReferralCode' => 'LEGACY', 'Phone' => '', 'Level' => 1, 'IsSuspended' => false, 'PreferredLanguage' => 'fr', 'MarketingConsent' => false, 'HallOfFameVisible' => false, 'PasswordHash' => 'preserved-old-hash']);
        $this->assertSame(1, app(BootstrapService::class)->initialize());
        $this->assertSame(0, app(BootstrapService::class)->initialize());
        $profile = DB::table('Members')->where('Id', '11111111-1111-1111-1111-111111111111')->first();
        $this->assertSame(['preserved-old-hash', 'LEGACY-001'], [$profile->PasswordHash, $profile->MemberNumber]);
        $account = DB::table('UserAccounts')->where('MemberId', $profile->Id)->first();
        $this->assertSame('LEGACY@TEST.LOCAL', $account->NormalizedEmail);
        $this->assertTrue((bool) $account->MustChangePassword);
        $this->assertNotSame($profile->PasswordHash, $account->PasswordHash);
        $this->assertSame(1, DB::table('UserAccounts')->where('Role', 'ADMIN')->count());
    }

    public function test_deployment_commands_can_be_repeated(): void
    {
        $this->assertSame(0, Artisan::call('gym:install'));
        $this->assertSame(0, Artisan::call('gym:install'));
        $this->assertSame(0, Artisan::call('gym:extend-schedule'));
        $this->assertSame(1, DB::table('UserAccounts')->count());
    }
}
