<?php

namespace Tests\Feature;

use App\Services\BillingScheduler;
use App\Services\BootstrapService;
use App\Services\ServiceGate;
use App\Support\Password;
use App\Support\Str;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\ApiClient;
use Tests\TestCase;

/** Super Admin module. Simulated dates, fictitious recipients, the "array" mailer: nothing real is ever sent or suspended. */
class BillingTest extends TestCase
{
    private const PROVIDER = 'provider@test.local';

    private const TEMPORARY = 'Gp-7ProviderTemp2026!';

    private string $siteRoot;

    /** @var array<int, array{0: ApiClient, 1: string, 2: string}> every signed-in client with the password that opens it */
    private array $sessions = [];

    private ?ApiClient $adminSession = null;

    protected function setUp(): void
    {
        parent::setUp();
        // The bootstrap administrator is created at the real date: sign in before the clock is moved to the simulated one.
        $this->adminSession = parent::admin();
        $this->siteRoot = sys_get_temp_dir().'/gympark-site-'.bin2hex(random_bytes(6));
        mkdir($this->siteRoot);
        config(['mail.default' => 'array', 'mail.from.address' => 'no-reply@test.local', 'gym.public_url' => 'http://localhost:5190', 'gym.site_root' => $this->siteRoot]);
        Mail::purge('array');
        $this->at('2027-10-01T09:00:00Z');
    }

    protected function login(string $identifier, string $password, bool $change = true): ApiClient
    {
        $client = parent::login($identifier, $password, $change);
        $account = DB::table('UserAccounts')->where('NormalizedEmail', Str::normalizeEmail($identifier))->orWhere('Username', strtolower($identifier))->first();
        $this->sessions[] = [$client, $identifier, Password::verify($account->PasswordHash, self::CHANGED) ? self::CHANGED : $password];

        return $client;
    }

    protected function admin(): ApiClient
    {
        return $this->adminSession;
    }

    /** Moves the simulated clock and signs every client in again (sessions last one hour). */
    private function at(string $instant): void
    {
        $this->travelToInstant($instant);
        foreach ($this->sessions as [$client, $identifier, $password]) {
            $client->cookie = null;
            $client->post('auth/login', ['email' => $identifier, 'password' => $password]);
        }
    }

    protected function tearDown(): void
    {
        @unlink("$this->siteRoot/".ServiceGate::FLAG);
        @rmdir($this->siteRoot);
        parent::tearDown();
    }

    private function superAdmin(): ApiClient
    {
        app(BootstrapService::class)->superAdministrator(self::PROVIDER, self::TEMPORARY, false);

        return $this->login(self::PROVIDER, self::TEMPORARY);
    }

    private function due(array $extra = []): array
    {
        return $extra + ['title' => 'Renouvellement annuel de l’hébergement', 'amount' => 200, 'dueDate' => '2027-12-31', 'showBanner' => true,
            'remindersEnabled' => true, 'isRecurring' => false, 'suspendApp' => false, 'suspendSite' => false];
    }

    private function recipients(ApiClient $super, array $emails = ['finance@test.local']): void
    {
        foreach ($emails as $email) {
            $super->post('billing/recipients', ['email' => $email, 'isActive' => true])->assertStatus(201);
        }
    }

    /** @return array<int, object> messages sent through the array mailer */
    private function sent(): array
    {
        return app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->all();
    }

    private function clearSent(): void
    {
        Mail::purge('array');
    }

    private function runCron(string $instant): array
    {
        $this->at($instant);

        return app(BillingScheduler::class)->run();
    }

    public function test_only_the_super_admin_reaches_the_financial_module_and_the_account_is_protected(): void
    {
        $super = $this->superAdmin();
        $admin = $this->admin();
        [$employee, $employeeAccount] = $this->createAccount($admin, 'employees', 'employee');
        [$member] = $this->createAccount($admin, 'members', 'member');
        $superId = $super->get('auth/me')->assertOk()->json('id');
        $this->assertSame('SUPER_ADMIN', $super->get('auth/me')->json('role'));

        foreach (['billing/dashboard', 'billing/dues', 'billing/services', 'billing/recipients', 'billing/notifications', 'billing/audit'] as $path) {
            $super->get($path)->assertOk();
            foreach ([$admin, $employee, $member] as $client) {
                $client->get($path)->assertStatus(403);
            }
            $this->anonymous()->get($path)->assertStatus(401);
        }
        $admin->post('billing/dues', $this->due())->assertStatus(403);
        $admin->post('billing/services/app/suspend', ['confirm' => true])->assertStatus(403);
        // Banners belong to the Gym Park administrator alone.
        $admin->get('billing/banners')->assertOk();
        foreach ([$employee, $member, $super] as $client) {
            $client->get('billing/banners')->assertStatus(403);
        }

        // Every administrator right, including the password management that was just delivered.
        $super->get('members')->assertOk();
        $super->get('employees')->assertOk();
        $super->post("employees/{$employeeAccount['id']}/reset-password")->assertSuccessful();
        $super->get('spinning/audit')->assertOk();

        // The Gym Park administrator can neither see, edit, disable nor reset the Super Admin, nor create one.
        $this->assertNotContains($superId, array_column($admin->get('employees')->json('items'), 'id'));
        $this->assertNotContains(self::PROVIDER, array_column($admin->get('employees')->json('items'), 'email'));
        $admin->get("employees/$superId")->assertStatus(404);
        $admin->put("employees/$superId", ['email' => 'x@test.local', 'username' => 'x.y', 'isActive' => true, 'isAdmin' => true])->assertStatus(404);
        $admin->post("employees/$superId/reset-password")->assertStatus(404);
        $admin->post("employees/$superId/deactivate")->assertStatus(404);
        $admin->post("employees/$superId/send-credentials", ['temporaryPassword' => 'x'])->assertStatus(404);
        $admin->post("members/$superId/reset-password")->assertStatus(404);
        $created = $admin->post('employees', ['email' => 'wannabe@test.local', 'username' => 'wannabe.super', 'role' => 'SUPER_ADMIN', 'isAdmin' => true])->assertSuccessful()->json('account');
        $this->assertSame('ADMIN', $created['role']);
        // The Super Admin resets an administrator's password, but does not choose it.
        $super->post("employees/{$created['id']}/change-password", ['newPassword' => 'GymPark-SetBySuper-2026!'])->assertStatus(404);
        $this->assertTrue($super->post("employees/{$created['id']}/reset-password")->assertSuccessful()->json('account.mustChangePassword'));
        $this->assertSame(0, DB::table('UserAccounts')->where('Role', 'SUPER_ADMIN')->where('Email', '!=', self::PROVIDER)->count());
        $this->login(self::PROVIDER, self::CHANGED)->get('auth/me')->assertOk();
    }

