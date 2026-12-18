<?php

namespace App\Http\Controllers;

use App\Services\MemberDataService;
use App\Support\ApiException;
use App\Support\Db;
use App\Support\Input;
use App\Support\Time;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB as Sql;

class OperationsController extends Controller
{
    public function __construct(private MemberDataService $data) {}

    public function member(string $memberId)
    {
        return response()->json($this->data->details($memberId, true));
    }

    public function subscribe(Request $request, string $memberId)
    {
        $input = Input::json($request);
        $plan = $input->string('PlanCode', required: true);
        $start = $input->date('StartDate');
        $amount = $input->decimal('AmountPaid', 0, 100000);
        $input->check();

        return response()->json($this->data->subscribe($memberId, $plan, $start, $amount));
    }

    public function cancelSubscription(string $id)
    {
        $changed = Sql::table('Subscriptions')->where('Id', $id)->update(['Status' => 4, 'UpdatedAt' => Time::stamp()]);

        return $changed === 0 ? $this->notFound() : response()->noContent();
    }

    private function latest(string $table, string $order)
    {
        return Sql::table("$table as t")->join('Members as m', 'm.Id', '=', 't.MemberId')->orderByDesc("t.$order")->limit(200);
    }

    public function subscriptions()
    {
        return response()->json($this->latest('Subscriptions', 'CreatedAt')->join('MembershipPlans as p', 'p.Id', '=', 't.MembershipPlanId')
            ->get(['t.*', 'm.Email as Member', 'p.Name as Plan'])->map(fn ($s) => [
                'id' => $s->Id, 'memberId' => $s->MemberId, 'member' => $s->Member, 'plan' => $s->Plan, 'startDate' => $s->StartDate,
                'endDate' => $s->EndDate, 'status' => MemberDataService::MEMBERSHIP_STATUS[$s->Status], 'amountPaid' => (float) $s->AmountPaid,
            ]));
    }

    public function attendance()
    {
        return response()->json($this->latest('CheckIns', 'CheckedInAt')->get(['t.*', 'm.Email as Member'])
            ->map(fn ($c) => ['id' => $c->Id, 'memberId' => $c->MemberId, 'member' => $c->Member, 'checkedInAt' => Time::iso($c->CheckedInAt)]));
    }

    public function checkIn(Request $request)
    {
        $input = Input::json($request);
        $memberId = $input->guid('MemberId');
        $input->check();
        $active = Sql::table('UserAccounts as a')->join('Members as m', 'm.Id', '=', 'a.MemberId')
            ->where('a.MemberId', $memberId)->where('a.IsActive', true)->where('m.IsSuspended', false)->exists();
        if (! $active) {
            throw new ApiException(400, 'Adhérent inactif ou introuvable.');
        }
        $row = Db::insert('CheckIns', ['MemberId' => $memberId, 'CheckedInAt' => Time::stamp(), 'CheckedInByStaffId' => $this->account($request)->Id, 'WasManualOverride' => true]);

        return response()->json(['id' => $row->Id, 'checkedInAt' => Time::iso($row->CheckedInAt)]);
    }

    public function payments()
    {
        return response()->json($this->latest('Payments', 'CreatedAt')->get(['t.*', 'm.Email as Member'])->map(fn ($p) => [
            'id' => $p->Id, 'memberId' => $p->MemberId, 'member' => $p->Member, 'amount' => (float) $p->Amount, 'method' => $p->Method,
            'status' => MemberDataService::PAYMENT_STATUS[$p->Status], 'createdAt' => Time::iso($p->CreatedAt),
        ]));
    }

    public function payment(Request $request)
    {
        $input = Input::json($request);
        $memberId = $input->guid('MemberId');
        $amount = $input->decimal('Amount', 0.001, 100000);
        $method = $input->string('Method', required: true, max: 80);
        $input->check();
        if (! Sql::table('Members')->where('Id', $memberId)->exists()) {
            throw new ApiException(404, 'Adhérent introuvable.');
        }
        $row = Db::insert('Payments', [
            'MemberId' => $memberId, 'Amount' => number_format($amount, 3, '.', ''), 'Method' => $method, 'Status' => 0,
            'Currency' => 'TND', 'DiscountApplied' => 0,
        ]);

        return response()->json(['id' => $row->Id, 'amount' => (float) $row->Amount, 'createdAt' => Time::iso($row->CreatedAt)]);
    }

    public function overview()
    {
        return response()->json([
            'members' => Sql::table('UserAccounts')->where('Role', 'MEMBER')->where('IsActive', true)->count(),
            'upcomingSessions' => Sql::table('ClassSessions')->where('StartsAt', '>', Time::stamp())->where('Status', 'Scheduled')->count(),
            'upcomingReservations' => Sql::table('ClassReservations as r')->join('ClassSessions as s', 's.Id', '=', 'r.ClassSessionId')
                ->where('s.StartsAt', '>', Time::stamp())->where('r.Status', 'Booked')->where('s.Status', '!=', 'Cancelled')->count(),
        ]);
    }
}
