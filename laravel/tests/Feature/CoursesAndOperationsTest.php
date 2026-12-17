<?php

namespace Tests\Feature;

use App\Support\Time;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CoursesAndOperationsTest extends TestCase
{
    private function course(string $name): array
    {
        return ['name' => $name, 'description' => 'Integration test', 'category' => 'Fitness', 'defaultDurationMinutes' => 60,
            'defaultCapacity' => 2, 'reservationRequired' => true, 'active' => true, 'publiclyVisible' => true];
    }

    public function test_permissions_passwords_publication_capacity_and_history_work_together(): void
    {
        $anonymous = $this->anonymous();
        $anonymous->get('members')->assertStatus(401);
        $anonymous->post('courses', $this->course('Denied'))->assertStatus(401);
        $admin = $this->login(self::ADMIN, $this->bootstrapPassword, false);
        $admin->get('members')->assertStatus(403);
        $admin->get('courses')->assertStatus(403);
        $admin->post('auth/change-password', ['currentPassword' => $this->bootstrapPassword, 'newPassword' => self::CHANGED, 'confirmPassword' => self::CHANGED])->assertSuccessful();
        $this->anonymous()->post('auth/login', ['email' => self::ADMIN, 'password' => $this->bootstrapPassword])->assertStatus(401);
        [$staff, $employee] = $this->createAccount($admin, 'employees', 'employee');
        foreach (['employees', "employees/{$employee['id']}/change-password", "employees/{$employee['id']}/deactivate"] as $path) {
            $staff->post($path, ['email' => 'denied@test.local'])->assertStatus(403);
        }
        $staff->get('employees')->assertStatus(403);
        $created = $staff->post('members', ['email' => 'member@test.local', 'role' => 'ADMIN'])->assertSuccessful()->json();
        $account = $created['account'];
        $memberId = $account['memberId'];
        $this->assertSame('MEMBER', $account['role']);
        $this->assertTrue($account['mustChangePassword']);
        $admin->post('employees', ['email' => 'MEMBER@test.local'])->assertStatus(409);
        $member = $this->login('member@test.local', $created['temporaryPassword'], false);
        $member->get('me')->assertStatus(403);
        $member->post('auth/change-password', ['currentPassword' => $created['temporaryPassword'], 'newPassword' => self::CHANGED, 'confirmPassword' => self::CHANGED])->assertSuccessful();
        foreach (['members', 'employees', 'courses'] as $path) {
            $member->post($path, $this->course('Denied'))->assertStatus(403);
        }
        $this->assertSame($memberId, $member->get('me')->assertOk()->json('id'));

        $course = $staff->post('courses', $this->course('Published by employee'))->assertSuccessful()->json();
        $admin->post('courses', $this->course('Published by admin'))->assertSuccessful();
        $date = Time::addDays(Time::today(), 2);
        $input = ['courseId' => $course['id'], 'startDate' => $date, 'endDate' => Time::addDays($date, 14), 'recurrence' => 'Weekly',
            'weekdays' => [Time::weekday($date)], 'startTime' => '18:00:00', 'durationMinutes' => 60, 'capacity' => 2, 'active' => true];
        $series = $staff->post('class-series', $input)->assertSuccessful()->json();
        $range = "class-sessions?from=$date&to=".Time::addDays($date, 14);
        $response = $anonymous->get($range)->assertOk();
        $sessions = $response->json();
        $this->assertCount(3, $sessions);
        $id = $sessions[0]['id'];
        $this->assertSame('Published by employee', $sessions[0]['courseName']);
        $this->assertSame('17', substr($sessions[0]['startsAt'], 11, 2));
        $anonymous->get("class-sessions/$id/reservations")->assertStatus(401);
        $member->get("class-sessions/$id/reservations")->assertStatus(403);
        $this->assertStringNotContainsStringIgnoringCase('email', $response->getContent());
        $staff->post('class-series/generate')->assertSuccessful();
        $this->assertCount(3, $anonymous->get($range)->json());
        $member->post("me/class-reservations/$id", ['memberId' => $memberId])->assertStatus(410);
        $staff->post("class-sessions/$id/reservations", ['memberId' => $memberId])->assertSuccessful();
        $staff->post("class-sessions/$id/reservations", ['memberId' => $memberId])->assertStatus(409);

        $others = [];
        for ($i = 0; $i < 6; $i++) {
            $others[] = $staff->post('members', ['email' => "race$i@test.local"])->assertSuccessful()->json('account.memberId');
        }
        // Sequential here; the simultaneous version is in ConcurrencyTest.
        $statuses = array_map(fn ($other) => $staff->post("class-sessions/$id/reservations", ['memberId' => $other])->status(), $others);
        $this->assertSame(1, count(array_filter($statuses, fn ($s) => $s < 300)));
        $this->assertSame(5, count(array_filter($statuses, fn ($s) => $s === 409)));
        $full = $anonymous->get("class-sessions/$id")->json();
        $this->assertSame([2, 0], [$full['bookedCount'], $full['remainingPlaces']]);
        $staff->put("class-sessions/$id", ['startsAt' => $full['startsAt'], 'endsAt' => $full['endsAt'], 'capacity' => 1])->assertStatus(409);
        $changed = $staff->put("class-series/{$series['id']}", array_merge($input, ['startTime' => '19:00:00', 'capacity' => 3]))->assertSuccessful()->json();
        $this->assertSame(1, $changed['preservedBookedOrOverriddenSessions']);
        $this->assertSame('17', substr($anonymous->get("class-sessions/$id")->json('startsAt'), 11, 2));
        $member->delete("me/class-reservations/$id")->assertSuccessful();
        $this->assertSame(1, $anonymous->get("class-sessions/$id")->json('remainingPlaces'));
        $staff->post("class-sessions/$id/reservations", ['memberId' => $memberId])->assertSuccessful();
        $this->assertCount(2, $staff->get("class-sessions/$id/reservations")->assertOk()->json());
        $staff->post("class-sessions/$id/cancel")->assertSuccessful();
        $this->assertSame('Cancelled', $anonymous->get("class-sessions/$id")->json('status'));
        $staff->post("class-sessions/$id/reservations", ['memberId' => $memberId])->assertStatus(409);

        $reset = 'GymPark-SetByStaff-2026!';
        $staff->post("members/{$account['id']}/change-password", ['newPassword' => $reset])->assertSuccessful();
        $member->get('auth/me')->assertStatus(401);
        $restricted = $this->login('member@test.local', $reset, false);
        $restricted->get('auth/me')->assertOk();
        $staff->post("members/{$account['id']}/deactivate")->assertSuccessful();
        $restricted->get('auth/me')->assertStatus(401);
        $this->anonymous()->post('auth/login', ['email' => 'member@test.local', 'password' => $reset])->assertStatus(401);
        $this->assertNotSame($reset, DB::table('UserAccounts')->where('Id', $account['id'])->value('PasswordHash'));
        $fetched = $staff->get("members/{$account['id']}")->json();
        $this->assertArrayNotHasKey('passwordHash', $fetched);
        $this->assertArrayNotHasKey('temporaryPassword', $fetched);

        $adminCourse = $admin->post('courses', $this->course('Admin public dates'))->assertSuccessful()->json('id');
        $other = Time::addDays($date, 21);
        $admin->post('class-series', ['courseId' => $adminCourse, 'startDate' => $other, 'recurrence' => 'Once', 'weekdays' => [],
            'startTime' => '09:00:00', 'durationMinutes' => 60, 'capacity' => 20, 'active' => true])->assertSuccessful();
        $staff->post('class-series', ['courseId' => $adminCourse, 'startDate' => Time::addDays($other, 1), 'endDate' => Time::addDays($other, 3), 'recurrence' => 'Daily',
            'weekdays' => [], 'startTime' => '10:00:00', 'durationMinutes' => 60, 'capacity' => 20, 'active' => true])->assertSuccessful();
        $period = "class-sessions?from=$other&to=".Time::addDays($other, 4);
        $published = $anonymous->get($period)->json();
        $this->assertCount(4, $published);
        $this->assertSame([$adminCourse], array_values(array_unique(array_column($published, 'courseId'))));
        $admin->put("courses/$adminCourse", ['name' => 'Admin public dates', 'description' => 'Private', 'category' => 'Fitness',
            'defaultDurationMinutes' => 60, 'defaultCapacity' => 20, 'active' => true, 'publiclyVisible' => false])->assertSuccessful();
        $this->assertCount(0, $anonymous->get($period)->json());

        $staff->post("operations/members/$memberId/subscriptions", ['planCode' => 'libre-1', 'startDate' => $date, 'amountPaid' => 130])->assertSuccessful();
        $staff->post('operations/payments', ['memberId' => $memberId, 'amount' => 130, 'method' => 'Espèces'])->assertSuccessful();
        $staff->post("members/{$account['id']}/reactivate")->assertSuccessful();
        $staff->post('operations/attendance', ['memberId' => $memberId])->assertSuccessful();
        $details = $staff->get("operations/members/$memberId")->assertOk()->json();
        $this->assertCount(1, $details['subscriptions']);
        $this->assertCount(1, $details['payments']);
        $this->assertCount(1, $details['attendance']);
    }
}