    public function test_first_super_admin_procedure_never_stores_a_default_credential(): void
    {
        $this->assertSame(0, DB::table('UserAccounts')->where('Role', 'SUPER_ADMIN')->count());
        config(['gym.super_admin_email' => self::PROVIDER, 'gym.super_admin_password' => self::TEMPORARY]);
        app(BootstrapService::class)->initialize();
        app(BootstrapService::class)->initialize();
        $this->assertSame(1, DB::table('UserAccounts')->where('Role', 'SUPER_ADMIN')->count());
        $this->assertTrue((bool) DB::table('UserAccounts')->where('Role', 'SUPER_ADMIN')->value('MustChangePassword'));
        $this->assertNotSame(self::TEMPORARY, DB::table('UserAccounts')->where('Role', 'SUPER_ADMIN')->value('PasswordHash'));
        // The temporary password forces a change before anything else.
        $client = $this->login(self::PROVIDER, self::TEMPORARY, false);
        $client->get('billing/dashboard')->assertStatus(403);
        $client->post('auth/change-password', ['currentPassword' => self::TEMPORARY, 'newPassword' => self::CHANGED, 'confirmPassword' => self::CHANGED])->assertSuccessful();
        $client->get('billing/dashboard')->assertOk();
        // Recovery (server access only): the password is re-armed, never readable.
        config(['gym.super_admin_password' => 'Gp-7RecoveryTemp2026!']);
        $this->assertSame(0, Artisan::call('gym:super-admin', ['email' => self::PROVIDER, '--reset' => true]));
        $client->get('auth/me')->assertStatus(401);
        $this->login(self::PROVIDER, 'Gp-7RecoveryTemp2026!', false)->get('billing/dashboard')->assertStatus(403);
        $this->assertSame(1, Artisan::call('gym:super-admin', ['email' => 'nobody@test.local', '--reset' => true]));
        $this->assertSame(1, Artisan::call('gym:super-admin', ['email' => self::ADMIN]));
    }

    public function test_dues_validate_amounts_and_dates_and_are_archived_never_deleted(): void
    {
        $super = $this->superAdmin();
        $super->post('billing/dues', $this->due(['amount' => 0]))->assertStatus(400);
        $super->post('billing/dues', $this->due(['amount' => -5]))->assertStatus(400);
        $super->post('billing/dues', $this->due(['amount' => '12.3456']))->assertStatus(400);
        $super->post('billing/dues', $this->due(['amount' => 'abc']))->assertStatus(400);
        $super->post('billing/dues', $this->due(['title' => '  ']))->assertStatus(400);
        $super->post('billing/dues', ['title' => 'Sans date', 'amount' => 10])->assertStatus(400);
        $super->post('billing/dues', $this->due(['suspensionDate' => '2027-12-30', 'suspendApp' => true]))->assertStatus(400);
        $super->post('billing/dues', $this->due(['suspendApp' => true]))->assertStatus(400);
        $this->assertSame(0, DB::table('BillingDues')->count());

        $created = $super->post('billing/dues', $this->due(['amount' => '1234.567', 'suspensionDate' => '2027-12-31']))->assertStatus(201)->json();
        $this->assertSame('1234.567', $created['amount']);
        $this->assertSame('pending', $created['status']);
        $this->assertSame('decimal(12,3)', strtolower(DB::selectOne("SHOW COLUMNS FROM BillingDues LIKE 'Amount'")->Type));
        $super->put("billing/dues/{$created['id']}", $this->due(['amount' => '1300', 'title' => 'Maintenance annuelle', 'suspensionDate' => '2028-01-10', 'suspendSite' => true]))
            ->assertOk()->assertJsonPath('amount', '1300.000')->assertJsonPath('services', ['site']);
        $super->put("billing/dues/{$created['id']}", $this->due(['suspensionDate' => '2027-01-01', 'suspendSite' => true]))->assertStatus(400);

        $super->post("billing/dues/{$created['id']}/archive", [])->assertStatus(400);
        $super->post("billing/dues/{$created['id']}/archive", ['confirm' => true])->assertOk()->assertJsonPath('isArchived', true);
        $this->assertSame(1, DB::table('BillingDues')->count());
        $this->assertCount(0, $super->get('billing/dues')->json('items'));
        $this->assertCount(1, $super->get('billing/dues?archived=true')->json('items'));
        $super->put("billing/dues/{$created['id']}", $this->due())->assertStatus(409);
        $audit = json_encode($super->get('billing/audit')->json());
        $this->assertStringContainsString('DueCreated', $audit);
        $this->assertStringContainsString('DueUpdated', $audit);
        $this->assertStringContainsString('DueArchived', $audit);
    }

