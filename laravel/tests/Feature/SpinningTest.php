<?php

namespace Tests\Feature;

use App\Support\Time;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApiClient;
use Tests\TestCase;

class SpinningTest extends TestCase
{
    private const IRREGULAR = [['row' => 0, 'column' => 0], ['row' => 0, 'column' => 2], ['row' => 1, 'column' => 0], ['row' => 1, 'column' => 1], ['row' => 1, 'column' => 4]];

    private int $members = 0;

    /** @return array{0: ApiClient, 1: string} client and member id */
    private function member(ApiClient $staff): array
    {
        [$client, $account] = $this->createAccount($staff, 'members', 'spin'.(++$this->members));

        return [$client, $account['memberId']];
    }

    private function layout(ApiClient $staff, array $bikes = self::IRREGULAR): array
    {
        return $staff->post('spinning/layouts', ['bikes' => $bikes])->assertSuccessful()->json();
    }

    private function iso(CarbonImmutable $instant): string
    {
        return $instant->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    private function newSession(ApiClient $staff, array $layout, int $days = 2): array
    {
        $start = $this->now()->addDays($days);

        return $staff->post('spinning/sessions', ['layoutId' => $layout['id'], 'startsAt' => $this->iso($start), 'endsAt' => $this->iso($start->addHour())])->assertSuccessful()->json();
    }

    private function bike(array $layout, int $index = 0): string
    {
        return $layout['bikes'][$index]['bikeId'];
    }

    private function book(ApiClient $client, array $session, string $bike)
    {
        return $client->post("spinning/sessions/{$session['id']}/reservations", ['bikeId' => $bike]);
    }

    private function policy(ApiClient $admin, array $values): void
    {
        $admin->put('spinning/policy', $values)->assertSuccessful();
    }

    /** Sessions expire after one hour: sign in again after moving the clock. */
    private function again(string $username): ApiClient
    {
        return $this->login(str_contains($username, '.') ? $username : "gym.$username", self::CHANGED);
    }

    public function test_layouts_permissions_and_identity_are_enforced(): void
    {
        $admin = $this->admin();
        [$staff] = $this->createAccount($admin, 'employees', 'employee');
        [$member] = $this->member($staff);
        [$other] = $this->member($staff);
        foreach (['spinning/me', 'spinning/reservations', 'spinning/sessions', 'spinning/layouts'] as $path) {
            $this->anonymous()->get($path)->assertStatus(401);
        }
        $member->post('spinning/layouts', ['bikes' => self::IRREGULAR])->assertStatus(403);
        $staff->put('spinning/policy', ['cancellationEnabled' => true, 'cancellationDeadlineHours' => 0])->assertStatus(403);
        $staff->post('spinning/layouts', ['bikes' => [['row' => 0, 'column' => 0], ['row' => 0, 'column' => 0]]])->assertStatus(400);
        $staff->post('spinning/layouts', ['bikes' => [['row' => -1, 'column' => 0]]])->assertStatus(400);
        $layout = $this->layout($staff);
        $this->assertSame([1, 2, 3, 4, 5], array_column($layout['bikes'], 'number'));
        $this->assertSame([0, 2, 0, 1, 4], array_column($layout['bikes'], 'column'));
        $session = $this->newSession($staff, $layout, 10);
        $member->post('spinning/sessions', ['layoutId' => $layout['id'], 'startsAt' => $this->iso($this->now()->addDays(12)), 'endsAt' => $this->iso($this->now()->addDays(12)->addHour())])->assertStatus(403);
        $plan = $member->get("spinning/sessions/{$session['id']}")->json();
        $this->assertFalse($plan['coach']['reservable']);
        $this->assertSame([5, 5], [$plan['totalPlaces'], $plan['availablePlaces']]);
        $this->assertFalse($this->book($member, $session, '00000000-0000-0000-0000-000000000000')->isSuccessful());
        $this->book($member, $session, $this->bike($layout))->assertSuccessful();
        $this->book($other, $session, $this->bike($layout))->assertStatus(409);
        $this->book($member, $session, $this->bike($layout, 1))->assertStatus(409);
        $this->book($other, $session, $this->bike($layout, 1))->assertSuccessful();

        $private = $member->get("spinning/sessions/{$session['id']}");
        $this->assertStringNotContainsString('memberId', $private->getContent());
        $this->assertStringNotContainsString('email', $private->getContent());
        $this->assertSame(3, $private->json('availablePlaces'));
        $this->assertCount(1, array_filter($private->json('bikes'), fn ($b) => $b['state'] === 'mine'));
        $member->get("spinning/sessions/{$session['id']}/reservations")->assertStatus(403);
        $this->assertCount(2, $staff->get("spinning/sessions/{$session['id']}/reservations")->json());
        $mine = $member->get('spinning/reservations')->json();
        $this->assertCount(1, $mine);
        $foreign = $other->get('spinning/reservations')->json();
        $member->delete("spinning/reservations/{$foreign[0]['id']}")->assertStatus(404);
        $second = $this->newSession($staff, $layout, 11);
        $this->book($member, $second, $this->bike($layout, 2))->assertSuccessful();
        $this->book($member, $second, $this->bike($layout, 3))->assertStatus(409);
        $dashboard = $member->get('spinning/me')->json();
        $this->assertSame(2, $dashboard['upcomingCount']);
        $this->assertSame($session['id'], $dashboard['nextReservation']['sessionId']);

        $staff->post('spinning/layouts', ['bikes' => [['bikeId' => $this->bike($layout, 4), 'row' => 0, 'column' => 0]]])->assertStatus(409);
        $revision = $this->layout($staff, array_map(fn ($b, $i) => ['bikeId' => $b['bikeId'], 'row' => $i, 'column' => 0], array_reverse($layout['bikes']), range(0, 4)));
        $this->assertNotSame($layout['id'], $revision['id']);
        $this->assertSame($this->bike($layout, 4), $this->bike($revision));
        $this->assertSame([1, 2, 3, 4, 5], array_column($revision['bikes'], 'number'));
        $old = $member->get("spinning/sessions/{$session['id']}")->json();
        $this->assertCount(5, $old['bikes']);
        $this->assertSame($this->bike($layout), $old['bikes'][0]['bikeId']);
        $large = $this->layout($staff, array_map(fn ($c) => ['bikeId' => $c < 5 ? $this->bike($layout, $c) : null, 'row' => 0, 'column' => $c], range(0, 64)));
        $this->assertCount(65, $large['bikes']);
        $member->post('me/class-reservations/'.$session['id'])->assertStatus(410);
    }

    public function test_cancellation_obeys_the_admin_policy_and_inclusive_deadline(): void
    {
        $admin = $this->admin();
        [$member] = $this->member($admin);
        $layout = $this->layout($admin);
        $session = $this->newSession($admin, $layout);
        $reservation = $this->book($member, $session, $this->bike($layout))->assertSuccessful()->json();
        $this->policy($admin, ['cancellationEnabled' => false, 'cancellationDeadlineHours' => 1]);
        $this->assertFalse($member->get('spinning/reservations')->json('0.canCancel'));
        $member->delete("spinning/reservations/{$reservation['id']}")->assertStatus(409);
        $this->policy($admin, ['cancellationEnabled' => true, 'cancellationDeadlineHours' => 1]);
        $start = CarbonImmutable::parse($session['startsAt']);

        $this->travelToInstant($start->subHour());
        $member = $this->again('spin1');
        $this->assertTrue($member->get('spinning/reservations')->json('0.canCancel'));
        $member->delete("spinning/reservations/{$reservation['id']}")->assertSuccessful();
        $this->assertSame(5, $member->get("spinning/sessions/{$session['id']}")->json('availablePlaces'));
        $again = $this->book($member, $session, $this->bike($layout))->assertSuccessful()->json();
        $this->travelToInstant($start->subHour()->addMicrosecond());
        $current = collect($member->get('spinning/reservations')->json())->firstWhere('id', $again['id']);
        $this->assertFalse($current['canCancel']);
        $member->delete("spinning/reservations/{$again['id']}")->assertStatus(409);
        $this->assertSame(0, $member->get('spinning/me')->json('totalAbsences'));
        $admin = $this->again(self::ADMIN);
        $admin->put('spinning/policy', ['cancellationEnabled' => true, 'cancellationDeadlineHours' => -1])->assertStatus(400);
        $admin->put('spinning/policy', ['cancellationEnabled' => true, 'cancellationDeadlineHours' => 1.5])->assertStatus(400);

        $this->travelToInstant($start->addHours(2));
        $member = $this->again('spin1');
        $admin = $this->again(self::ADMIN);
        $this->assertFalse($this->book($member, $session, $this->bike($layout, 1))->isSuccessful());
        $this->assertNotContains($session['id'], array_column($member->get('spinning/sessions')->json(), 'id'));
        $this->assertSame(0, $member->get('spinning/me')->json('totalAbsences'));

        // A zero-hour deadline includes the exact start instant, but nothing later.
        $zero = $this->newSession($admin, $layout, 2);
        $booking = $this->book($member, $zero, $this->bike($layout))->assertSuccessful()->json();
        $this->policy($admin, ['cancellationEnabled' => true, 'cancellationDeadlineHours' => 0]);
        $this->travelToInstant(CarbonImmutable::parse($zero['startsAt']));
        $this->again('spin1')->delete("spinning/reservations/{$booking['id']}")->assertSuccessful();
        $this->travelToInstant(CarbonImmutable::parse($zero['endsAt'])->addMinute());
        $this->again(self::ADMIN)->post("spinning/reservations/{$booking['id']}/attendance", ['status' => 'Absent'])->assertStatus(409);
        $this->assertSame(0, $this->again('spin1')->get('spinning/me')->json('totalAbsences'));
    }

    public function test_absences_are_audited_idempotent_and_only_staff_reset_sanctions(): void
    {
        $admin = $this->admin();
        [$staff] = $this->createAccount($admin, 'employees', 'employee');
        [$member, $memberId] = $this->member($staff);
        $layout = $this->layout($staff);
        $sessions = $reservations = [];
        for ($i = 1; $i <= 5; $i++) {
            $sessions[] = $session = $this->newSession($staff, $layout, $i);
            $reservations[] = $this->book($member, $session, $this->bike($layout))->assertSuccessful()->json('id');
        }
        $first = $reservations[0];
        $attendance = fn (ApiClient $c, string $id, string $status) => $c->post("spinning/reservations/$id/attendance", ['status' => $status]);
        $attendance($member, $first, 'Absent')->assertStatus(403);
        $member->post("spinning/members/$memberId/reset-sanction")->assertStatus(403);
        $this->assertFalse($attendance($staff, $first, 'Absent')->isSuccessful());
        $after = function (int $index) use (&$staff, &$member, $sessions) {
            $this->travelToInstant(CarbonImmutable::parse($sessions[$index]['endsAt'])->addMinute());
            $staff = $this->again('employee');
            $member = $this->again('spin1');
        };
        $dashboard = function () use (&$member) {
            return $member->get('spinning/me')->json();
        };

        $after(0);
        $attendance($staff, $first, 'Absent')->assertSuccessful();
        $attendance($staff, $first, 'Absent')->assertSuccessful();
        $this->assertSame([1, 1, true], [$dashboard()['totalAbsences'], $dashboard()['sanctionAbsences'], $dashboard()['bookingAllowed']]);
        $after(1);
        $attendance($staff, $reservations[1], 'Absent')->assertSuccessful();
        $this->assertSame([2, 2, false], [$dashboard()['totalAbsences'], $dashboard()['sanctionAbsences'], $dashboard()['bookingAllowed']]);
        $new = $this->newSession($staff, $layout, 10);
        $this->book($member, $new, $this->bike($layout, 1))->assertStatus(403);
        $this->assertCount(3, array_filter($member->get('spinning/reservations')->json(), fn ($r) => $r['status'] === 'Confirmed'));
        $staff->post("spinning/members/$memberId/reset-sanction")->assertSuccessful();
        $this->assertSame([2, 0, true], [$dashboard()['totalAbsences'], $dashboard()['sanctionAbsences'], $dashboard()['bookingAllowed']]);
        $this->book($member, $new, $this->bike($layout, 1))->assertSuccessful();
        // Replaying an absence recorded before the reset must not sanction again.
        $attendance($staff, $first, 'Absent');
        $this->assertSame(0, $dashboard()['sanctionAbsences']);
        $after(2);
        $attendance($staff, $reservations[2], 'Present')->assertSuccessful();
        $attendance($staff, $reservations[2], 'Absent')->assertSuccessful();
        $attendance($staff, $reservations[2], 'Present')->assertSuccessful();
        $after(3);
        $attendance($staff, $reservations[3], 'Absent')->assertSuccessful();
        $this->assertSame([3, 1], [$dashboard()['totalAbsences'], $dashboard()['sanctionAbsences']]);

        $member->get("spinning/members/$memberId/audit")->assertStatus(403);
        $audit = $staff->get("spinning/members/$memberId/audit")->assertOk()->json();
        $actions = array_count_values(array_column($audit, 'action'));
        $this->assertSame(3, $actions['Absent']);
        $this->assertSame(1, $actions['SanctionReset']);
        foreach ($audit as $entry) {
            $this->assertNotEmpty($entry['actorUserId']);
            $this->assertSame($memberId, $entry['memberId']);
            $this->assertNotEmpty($entry['createdAt']);
        }
        $this->assertGreaterThanOrEqual(5, DB::table('SpinAudits')->where('MemberId', $memberId)->count());

        // The team reads names and sentences, not identifiers.
        $history = collect($this->login(self::ADMIN, self::CHANGED)->get('spinning/audit')->assertOk()->json('items'));
        $this->assertNotEmpty($history);
        foreach ($history as $entry) {
            $this->assertNotSame('', $entry['actorName']);
            $this->assertNotSame('', $entry['actorRole']);
            $this->assertNotSame('', $entry['target'], $entry['action']);
            $readable = $entry['actorName'].$entry['target'].json_encode($entry['changes']);
            $this->assertDoesNotMatchRegularExpression('/[0-9a-f]{8}-[0-9a-f]{4}-/', $readable, $entry['action']);
        }
        $reset = $history->firstWhere('action', 'SanctionReset');
        $this->assertStringContainsString('Adhérent : ', $reset['target']);
        $this->assertSame('Absences comptées', $reset['changes'][0]['field']);
        $this->assertSame('0', $reset['changes'][0]['after']);
        $absent = $history->firstWhere('action', 'Absent');
        $this->assertStringContainsString('Séance du ', $absent['target']);
        $this->assertStringContainsString('Vélo ', $absent['target']);
        $this->assertSame([['field' => 'Présence', 'before' => 'Confirmée', 'after' => 'Absent']], $absent['changes']);

        // Only what really changed is listed, with the value it replaced.
        $admin = $this->login(self::ADMIN, self::CHANGED);
        $policy = $admin->get('spinning/policy')->json();
        $rules = array_intersect_key($policy, array_flip(['cancellationEnabled', 'cancellationDeadlineHours', 'sanctionsEnabled', 'sanctionThreshold']));
        $admin->put('spinning/policy', ['sanctionThreshold' => $policy['sanctionThreshold'] + 2] + $rules)->assertSuccessful();
        $latest = collect($admin->get('spinning/audit')->json('items'))->firstWhere('action', 'PolicyChanged');
        $this->assertSame([['field' => 'Absences avant blocage', 'before' => (string) $policy['sanctionThreshold'], 'after' => (string) ($policy['sanctionThreshold'] + 2)]], $latest['changes']);
    }

    public function test_recurrence_layout_protection_corrections_policy_and_staff_booking_work_together(): void
    {
        $admin = $this->admin();
        [$staff] = $this->createAccount($admin, 'employees', 'coach');
        [$member, $account] = $this->createAccount($staff, 'members', 'cycliste');
        $memberId = $account['memberId'];
        $layout = $this->layout($staff, [['row' => 0, 'column' => 0], ['row' => 1, 'column' => 0], ['row' => 1, 'column' => 1]]);
        $bike = $this->bike($layout);
        $first = Time::addDays($this->now()->format('Y-m-d'), 2);
        $input = ['layoutId' => $layout['id'], 'startDate' => $first, 'endDate' => Time::addDays($first, 3), 'weekdays' => range(0, 6), 'startTime' => '18:00:00', 'endTime' => '19:00:00'];
        $this->assertSame(4, $staff->post('spinning/schedule/preview', $input)->assertOk()->json('count'));
        $staff->post('spinning/schedule', $input)->assertSuccessful();
        $admin->post('spinning/schedule', $input)->assertStatus(409);
        $sessions = $staff->get('spinning/manage/sessions')->json();
        $this->assertCount(4, $sessions);
        $this->assertSame('17', substr($sessions[0]['startsAt'], 11, 2));
        $staffBook = fn (ApiClient $c, string $session) => $c->post("spinning/sessions/$session/staff-reservations", ['memberId' => $memberId, 'bikeId' => $bike]);
        $bookings = array_map(fn ($s) => $staffBook($staff, $s['id'])->assertSuccessful()->json('id'), $sessions);
        $member->post("spinning/sessions/{$sessions[0]['id']}/reservations", ['bikeId' => $bike])->assertStatus(409);
        $staff->post('spinning/layouts', ['baseLayoutId' => $layout['id'], 'bikes' => [['row' => 0, 'column' => 0]]])->assertStatus(409);
        $revised = $staff->post('spinning/layouts', ['baseLayoutId' => $layout['id'], 'bikes' => [['bikeId' => $bike, 'row' => 0, 'column' => 1], ['row' => 1, 'column' => 0]]])->assertSuccessful()->json();
        $this->assertCount(2, $revised['bikes']);
        $this->assertCount(3, $member->get("spinning/sessions/{$sessions[0]['id']}")->json('bikes'));
        $staff->post('spinning/layouts', ['baseLayoutId' => $layout['id'], 'bikes' => [['bikeId' => $bike, 'row' => 0, 'column' => 0]]])->assertStatus(409);
        $moved = CarbonImmutable::parse($sessions[3]['startsAt'])->addHours(2);
        $staff->put("spinning/sessions/{$sessions[3]['id']}", ['layoutId' => $layout['id'], 'startsAt' => $this->iso($moved), 'endsAt' => $this->iso($moved->addHour())])->assertSuccessful();
        $staff->post("spinning/sessions/{$sessions[3]['id']}/cancel")->assertSuccessful();
        $this->assertSame('Cancelled', $member->get('spinning/reservations')->json('3.status'));

        $signIn = function () use (&$admin, &$staff, &$member) {
            $admin = $this->again(self::ADMIN);
            $staff = $this->again('coach');
            $member = $this->again('cycliste');
        };
        $this->travelToInstant(CarbonImmutable::parse($sessions[1]['endsAt'])->addMinute());
        $signIn();
        foreach (array_slice($bookings, 0, 2) as $booking) {
            $staff->post("spinning/reservations/$booking/attendance", ['status' => 'Absent'])->assertSuccessful();
        }
        $this->assertFalse($member->get('spinning/me')->json('bookingAllowed'));
        $extra = $this->newSession($staff, $revised, 10);
        $staffBook($staff, $extra['id'])->assertStatus(403);
        $values = ['cancellationEnabled' => true, 'cancellationDeadlineHours' => 1];
        $this->policy($admin, $values + ['sanctionsEnabled' => true, 'sanctionThreshold' => 5]);
        $this->assertTrue($member->get('spinning/me')->json('bookingAllowed'));
        $this->policy($admin, $values + ['sanctionsEnabled' => false, 'sanctionThreshold' => 1]);
        $this->assertTrue($member->get('spinning/me')->json('bookingAllowed'));
        $staffBook($staff, $extra['id'])->assertSuccessful();
        $this->policy($admin, $values + ['sanctionsEnabled' => true, 'sanctionThreshold' => 1]);
        $this->assertFalse($member->get('spinning/me')->json('bookingAllowed'));
        $staff->post("members/{$account['id']}/deactivate")->assertSuccessful();
        $staff->post("spinning/members/$memberId/reset-sanction")->assertSuccessful();
        $staffBook($staff, $extra['id'])->assertStatus(403);
        $staff->post("members/{$account['id']}/reactivate")->assertSuccessful();

        $this->travelToInstant(CarbonImmutable::parse($sessions[2]['endsAt'])->addMinute());
        $signIn();
        $staff->post("spinning/sessions/{$sessions[2]['id']}/attendance", ['entries' => [['reservationId' => $bookings[2], 'status' => 'Absent']]])->assertSuccessful();
        $staff->post("spinning/reservations/{$bookings[0]}/attendance", ['status' => 'Present'])->assertSuccessful();
        $dashboard = $member->get('spinning/me')->json();
        $this->assertSame([2, 1], [$dashboard['totalAbsences'], $dashboard['sanctionAbsences']]);
        $staff->post("spinning/reservations/{$bookings[2]}/attendance", ['status' => 'Present'])->assertSuccessful();
        $staff->post("spinning/reservations/{$bookings[2]}/attendance", ['status' => 'Present'])->assertSuccessful();
        $dashboard = $member->get('spinning/me')->json();
        $this->assertSame([1, 0, true], [$dashboard['totalAbsences'], $dashboard['sanctionAbsences'], $dashboard['bookingAllowed']]);
        $admin->put('spinning/policy', ['cancellationEnabled' => true, 'cancellationDeadlineHours' => 0, 'sanctionThreshold' => 0])->assertStatus(400);
        $this->assertSame(2, $staff->get("spinning/members/$memberId")->json('completedCourses'));
    }
}
