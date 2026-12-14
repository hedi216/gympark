<?php

namespace Tests;

use App\Services\BootstrapService;
use App\Support\Time;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;
use Tests\Support\ApiClient;

/** Real MariaDB/MySQL, real HTTP kernel, authentication and constraints; a fresh schema per test. */
abstract class TestCase extends BaseTestCase
{
    protected const ADMIN = 'admin@test.local';

    protected const CHANGED = 'GymPark-Changed-2026!';

    protected string $bootstrapPassword;

    protected function setUp(): void
    {
        parent::setUp();
        if (! str_ends_with((string) config('database.connections.'.config('database.default').'.database'), '_test')) {
            throw new RuntimeException('Refusing to wipe a database whose name does not end in "_test".');
        }
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampMsUTC((int) (microtime(true) * 1000)));
        $this->bootstrapPassword = 'Gp-7'.strtoupper(bin2hex(random_bytes(12)));
        config([
            'gym.jwt_key' => bin2hex(random_bytes(48)),
            'gym.bootstrap_email' => self::ADMIN,
            'gym.bootstrap_password' => $this->bootstrapPassword,
            'gym.origins' => ['http://localhost:5190'],
            'mail.mailers.smtp.host' => null,
        ]);
        Artisan::call('migrate:fresh', ['--force' => true]);
        app(BootstrapService::class)->initialize();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    protected function travelToInstant(CarbonImmutable|string $instant): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($instant)->utc());
    }

    protected function now(): CarbonImmutable
    {
        return Time::now();
    }

    protected function anonymous(): ApiClient
    {
        return new ApiClient($this);
    }

    /** Signs in and, unless told otherwise, performs the mandatory first password change. */
    protected function login(string $identifier, string $password, bool $change = true): ApiClient
    {
        $client = $this->anonymous();
        $user = $client->post('auth/login', ['email' => $identifier, 'password' => $password])->assertOk()->json();
        if ($change && $user['mustChangePassword']) {
            $client->post('auth/change-password', ['currentPassword' => $password, 'newPassword' => self::CHANGED, 'confirmPassword' => self::CHANGED])->assertSuccessful();
        }

        return $client;
    }

    protected function admin(): ApiClient
    {
        return $this->login(self::ADMIN, $this->bootstrapPassword);
    }

    /** @return array{0: ApiClient, 1: array, 2: string} signed-in client, account, temporary password */
    protected function createAccount(ApiClient $creator, string $kind, string $username, array $extra = []): array
    {
        // Usernames are "nom.prenom": short test names are completed.
        $username = str_contains($username, '.') ? $username : "gym.$username";
        $created = $creator->post($kind, $extra + ['email' => "$username@test.local", 'username' => $username])->assertSuccessful()->json();

        return [$this->login($username, $created['temporaryPassword']), $created['account'], $created['temporaryPassword']];
    }
}