    public function test_banners_follow_the_calendar_and_only_for_unpaid_dues(): void
    {
        $super = $this->superAdmin();
        $admin = $this->admin();
        $main = $super->post('billing/dues', $this->due(['suspensionDate' => '2028-01-10', 'suspendApp' => true, 'suspendSite' => true]))->json('id');
        $silent = $super->post('billing/dues', $this->due(['title' => 'Sans bannière', 'showBanner' => false]))->json('id');

        $banners = fn (string $instant) => (function () use ($instant, $admin) {
            $this->at($instant);

            return $admin->get('billing/banners')->assertOk()->json('items');
        })();
        $this->assertSame([], $banners('2027-10-30T12:00:00Z'));
        $info = $banners('2027-10-31T12:00:00Z');
        $this->assertSame(['info'], array_column($info, 'level'));
        $this->assertStringContainsString('200,000 TND', $info[0]['message']);
        $this->assertStringContainsString('31/12/2027', $info[0]['message']);
        $this->assertStringContainsString('Comeleon Studio', $info[0]['message']);
        $this->assertSame(['info'], array_column($banners('2027-12-31T12:00:00Z'), 'level'));
        $late = $banners('2028-01-01T12:00:00Z');
        $this->assertSame(['late'], array_column($late, 'level'));
        $this->assertStringContainsString('en retard', $late[0]['message']);
        $this->assertSame(['late'], array_column($banners('2028-01-06T12:00:00Z'), 'level'));
        $critical = $banners('2028-01-07T12:00:00Z');
        $this->assertSame(['critical'], array_column($critical, 'level'));
        $this->assertStringContainsString('Suspension imminente', $critical[0]['message']);
        $this->assertStringContainsString('10/01/2028', $critical[0]['message']);
        $this->assertStringContainsString('Application Gym Park', $critical[0]['message']);
        $this->assertStringContainsString('Site vitrine', $critical[0]['message']);

        // Several dues at once: critical first, then late, then information; each keeps its own alert.
        $late = $super->post('billing/dues', $this->due(['title' => 'Avance', 'dueDate' => '2027-12-20']))->json('id');
        $soon = $super->post('billing/dues', $this->due(['title' => 'Maintenance', 'dueDate' => '2028-01-15']))->json('id');
        $this->assertSame(['critical', 'late', 'info'], array_column($banners('2028-01-08T12:00:00Z'), 'level'));

        // Paying removes this due's alerts at once and leaves the other's.
        $this->at('2028-01-08T12:00:00Z');
        $super->post("billing/dues/$main/pay")->assertOk();
        $remaining = $admin->get('billing/banners')->json('items');
        $this->assertNotContains($main, array_column($remaining, 'id'));
        $this->assertNotContains($silent, array_column($remaining, 'id'));
        $this->assertSame([$late, $soon], array_column($remaining, 'id'));
        $this->assertSame(['late', 'info'], array_column($remaining, 'level'));
    }

    public function test_recipients_are_validated_unique_and_private_to_the_super_admin(): void
    {
        $super = $this->superAdmin();
        $super->post('billing/recipients', ['email' => 'not-an-email'])->assertStatus(400);
        $first = $super->post('billing/recipients', ['email' => 'Finance@Test.local'])->assertStatus(201)->json('id');
        $super->post('billing/recipients', ['email' => 'finance@test.local'])->assertStatus(409);
        $second = $super->post('billing/recipients', ['email' => 'owner@test.local', 'isActive' => false])->assertStatus(201)->json('id');
        $super->put("billing/recipients/$second", ['email' => 'finance@test.local'])->assertStatus(409);
        $super->put("billing/recipients/$second", ['email' => 'owner@test.local', 'isActive' => true])->assertOk()->assertJsonPath('isActive', true);
        $super->put("billing/recipients/$first", ['email' => 'finance2@test.local', 'isActive' => false])->assertOk();
        $super->delete("billing/recipients/$first")->assertNoContent();
        $this->assertCount(1, $super->get('billing/recipients')->json('items'));
        $this->assertSame(0, DB::table('BillingRecipients')->count() - 1);
        $this->admin()->get('billing/recipients')->assertStatus(403);
    }

