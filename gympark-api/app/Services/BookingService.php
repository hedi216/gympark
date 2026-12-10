<?php

namespace App\Services;

use App\Support\ApiException;
use App\Support\Db;
use App\Support\Time;
use Illuminate\Support\Facades\DB as Sql;

class BookingService
{
    public function checkEligibility(string $memberId): void
    {
        $active = Sql::table('UserAccounts as a')->join('Members as m', 'm.Id', '=', 'a.MemberId')
            ->where('a.MemberId', $memberId)->where('a.IsActive', true)->where('m.IsSuspended', false)->exists();
        if (! $active) {
            throw new ApiException(403, 'Ce compte adhérent n’est pas actif.');
        }
        // Explicitly opt in once the club has imported and validated subscription records.
        if (config('gym.require_active_subscription') && ! Sql::table('Subscriptions')->where('MemberId', $memberId)->where('Status', 0)
            ->where('StartDate', '<=', Time::today())->where('EndDate', '>=', Time::today())->exists()) {
            throw new ApiException(403, 'Un abonnement actif est nécessaire pour réserver.', 'membership_required');
        }
    }

    /** @return array<int, array> reservations with their session, newest session first */
    public function list(?string $sessionId, ?string $memberId, bool $staff, ?string $reservationId = null): array
    {
        $rows = Sql::table('ClassReservations as r')
            ->join('ClassSessions as s', 's.Id', '=', 'r.ClassSessionId')
            ->join('Courses as c', 'c.Id', '=', 's.CourseId')
            ->join('Members as m', 'm.Id', '=', 'r.MemberId')
            ->when($sessionId !== null, fn ($q) => $q->where('r.ClassSessionId', $sessionId))
            ->when($memberId !== null, fn ($q) => $q->where('r.MemberId', $memberId))
            ->when($reservationId !== null, fn ($q) => $q->where('r.Id', $reservationId))
            ->orderByDesc('s.StartsAt')
            ->select('s.*', 'c.Name as CourseName', 'c.Category', 'c.CoachName', 'c.WomenOnly', 'c.ReservationRequired',
                'r.Id as ReservationId', 'r.MemberId', 'r.Status as ReservationStatus', 'r.CreatedAt as ReservedAt', 'r.CancelledAt as ReservationCancelledAt',
                'm.FirstName', 'm.LastName', 'm.Email', 'm.MemberNumber')
            ->get();

        return $rows->map(fn ($r) => [
            'id' => $r->ReservationId, 'memberId' => $r->MemberId,
            'memberName' => $staff ? \App\Support\Str::trim("$r->FirstName $r->LastName") : null,
            'email' => $staff ? $r->Email : null, 'memberNumber' => $staff ? $r->MemberNumber : null,
            'status' => $r->ReservationStatus, 'createdAt' => Time::iso($r->ReservedAt), 'cancelledAt' => Time::iso($r->ReservationCancelledAt),
            'session' => CourseService::sessionDto($r, $staff),
        ])->all();
    }

    public function book(string $sessionId, string $memberId, string $actor, bool $staff): array
    {
        $id = Db::transaction(function () use ($sessionId, $memberId, $actor, $staff) {
            // Row lock first: simultaneous writers wait here and recheck capacity afterwards.
            $session = Sql::table('ClassSessions')->where('Id', $sessionId)->lockForUpdate()->first();
            $available = $session !== null && $session->Status === 'Scheduled' && Time::parse($session->StartsAt) > Time::now()
                && $session->BookedCount < $session->Capacity
                && Sql::table('Courses')->where('Id', $session->CourseId)->where('Active', true)
                    ->when(! $staff, fn ($q) => $q->where('PubliclyVisible', true))->exists();
            if (! $available) {
                throw new ApiException(409, 'Séance complète, annulée, passée ou indisponible.', 'session_unavailable');
            }
            Sql::table('ClassSessions')->where('Id', $sessionId)->increment('BookedCount');
            $this->checkEligibility($memberId);
            $reservation = Sql::table('ClassReservations')->where('ClassSessionId', $sessionId)->where('MemberId', $memberId)->first();
            if ($reservation?->Status === 'Booked') {
                throw new ApiException(409, 'Vous avez déjà réservé cette séance.', 'duplicate_booking');
            }
            if ($reservation === null) {
                return Db::insert('ClassReservations', ['ClassSessionId' => $sessionId, 'MemberId' => $memberId, 'Status' => 'Booked', 'CreatedByUserId' => $actor])->Id;
            }
            Sql::table('ClassReservations')->where('Id', $reservation->Id)
                ->update(['Status' => 'Booked', 'CancelledAt' => null, 'UpdatedAt' => Time::stamp(), 'UpdatedByUserId' => $actor]);

            return $reservation->Id;
        });

        return $this->list(null, null, $staff, $id)[0];
    }

    public function cancel(string $sessionId, string $memberId, string $actor): void
    {
        Db::transaction(function () use ($sessionId, $memberId, $actor) {
            // Lock order is always session then reservation, including when staff cancels.
            if (Sql::table('ClassSessions')->where('Id', $sessionId)->where('StartsAt', '>', Time::stamp())->lockForUpdate()->first() === null) {
                throw new ApiException(409, 'Cette séance est passée ou introuvable.');
            }
            $changed = Sql::table('ClassReservations')->where('ClassSessionId', $sessionId)->where('MemberId', $memberId)->where('Status', 'Booked')
                ->update(['Status' => 'Cancelled', 'CancelledAt' => Time::stamp(), 'UpdatedAt' => Time::stamp(), 'UpdatedByUserId' => $actor]);
            if ($changed === 0) {
                throw new ApiException(404, 'Réservation active introuvable.');
            }
            Sql::table('ClassSessions')->where('Id', $sessionId)->decrement('BookedCount');
        });
    }
}
