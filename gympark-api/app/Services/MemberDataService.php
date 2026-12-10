<?php

namespace App\Services;

use App\Support\ApiException;
use App\Support\Db;
use App\Support\GymConfig;
use App\Support\Str;
use App\Support\Time;
use Illuminate\Support\Facades\DB as Sql;

class MemberDataService
{
    public const MEMBERSHIP_STATUS = ['Active', 'ExpiringSoon', 'Paused', 'Expired', 'Cancelled'];

    public const PAYMENT_STATUS = ['Paid', 'Pending', 'Failed', 'Refunded'];

    public function __construct(private BookingService $bookings) {}

    private function member(string $id): object
    {
        return Sql::table('Members')->where('Id', $id)->first() ?? throw new ApiException(404, 'Adhérent introuvable.');
    }

    public function details(string $memberId, bool $staff): array
    {
        $member = $this->member($memberId);
        $subscriptions = Sql::table('Subscriptions as s')->join('MembershipPlans as p', 'p.Id', '=', 's.MembershipPlanId')
            ->where('s.MemberId', $memberId)->orderByDesc('s.StartDate')->select('s.*', 'p.Name', 'p.AccessMode')->get()->map(fn ($s) => [
                'id' => $s->Id, 'name' => $s->Name, 'startDate' => $s->StartDate, 'endDate' => $s->EndDate,
                'status' => self::MEMBERSHIP_STATUS[$s->Status], 'amountPaid' => (float) $s->AmountPaid, 'accessMode' => $s->AccessMode,
            ])->all();
        $payments = Sql::table('Payments')->where('MemberId', $memberId)->orderByDesc('CreatedAt')->get()->map(fn ($p) => [
            'id' => $p->Id, 'amount' => (float) $p->Amount, 'method' => $p->Method, 'status' => self::PAYMENT_STATUS[$p->Status], 'createdAt' => Time::iso($p->CreatedAt),
        ])->all();
        $attendance = Sql::table('CheckIns')->where('MemberId', $memberId)->orderByDesc('CheckedInAt')->get()
            ->map(fn ($c) => ['id' => $c->Id, 'checkedInAt' => Time::iso($c->CheckedInAt)])->all();

        return [
            'id' => $member->Id, 'memberNumber' => $member->MemberNumber, 'firstName' => $member->FirstName, 'lastName' => $member->LastName,
            'email' => $member->Email, 'phone' => $member->Phone, 'createdAt' => Time::iso($member->CreatedAt), 'isSuspended' => (bool) $member->IsSuspended,
            'subscriptions' => $subscriptions, 'payments' => $payments, 'attendance' => $attendance,
            'reservations' => $this->bookings->list(null, $memberId, $staff),
        ];
    }

    public function profile(string $id, ?string $first, ?string $last, ?string $phone): array
    {
        $this->member($id);
        $values = ['FirstName' => Str::trim($first), 'LastName' => Str::trim($last), 'Phone' => Str::trim($phone)];
        Sql::table('Members')->where('Id', $id)->update($values + ['UpdatedAt' => Time::stamp()]);

        return ['firstName' => $values['FirstName'], 'lastName' => $values['LastName'], 'phone' => $values['Phone']];
    }

    public function subscribe(string $memberId, string $planCode, string $startDate, float $amount): array
    {
        $this->member($memberId);
        if ($startDate < '2020-01-01' || $startDate > '2100-12-31') {
            throw new ApiException(400, 'Date de début invalide.');
        }
        $catalog = collect(GymConfig::data()['plans'])->firstWhere('id', $planCode) ?? throw new ApiException(400, 'Formule inconnue.');

        return Db::transaction(function () use ($memberId, $planCode, $startDate, $amount, $catalog) {
            Db::lock('subscriptions');
            $plan = Sql::table('MembershipPlans')->where('CatalogCode', $planCode)->first();
            if ($plan === null) {
                $mode = $catalog['accessMode'];
                $months = $mode === 'sessions' ? $catalog['validityMonths']
                    : (in_array($mode, ['morning', 'full'], true) ? (int) explode(' ', $catalog['durationLabel'])[0] : null);
                $plan = Db::insert('MembershipPlans', [
                    'CatalogCode' => $planCode, 'Name' => "{$catalog['name']} · {$catalog['durationLabel']}", 'Description' => '',
                    'Price' => $catalog['price'], 'AccessMode' => $mode, 'DurationMonths' => $months,
                    'DurationDays' => $mode === 'short' ? $catalog['validityDays'] : 0,
                    'SessionLimit' => $mode === 'sessions' ? $catalog['sessionLimit'] : null,
                    'AccessStartTime' => $mode === 'morning' ? $catalog['accessStartTime'].':00' : null,
                    'AccessEndTime' => $mode === 'morning' ? $catalog['accessEndTime'].':00' : null,
                    'PauseDaysAllowed' => 0, 'GuestPasses' => 0, 'LoyaltyPointsAwarded' => 0, 'Recommended' => false,
                    'AvailableOnline' => true, 'Visible' => true, 'Benefits' => '[]',
                ]);
            }
            $start = Time::day($startDate);
            $end = ($plan->DurationMonths !== null ? $start->addMonthsNoOverflow((int) $plan->DurationMonths) : $start->addDays((int) $plan->DurationDays))->subDay()->format('Y-m-d');
            $subscription = Db::insert('Subscriptions', [
                'MemberId' => $memberId, 'MembershipPlanId' => $plan->Id, 'StartDate' => $startDate, 'EndDate' => $end,
                'AmountPaid' => number_format($amount, 3, '.', ''), 'Status' => 0, 'PointsEarned' => 0, 'PauseDaysUsed' => 0, 'AutoRenew' => false,
            ]);

            return ['id' => $subscription->Id, 'startDate' => $startDate, 'endDate' => $end];
        });
    }
}