    public function test_payment_confirmation_goes_to_each_recipient_alone_and_stops_the_reminders(): void
    {
        $super = $this->superAdmin();
        $this->recipients($super, ['finance@test.local', 'owner@test.local']);
        $id = $super->post('billing/dues', $this->due())->json('id');
        $this->runCron('2027-12-17T08:00:00Z');
        $this->assertCount(2, $this->sent());
        $this->clearSent();

        $this->at('2027-12-20T10:30:00Z');
        $super->post("billing/dues/$id/pay")->assertOk()->assertJsonPath('status', 'paid')->assertJsonPath('paidOn', '2027-12-20');
        $messages = $this->sent();
        $this->assertCount(2, $messages);
        foreach ($messages as $sent) {
            $this->assertCount(1, $sent->getEnvelope()->getRecipients());
            $html = $sent->getOriginalMessage()->getHtmlBody();
            $text = $sent->getOriginalMessage()->getTextBody();
            foreach (['Renouvellement annuel de l’hébergement', '200,000 TND', '31/12/2027', '20/12/2027', 'Payé', 'Comeleon Studio', 'Les rappels associés'] as $needle) {
                $this->assertStringContainsString($needle, $text);
            }
            // The existing Gym Park mail identity: logo, brand green, dark layout, club footer, no new charter.
            foreach (['/brand/gym-park-logo-dark.png', '#a9cf03', '#101514', 'GYM PARK', 'max-width:560px'] as $needle) {
                $this->assertStringContainsString($needle, $html);
            }
            $this->assertStringNotContainsString('réactivé', $text);
            $this->assertSame('no-reply@test.local', $sent->getOriginalMessage()->getFrom()[0]->getAddress());
        }
        // The next day nothing is sent for a paid due, and a second payment is refused without a second e-mail.
        $this->clearSent();
        $super->post("billing/dues/$id/pay")->assertStatus(409);
        $this->assertSame(0, count($this->sent()));
        $this->runCron('2027-12-21T08:00:00Z');
        $this->assertSame(0, count($this->sent()));
        $this->assertSame(1, DB::table('BillingNotifications')->where('Kind', 'payment_confirmed')->where('Recipient', 'finance@test.local')->count());
    }

    public function test_reminder_calendar_one_digest_per_recipient_and_no_duplicates(): void
    {
        $super = $this->superAdmin();
        $this->recipients($super, ['finance@test.local', 'owner@test.local']);
        $super->post('billing/dues', $this->due(['suspensionDate' => '2028-01-10', 'suspendApp' => true]))->assertStatus(201);
        $expected = [
            '2027-10-30' => null, '2027-10-31' => 'reminder_2m', '2027-11-29' => null, '2027-11-30' => 'reminder_1m', '2027-12-16' => null, '2027-12-17' => 'reminder_14d',
            '2027-12-24' => 'reminder_7d', '2027-12-25' => 'countdown', '2027-12-26' => 'countdown', '2027-12-27' => 'countdown', '2027-12-28' => 'countdown',
            '2027-12-29' => 'countdown', '2027-12-30' => 'countdown', '2027-12-31' => 'due_today', '2028-01-01' => 'overdue', '2028-01-06' => 'overdue',
            '2028-01-07' => 'suspension_warning', '2028-01-08' => 'overdue', '2028-01-10' => null, '2028-01-11' => 'suspended_reminder',
        ];
        $days = array_keys($expected);
        foreach ($days as $index => $day) {
            $this->clearSent();
            // 08:00 in Tunis; a 14-day gap between dates is covered by plain consecutive checks where it matters.
            $this->runCron($day.'T07:00:00Z');
            $kinds = DB::table('BillingNotifications')->where('ScheduledFor', $day)->pluck('Kind')->unique()->values()->all();
            // On the suspension day the suspension notice is the day's only message.
            $wanted = $day === '2028-01-10' ? ['service_suspended'] : ($expected[$day] === null ? [] : [$expected[$day]]);
            $this->assertSame($wanted, $kinds, $day);
            $this->assertCount($wanted === [] ? 0 : 2, $this->sent(), $day);
            // The Cron job running again the same day (also with a clock a few minutes later) sends nothing more.
            $before = DB::table('BillingNotifications')->count();
            $this->runCron($day.'T07:20:00Z');
            $this->assertSame($before, DB::table('BillingNotifications')->count(), $day);
            $this->assertCount($wanted === [] ? 0 : 2, $this->sent(), $day);
        }
        $this->assertSame(0, DB::table('BillingNotifications')->whereNotIn('Status', ['Sent'])->count());
    }

    public function test_late_creation_and_missed_cron_runs_send_only_the_current_reminder(): void
    {
        $super = $this->superAdmin();
        $this->recipients($super);
        $this->at('2027-12-27T07:00:00Z');
        $super->post('billing/dues', $this->due())->assertStatus(201);
        $this->runCron('2027-12-27T07:10:00Z');
        $this->assertSame(['countdown'], DB::table('BillingNotifications')->pluck('Kind')->all());
        $this->assertCount(1, $this->sent());
        // The server was down for two weeks: one overdue notice, not the backlog.
        $this->clearSent();
        $this->runCron('2028-01-14T07:00:00Z');
        $this->assertSame(['overdue'], DB::table('BillingNotifications')->where('ScheduledFor', '2028-01-14')->pluck('Kind')->all());
        $this->assertCount(1, $this->sent());
    }

