<?php

namespace App\Http\Controllers;

use App\Support\GymConfig;
use App\Support\Time;
use Illuminate\Support\Facades\DB as Sql;

/** Anonymous read-only endpoints: health, gym profile and membership plans. */
class PublicController extends Controller
{
    public function health()
    {
        return response()->json(['status' => 'ok', 'service' => 'GymPlatform.Api']);
    }

    public function gymProfile()
    {
        return response(GymConfig::raw(), 200, ['Content-Type' => 'application/json; charset=utf-8']);
    }

    private static function plan(object $p): array
    {
        $money = fn ($v) => $v === null ? null : (float) $v;

        return [
            'catalogCode' => $p->CatalogCode, 'accessMode' => $p->AccessMode, 'durationMonths' => $p->DurationMonths, 'sessionLimit' => $p->SessionLimit,
            'accessStartTime' => Time::clock($p->AccessStartTime), 'accessEndTime' => Time::clock($p->AccessEndTime), 'name' => $p->Name,
            'description' => $p->Description, 'durationDays' => (int) $p->DurationDays, 'price' => (float) $p->Price, 'discountPrice' => $money($p->DiscountPrice),
            'pauseDaysAllowed' => (int) $p->PauseDaysAllowed, 'guestPasses' => (int) $p->GuestPasses, 'loyaltyPointsAwarded' => (int) $p->LoyaltyPointsAwarded,
            'recommended' => (bool) $p->Recommended, 'availableOnline' => (bool) $p->AvailableOnline, 'visible' => (bool) $p->Visible,
            'availableFrom' => Time::iso($p->AvailableFrom), 'availableUntil' => Time::iso($p->AvailableUntil),
            'benefits' => json_decode($p->Benefits, true) ?? [], 'id' => $p->Id, 'createdAt' => Time::iso($p->CreatedAt), 'updatedAt' => Time::iso($p->UpdatedAt),
        ];
    }

    public function plans()
    {
        return response()->json(Sql::table('MembershipPlans')->where('Visible', true)->orderBy('DurationDays')->orderBy('CreatedAt')->get()->map(fn ($p) => self::plan($p)));
    }

    public function showPlan(string $id)
    {
        $plan = Sql::table('MembershipPlans')->where('Id', $id)->first();

        return $plan === null ? $this->notFound() : response()->json(self::plan($plan));
    }
}