    public function test_several_dues_the_same_day_make_one_message_led_by_the_most_important(): void
    {
        $super = $this->superAdmin();
        $this->recipients($super);
        $super->post('billing/dues', $this->due(['title' => 'Première avance']))->assertStatus(201);
        $super->post('billing/dues', $this->due(['title' => 'Domaine', 'dueDate' => '2027-12-20', 'suspensionDate' => '2027-12-24', 'suspendSite' => true]))->assertStatus(201);
        $this->runCron('2027-12-21T07:00:00Z');
        $messages = $this->sent();
        $this->assertCount(1, $messages);
        $text = $messages[0]->getOriginalMessage()->getTextBody();
        $this->assertStringContainsString('Première avance', $text);
        $this->assertStringContainsString('Domaine', $text);
        $this->assertStringContainsString('action requise', $messages[0]->getOriginalMessage()->getSubject());
        $this->assertSame(2, DB::table('BillingNotifications')->count());
    }

    public function test_smtp_failure_is_recorded_retried_and_never_undoes_a_payment(): void
    {
        $super = $this->superAdmin();
        $this->recipients($super);
        $id = $super->post('billing/dues', $this->due())->json('id');
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.mailers.smtp.scheme' => 'smtp',
            'mail.mailers.smtp.require_tls' => false, 'mail.mailers.smtp.auto_tls' => false, 'mail.mailers.smtp.timeout' => 2]);
        Mail::purge('smtp');
        $this->at('2027-12-20T09:00:00Z');
        $super->post("billing/dues/$id/pay")->assertOk()->assertJsonPath('isPaid', true);
        $row = DB::table('BillingNotifications')->where('Kind', 'payment_confirmed')->first();
        $this->assertSame('Pending', $row->Status);
        $this->assertSame(1, (int) $row->Attempts);
        $this->assertNotEmpty($row->LastError);
        $this->assertStringNotContainsString('password', strtolower($row->LastError));
        $this->assertTrue((bool) DB::table('BillingDues')->where('Id', $id)->value('IsPaid'));
        // Too early: the retry waits. Later, with a working server, it is delivered exactly once.
        $this->runCron('2027-12-20T09:05:00Z');
        $this->assertSame(1, (int) DB::table('BillingNotifications')->where('Id', $row->Id)->value('Attempts'));
        config(['mail.default' => 'array']);
        Mail::purge('array');
        $this->runCron('2027-12-20T09:30:00Z');
        $this->assertSame('Sent', DB::table('BillingNotifications')->where('Id', $row->Id)->value('Status'));
        $this->assertCount(1, $this->sent());
        $this->runCron('2027-12-20T10:30:00Z');
        $this->assertCount(1, $this->sent());
    }

    public function test_recurring_dues_renew_once_with_the_same_terms_and_calendar_edge_cases(): void
    {
        $super = $this->superAdmin();
        $this->recipients($super);
        $id = $super->post('billing/dues', $this->due(['isRecurring' => true, 'suspensionDate' => '2028-01-10', 'suspendApp' => true, 'suspendSite' => true, 'amount' => '200']))->json('id');
        $this->at('2027-12-20T10:00:00Z');
        $super->post("billing/dues/$id/pay")->assertOk()->assertJsonPath('nextDueId', fn ($next) => $next !== null);
        $next = DB::table('BillingDues')->where('PreviousDueId', $id)->first();
        $this->assertSame('2028-12-31', $next->DueDate);
        $this->assertSame('2029-01-10', $next->SuspensionDate);
        $this->assertSame('200.000', $next->Amount);
        $this->assertSame('Renouvellement annuel de l’hébergement', $next->Title);
        $this->assertSame([0, 1, 1, 1, 1, 1], [(int) $next->IsPaid, (int) $next->ShowBanner, (int) $next->RemindersEnabled, (int) $next->SuspendApp, (int) $next->SuspendSite, (int) $next->IsRecurring]);
        $this->assertStringContainsString('31/12/2028', $this->sent()[0]->getOriginalMessage()->getTextBody());
        // No duplicate, however it is triggered.
        $super->post("billing/dues/$id/pay")->assertStatus(409);
        $this->runCron('2027-12-21T09:00:00Z');
        $this->assertSame(1, DB::table('BillingDues')->where('PreviousDueId', $id)->count());
        // Editing the new due leaves the paid one untouched; the next due's reminders start on their own calendar.
        $super->put("billing/dues/{$next->Id}", $this->due(['amount' => '250', 'dueDate' => '2028-12-31', 'isRecurring' => true]))->assertOk();
        $this->assertSame('200.000', DB::table('BillingDues')->where('Id', $id)->value('Amount'));
        $super->post("billing/dues/$id/unpay", ['confirm' => true])->assertStatus(409);
        $this->clearSent();
        $this->runCron('2028-10-31T07:00:00Z');
        $this->assertSame(['reminder_2m'], DB::table('BillingNotifications')->where('DueId', $next->Id)->pluck('Kind')->all());

        // Leap day and end of month; a very late payment never renews into the past.
        $leap = $super->post('billing/dues', $this->due(['title' => 'Bissextile', 'dueDate' => '2028-02-29', 'isRecurring' => true]))->json('id');
        $this->at('2028-03-01T08:00:00Z');
        $super->post("billing/dues/$leap/pay")->assertOk();
        $this->assertSame('2029-02-28', DB::table('BillingDues')->where('PreviousDueId', $leap)->value('DueDate'));
        $month = $super->post('billing/dues', $this->due(['title' => 'Fin de mois', 'dueDate' => '2027-01-31', 'isRecurring' => true]))->json('id');
        $super->post("billing/dues/$month/pay")->assertOk();
        $this->assertSame('2029-01-31', DB::table('BillingDues')->where('PreviousDueId', $month)->value('DueDate'));
        $paidLate = $super->post('billing/dues', $this->due(['title' => 'En retard', 'dueDate' => '2025-06-30', 'isRecurring' => true]))->json('id');
        $super->post("billing/dues/$paidLate/pay")->assertOk();
        $this->assertSame('2028-06-30', DB::table('BillingDues')->where('PreviousDueId', $paidLate)->value('DueDate'));
        $this->assertGreaterThan(1, DB::table('BillingAudits')->where('Action', 'NextDueGenerated')->count());
    }

    public function test_correcting_a_payment_is_possible_until_the_renewal_exists(): void
    {
        $super = $this->superAdmin();
        $id = $super->post('billing/dues', $this->due())->json('id');
        $super->post("billing/dues/$id/unpay", ['confirm' => true])->assertStatus(409);
        $super->post("billing/dues/$id/pay")->assertOk();
        $super->post("billing/dues/$id/unpay", [])->assertStatus(400);
        $super->post("billing/dues/$id/unpay", ['confirm' => true])->assertOk()->assertJsonPath('isPaid', false)->assertJsonPath('paidAt', null);
        $this->assertContains('PaymentCorrected', array_column($super->get('billing/audit')->json('items'), 'action'));
    }

    public function test_application_suspension_blocks_everyone_but_the_super_admin_and_keeps_every_record(): void
    {
        $super = $this->superAdmin();
        $admin = $this->admin();
        [$employee, $employeeAccount] = $this->createAccount($admin, 'employees', 'employee');
        [$member, $memberAccount, $memberTemporary] = $this->createAccount($admin, 'members', 'member');
        $memberPassword = DB::table('UserAccounts')->where('Id', $memberAccount['id'])->value('PasswordHash');
        $counts = fn () => [DB::table('UserAccounts')->count(), DB::table('Members')->count(), DB::table('Subscriptions')->count()];
        $before = $counts();
        $id = $super->post('billing/dues', $this->due(['dueDate' => '2027-12-31', 'suspensionDate' => '2028-01-10', 'suspendApp' => true]))->json('id');
        $anonymous = $this->anonymous();
        $anonymous->get('public/service-status')->assertOk()->assertJsonPath('app', true);

        // The day before: everything works. The day of: the neutral answer, for open sessions and new sign-ins alike.
        $this->at('2028-01-09T22:50:00Z');
        foreach ([$admin, $employee, $member] as $client) {
            $client->get('auth/me')->assertOk();
        }
        // Tunis midnight (23:00 UTC) passes while the sessions are still valid.
        $this->travelToInstant('2028-01-09T23:10:00Z');
        $neutral = 'Ce service est temporairement indisponible. Veuillez contacter l’administration.';
        foreach ([$employee, $member] as $client) {
            $client->get('auth/me')->assertStatus(503)->assertJsonPath('title', $neutral)->assertJsonPath('code', 'service_suspended');
            $client->get('courses')->assertStatus(503);
        }
        $response = $admin->get('members')->assertStatus(503);
        $this->assertStringContainsString('Comeleon Studio', $response->json('title'));
        // Never a reason, an amount or a dispute.
        foreach ([$response->getContent(), $member->get('auth/me')->getContent(), $anonymous->get('public/service-status')->getContent()] as $body) {
            $this->assertDoesNotMatchRegularExpression('/TND|paiement|échéance|montant|200/iu', $body);
        }
        $anonymous->get('public/service-status')->assertOk()->assertJsonPath('app', false);
        $this->anonymous()->post('auth/login', ['email' => $memberAccount['username'], 'password' => self::CHANGED])->assertStatus(503)->assertJsonPath('code', 'service_suspended');
        $this->anonymous()->post('auth/login', ['email' => $memberAccount['username'], 'password' => 'wrong-password'])->assertStatus(401);
        $this->assertSame(0, DB::table('AuthSessions')->where('UserAccountId', $employeeAccount['id'])->whereNotNull('RevokedAt')->count());
        $admin->post('auth/logout')->assertNoContent();

        // The Super Admin keeps both its session and its module, and every administrator feature.
        $super->get('auth/me')->assertOk();
        $super->get('billing/dashboard')->assertOk();
        $super->get('members')->assertOk();
        $fresh = $this->anonymous();
        $fresh->post('auth/login', ['email' => self::PROVIDER, 'password' => self::CHANGED])->assertOk();

        // Nothing was deleted or altered.
        $this->assertSame($before, $counts());
        $this->assertSame($memberPassword, DB::table('UserAccounts')->where('Id', $memberAccount['id'])->value('PasswordHash'));
        $this->assertTrue((bool) DB::table('UserAccounts')->where('Id', $memberAccount['id'])->value('IsActive'));

        // Paying lifts it at once, for the sessions that were already open too.
        $super->post("billing/dues/$id/pay")->assertOk();
        $member->get('auth/me')->assertOk();
        $this->login($memberAccount['username'], self::CHANGED)->get('auth/me')->assertOk();
        $anonymous->get('public/service-status')->assertJsonPath('app', true);
    }

    public function test_the_two_services_are_independent_and_the_site_flag_follows_the_site(): void
    {
        $super = $this->superAdmin();
        $admin = $this->admin();
        $flag = "$this->siteRoot/".ServiceGate::FLAG;
        $siteDue = $super->post('billing/dues', $this->due(['title' => 'Site', 'suspensionDate' => '2028-01-05', 'suspendSite' => true]))->json('id');
        $this->assertSame(1, $this->runCron('2028-01-05T12:00:00Z')['transitions']);
        $this->assertFileExists($flag);
        $admin->get('auth/me')->assertOk();
        $statuses = collect($super->get('billing/services')->json('items'))->pluck('suspended', 'key')->all();
        $this->assertSame(['app' => false, 'site' => true], $statuses);
        $this->assertStringNotContainsString('TND', (string) file_get_contents($flag));

        // Paying one due does not reactivate a service another due still suspends.
        $appDue = $super->post('billing/dues', $this->due(['title' => 'Application', 'dueDate' => '2028-01-01', 'suspensionDate' => '2028-01-07', 'suspendApp' => true, 'suspendSite' => true]))->json('id');
        $this->at('2028-01-06T22:50:00Z');
        $this->travelToInstant('2028-01-06T23:10:00Z');
        app(BillingScheduler::class)->run();
        $admin->get('auth/me')->assertStatus(503);
        $super->post("billing/dues/$siteDue/pay")->assertOk();
        $this->assertFileExists($flag);
        $admin->get('auth/me')->assertStatus(503);
        // A manual suspension also survives the payment of the due that caused the automatic one.
        $super->post('billing/services/app/suspend', ['confirm' => true, 'note' => 'Litige contractuel'])->assertOk();
        $super->post("billing/dues/$appDue/pay")->assertOk();
        $this->assertFileDoesNotExist($flag);
        $admin->get('auth/me')->assertStatus(503);
        $this->assertStringNotContainsString('réactivé', $this->lastMessageText('app'));
        $super->post('billing/services/app/resume', ['confirm' => true])->assertOk();
        $admin->get('auth/me')->assertOk();
    }

    private function lastMessageText(string $needle = ''): string
    {
        $messages = $this->sent();

        return $messages === [] ? '' : end($messages)->getOriginalMessage()->getTextBody();
    }

    public function test_payment_and_reactivation_share_one_message_only_when_a_service_really_returns(): void
    {
        $super = $this->superAdmin();
        $this->recipients($super);
        $id = $super->post('billing/dues', $this->due(['suspensionDate' => '2028-01-10', 'suspendApp' => true, 'suspendSite' => true]))->json('id');
        $this->runCron('2028-01-10T08:00:00Z');
        $suspension = array_values(array_filter($this->sent(), fn ($m) => str_contains($m->getOriginalMessage()->getSubject(), 'suspendus')));
        $this->assertNotEmpty($suspension, 'a suspension notice is sent when the date is reached');
        $this->clearSent();
        $super->post("billing/dues/$id/pay")->assertOk();
        $messages = $this->sent();
        $this->assertCount(1, $messages, 'payment and reactivation in the same e-mail');
        $text = $messages[0]->getOriginalMessage()->getTextBody();
        $this->assertStringContainsString('réactivés', $text);
        $this->assertStringContainsString('Application Gym Park', $text);
        $this->assertFileDoesNotExist("$this->siteRoot/".ServiceGate::FLAG);
        $this->assertContains('ServiceReactivated', array_column($super->get('billing/audit')->json('items'), 'action'));
    }

    public function test_manual_control_requires_confirmation_and_is_journaled_and_reversible(): void
    {
        $super = $this->superAdmin();
        $admin = $this->admin();
        $super->post('billing/services/site/suspend', [])->assertStatus(400);
        $super->post('billing/services/unknown/suspend', ['confirm' => true])->assertStatus(404);
        $super->post('billing/services/site/suspend', ['confirm' => true, 'note' => 'Test'])->assertOk();
        $this->assertFileExists("$this->siteRoot/".ServiceGate::FLAG);
        $super->post('billing/services/site/suspend', ['confirm' => true])->assertStatus(409);
        $admin->get('auth/me')->assertOk();
        $super->post('billing/services/site/resume', ['confirm' => true])->assertOk();
        $this->assertFileDoesNotExist("$this->siteRoot/".ServiceGate::FLAG);
        $labels = array_column($super->get('billing/audit')->json('items'), 'action');
        $this->assertContains('ServiceManuallySuspended', $labels);
        $this->assertContains('ServiceManuallyResumed', $labels);
    }

    public function test_audit_log_and_history_never_contain_secrets(): void
    {
        config(['mail.mailers.smtp.password' => 'SmtpSecretValue-9f3']);
        $super = $this->superAdmin();
        $this->recipients($super);
        $id = $super->post('billing/dues', $this->due())->json('id');
        $super->post("billing/dues/$id/pay")->assertOk();
        $dump = json_encode([DB::table('BillingAudits')->get(), DB::table('BillingNotifications')->get(), $super->get('billing/audit')->json(), $super->get('billing/notifications')->json()]);
        foreach (['SmtpSecretValue', self::TEMPORARY, self::CHANGED, 'PasswordHash'] as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }
        $page = $super->get('billing/notifications')->json();
        $this->assertSame('Sent', $page['items'][0]['status']);
        $this->assertSame('finance@test.local', $page['items'][0]['recipient']);
        $dashboard = $super->get('billing/dashboard')->assertOk()->json();
        $this->assertSame(['total' => '200.000', 'paid' => '200.000', 'remaining' => '0.000'], $dashboard['totals']);
    }

    public function test_the_payments_screen_is_read_only_for_the_administrator_and_closed_to_everyone_else(): void
    {
        $super = $this->superAdmin();
        $admin = $this->admin();
        [$employee] = $this->createAccount($admin, 'employees', 'employee');
        [$member] = $this->createAccount($admin, 'members', 'member');
        $super->post('billing/dues', $this->due(['title' => 'Ancienne', 'amount' => '500.250', 'dueDate' => '2027-09-01']))->assertStatus(201);
        $paid = $super->post('billing/dues', $this->due(['title' => 'Réglée', 'amount' => '120', 'dueDate' => '2027-09-20']))->json('id');
        $super->post('billing/dues', $this->due(['title' => 'En retard', 'amount' => '99.999', 'dueDate' => '2027-09-10', 'suspensionDate' => '2027-10-02', 'suspendApp' => true]))->assertStatus(201);
        $super->post('billing/dues', $this->due(['title' => 'À venir', 'amount' => '10', 'dueDate' => '2027-12-31']))->assertStatus(201);
        $archived = $super->post('billing/dues', $this->due(['title' => 'Archivée', 'amount' => '77']))->json('id');
        $super->post("billing/dues/$archived/archive", ['confirm' => true])->assertOk();
        $super->post("billing/dues/$paid/pay")->assertOk();

        foreach ([$admin, $super] as $client) {
            $view = $client->get('billing/payments')->assertOk()->json();
            $this->assertSame(['paid' => '120.000', 'remaining' => '610.249'], $view['totals']);
            $this->assertSame(['Réglée'], array_column($view['paid'], 'title'));
            $this->assertSame('2027-10-01', $view['paid'][0]['paidOn']);
            $this->assertSame('paid', $view['paid'][0]['status']);
            $this->assertSame(['Ancienne', 'En retard', 'À venir'], array_column($view['upcoming'], 'title'));
            $status = array_column($view['upcoming'], 'status', 'title');
            $this->assertSame(['Ancienne' => 'overdue', 'En retard' => 'imminent', 'À venir' => 'pending'], $status);
            $this->assertSame('2027-10-02', array_column($view['upcoming'], 'suspensionDate', 'title')['En retard']);
            $this->assertNull(array_column($view['upcoming'], 'suspensionDate', 'title')['À venir']);
            // Only what the client needs: no reminder, recipient, recurrence or audit data.
            $this->assertSame(['amount', 'dueDate', 'id', 'paidOn', 'status', 'suspensionDate', 'title'], (function ($keys) { sort($keys); return $keys; })(array_keys($view['upcoming'][0])));
        }
        // Read-only for the administrator, closed to employees, coaches, members and anonymous callers.
        $this->assertSame(403, $employee->get('billing/payments')->status());
        $this->assertSame(403, $member->get('billing/payments')->status());
        $this->anonymous()->get('billing/payments')->assertStatus(401);
        $due = $admin->get('billing/payments')->json('upcoming.0.id');
        $admin->post('billing/dues', $this->due())->assertStatus(403);
        $admin->put("billing/dues/$due", $this->due())->assertStatus(403);
        $admin->post("billing/dues/$due/pay")->assertStatus(403);
        $admin->post("billing/dues/$due/archive", ['confirm' => true])->assertStatus(403);
        $admin->post('billing/recipients', ['email' => 'x@test.local', 'isActive' => true])->assertStatus(403);
        $admin->post('billing/services/site/suspend', ['confirm' => true])->assertStatus(403);
    }

    public function test_dashboard_totals_and_counts(): void
    {
        $super = $this->superAdmin();
        $super->post('billing/dues', $this->due(['title' => 'A', 'amount' => '1000', 'dueDate' => '2027-09-01']))->assertStatus(201);
        $paid = $super->post('billing/dues', $this->due(['title' => 'B', 'amount' => '500.250', 'dueDate' => '2027-12-01']))->json('id');
        $super->post('billing/dues', $this->due(['title' => 'C', 'amount' => '99.999', 'dueDate' => '2028-02-01', 'suspensionDate' => '2028-03-01', 'suspendSite' => true]))->assertStatus(201);
        $super->post("billing/dues/$paid/pay")->assertOk();
        $d = $super->get('billing/dashboard')->assertOk()->json();
        $this->assertSame(['total' => '1600.249', 'paid' => '500.250', 'remaining' => '1099.999'], $d['totals']);
        $this->assertSame(['pending' => 1, 'overdue' => 1], $d['counts']);
        $this->assertCount(1, $d['upcomingSuspensions']);
        $this->assertCount(2, $d['services']);
        $this->assertNotEmpty($d['recentActivity']);
    }

    public function test_cron_command_runs_and_is_protected_against_overlap(): void
    {
        $this->assertSame(0, Artisan::call('gym:billing-run'));
        $this->assertStringContainsString('"busy":false', Artisan::output());
        $c = config('database.connections.'.config('database.default'));
        $other = new \PDO("mysql:host={$c['host']};port={$c['port']};dbname={$c['database']}", $c['username'], $c['password']);
        $this->assertSame('1', (string) $other->query("SELECT GET_LOCK('gympark_billing_run', 0)")->fetchColumn());
        $this->assertSame(['busy' => true], app(BillingScheduler::class)->run());
        $other->query("SELECT RELEASE_LOCK('gympark_billing_run')");
        $this->assertFalse(app(BillingScheduler::class)->run()['busy']);
    }
}
