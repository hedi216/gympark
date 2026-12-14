<?php

namespace App\Services;

use App\Support\ApiException;
use App\Support\Db;
use App\Support\Guid;
use App\Support\Time;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB as Sql;

class SpinningService
{
    public function __construct(private BookingService $bookings) {}

    /* ---------- locks: always room first, then member ---------- */

    private function lockRoom(): object
    {
        return Sql::table('SpinPolicies')->where('Id', 1)->lockForUpdate()->first();
    }

    private function lockMember(string $memberId): void
    {
        // A real parent row exists even before the first counter/reservation; no upsert race.
        if (Sql::table('Members')->where('Id', $memberId)->lockForUpdate()->first() === null) {
            throw new ApiException(404, 'Adhérent introuvable.');
        }
    }

    private function counter(string $memberId): object
    {
        return Sql::table('SpinMemberCounters')->where('MemberId', $memberId)->first()
            ?? (object) ['MemberId' => $memberId, 'TotalAbsences' => 0, 'SanctionAbsences' => 0, 'SanctionEpoch' => 0];
    }

    private function saveCounter(object $counter): void
    {
        Sql::table('SpinMemberCounters')->updateOrInsert(['MemberId' => $counter->MemberId], [
            'TotalAbsences' => $counter->TotalAbsences, 'SanctionAbsences' => $counter->SanctionAbsences, 'SanctionEpoch' => $counter->SanctionEpoch,
        ]);
    }

    private function audit(string $action, string $actor, ?string $member = null, ?string $reservation = null, string $details = ''): void
    {
        $type = $reservation !== null ? 'Reservation' : ($member !== null ? 'Member' : (str_contains($action, 'Policy') ? 'Policy' : (str_contains($action, 'Layout') ? 'Layout' : 'Session')));
        Audit::write($actor, $action, $type, $reservation ?? $member ?? substr(explode(';', $details)[0], 0, 255), $member, $reservation, $details);
    }

    /* ---------- policy ---------- */

    private function currentPolicy(): object
    {
        return Sql::table('SpinPolicies')->where('Id', 1)->first();
    }

    public function policy(): array
    {
        $p = $this->currentPolicy();

        return [
            'id' => (int) $p->Id, 'currentLayoutId' => $p->CurrentLayoutId, 'sanctionsEnabled' => (bool) $p->SanctionsEnabled,
            'sanctionThreshold' => (int) $p->SanctionThreshold, 'cancellationEnabled' => (bool) $p->CancellationEnabled,
            'cancellationDeadlineHours' => (int) $p->CancellationDeadlineHours,
        ];
    }

    public function setPolicy(array $input, string $actor): array
    {
        if ($input['cancellationDeadlineHours'] < 0 || $input['sanctionThreshold'] < 1) {
            throw new ApiException(400, 'Le délai doit être un entier positif ou nul.');
        }
        Db::transaction(function () use ($input, $actor) {
            $this->lockRoom();
            $old = $this->policy();
            Sql::table('SpinPolicies')->where('Id', 1)->update([
                'CancellationEnabled' => $input['cancellationEnabled'], 'CancellationDeadlineHours' => $input['cancellationDeadlineHours'],
                'SanctionsEnabled' => $input['sanctionsEnabled'], 'SanctionThreshold' => $input['sanctionThreshold'],
            ]);
            $values = fn (array $p) => ['CancellationEnabled' => (bool) $p['cancellationEnabled'], 'CancellationDeadlineHours' => (int) $p['cancellationDeadlineHours'],
                'SanctionsEnabled' => (bool) $p['sanctionsEnabled'], 'SanctionThreshold' => (int) $p['sanctionThreshold']];
            $this->audit('PolicyChanged', $actor, details: Audit::json(['before' => $values($old), 'after' => $values($input)]));
        });

        return $this->policy();
    }

    /* ---------- room layouts ---------- */

    private static function positions(iterable $bikes): array
    {
        $list = [];
        foreach ($bikes as $b) {
            $list[] = ['bikeId' => $b->BikeId, 'number' => (int) $b->Number, 'row' => (int) $b->Row, 'column' => (int) $b->Column, 'state' => 'available'];
        }

        return $list;
    }

    private function layoutBikes(string $layoutId)
    {
        return Sql::table('SpinLayoutBikes')->where('LayoutId', $layoutId)->orderBy('Row')->orderBy('Column')->get();
    }

    private static function layoutDto(string $id, iterable $bikes): array
    {
        return ['id' => $id, 'coach' => ['label' => 'COACH', 'reservable' => false], 'bikes' => self::positions($bikes)];
    }

    public function layouts(): array
    {
        $current = $this->currentPolicy()->CurrentLayoutId;
        $layouts = Sql::table('SpinLayouts')->orderByDesc('CreatedAt')->get()->sortBy(fn ($l) => $l->Id === $current ? 0 : 1, SORT_REGULAR)->values();
        $bikes = Sql::table('SpinLayoutBikes')->orderBy('Row')->orderBy('Column')->get()->groupBy('LayoutId');

        return $layouts->map(fn ($l) => self::layoutDto($l->Id, $bikes->get($l->Id, [])))->all();
    }

    public function createLayout(array $input, string $actor): array
    {
        $bikes = $input['bikes'];
        $positions = array_unique(array_map(fn ($b) => $b['row'].':'.$b['column'], $bikes));
        if ($bikes === [] || array_filter($bikes, fn ($b) => $b['row'] < 0 || $b['column'] < 0) !== [] || count($positions) !== count($bikes)) {
            throw new ApiException(400, 'Le plan doit contenir des positions distinctes et positives ou nulles.');
        }

        return Db::transaction(function () use ($input, $bikes, $actor) {
            $policy = $this->lockRoom();
            if ($input['baseLayoutId'] !== null && $policy->CurrentLayoutId !== $input['baseLayoutId']) {
                throw new ApiException(409, 'Le plan a changé. Rechargez avant d’enregistrer.');
            }
            $ids = array_values(array_filter(array_column($bikes, 'bikeId')));
            if (count(array_unique($ids)) !== count($ids) || Sql::table('SpinBikes')->whereIn('Id', $ids)->count() !== count($ids)) {
                throw new ApiException(400, 'Identifiant de vélo inconnu ou utilisé plusieurs fois.');
            }
            $reserved = Sql::table('SpinReservations as r')->join('SpinSessions as s', 's.Id', '=', 'r.SessionId')
                ->where('r.Status', 'Confirmed')->where('s.StartsAt', '>', Time::stamp())->whereNotIn('r.BikeId', $ids)->exists();
            if ($reserved) {
                throw new ApiException(409, 'Un vélo retiré possède des réservations futures. Conservez-le dans le nouveau plan.');
            }
            $layout = Db::insert('SpinLayouts', ['CreatedByUserId' => $actor]);
            usort($bikes, fn ($a, $b) => [$a['row'], $a['column']] <=> [$b['row'], $b['column']]);
            $number = 0;
            foreach ($bikes as $item) {
                $bikeId = $item['bikeId'] ?? Db::insert('SpinBikes', [])->Id;
                Sql::table('SpinLayoutBikes')->insert(['LayoutId' => $layout->Id, 'BikeId' => $bikeId, 'Row' => $item['row'], 'Column' => $item['column'], 'Number' => ++$number]);
            }
            Sql::table('SpinPolicies')->where('Id', 1)->update(['CurrentLayoutId' => $layout->Id]);
            $this->audit('LayoutCreated', $actor, details: $layout->Id);

            return self::layoutDto($layout->Id, $this->layoutBikes($layout->Id));
        });
    }

    /* ---------- sessions ---------- */

    private static function sessionDto(object $s): array
    {
        return [
            'id' => $s->Id, 'startsAt' => Time::iso($s->StartsAt), 'endsAt' => Time::iso($s->EndsAt), 'layoutId' => $s->LayoutId,
            'totalPlaces' => (int) $s->Total, 'availablePlaces' => $s->Total - $s->Booked, 'cancelled' => (bool) $s->Cancelled,
        ];
    }

    private function sessionQuery()
    {
        return Sql::table('SpinSessions as s')->select('s.*')
            ->selectSub(fn ($q) => $q->from('SpinLayoutBikes as b')->whereColumn('b.LayoutId', 's.LayoutId')->selectRaw('count(*)'), 'Total')
            ->selectSub(fn ($q) => $q->from('SpinReservations as r')->whereColumn('r.SessionId', 's.Id')->where('r.Status', '!=', 'Cancelled')->selectRaw('count(*)'), 'Booked')
            ->orderBy('s.StartsAt');
    }

    public function sessions(): array
    {
        return $this->sessionQuery()->where('s.StartsAt', '>', Time::stamp())->where('s.Cancelled', false)->get()
            ->map(fn ($s) => self::sessionDto($s))->all();
    }

    public function manageSessions(?string $from, ?string $to): array
    {
        $today = Time::now()->format('Y-m-d');
        $start = $from ?? Time::addDays($today, -30);
        $end = $to ?? Time::day($today)->addYearNoOverflow()->format('Y-m-d');

        return $this->sessionQuery()->where('s.StartsAt', '>=', "$start 00:00:00")->where('s.StartsAt', '<=', "$end 23:59:59.999999")->get()
            ->map(fn ($s) => self::sessionDto($s))->all();
    }

    public function session(string $id, ?string $memberId): array
    {
        $session = Sql::table('SpinSessions')->where('Id', $id)->first() ?? throw new ApiException(404, 'Séance introuvable.');
        $bookings = Sql::table('SpinReservations')->where('SessionId', $id)->where('Status', '!=', 'Cancelled')->get(['BikeId', 'MemberId']);
        $taken = $bookings->pluck('MemberId', 'BikeId');
        $bikes = array_map(function ($bike) use ($taken, $memberId) {
            if ($taken->has($bike['bikeId'])) {
                $bike['state'] = $taken[$bike['bikeId']] === $memberId ? 'mine' : 'occupied';
            }

            return $bike;
        }, self::positions($this->layoutBikes($session->LayoutId)));

        return [
            'id' => $session->Id, 'startsAt' => Time::iso($session->StartsAt), 'endsAt' => Time::iso($session->EndsAt), 'layoutId' => $session->LayoutId,
            'totalPlaces' => count($bikes), 'availablePlaces' => count($bikes) - $bookings->count(),
            'coach' => ['label' => 'COACH', 'reservable' => false], 'bikes' => $bikes,
        ];
    }

    private function overlaps(CarbonImmutable $start, CarbonImmutable $end, ?string $except = null): bool
    {
        return Sql::table('SpinSessions')->where('Cancelled', false)->when($except, fn ($q) => $q->where('Id', '!=', $except))
            ->where('StartsAt', '<', Time::db($end))->where('EndsAt', '>', Time::db($start))->exists();
    }

    private function insertSession(string $layoutId, CarbonImmutable $start, CarbonImmutable $end, string $actor): string
    {
        return Db::insert('SpinSessions', ['LayoutId' => $layoutId, 'StartsAt' => Time::db($start), 'EndsAt' => Time::db($end), 'CreatedByUserId' => $actor, 'Cancelled' => false])->Id;
    }

    public function createSession(array $input, string $actor): array
    {
        $start = $input['startsAt'];
        $end = $input['endsAt'];
        if ($start <= Time::now() || $end <= $start) {
            throw new ApiException(400, 'Choisissez une séance future et une heure de fin après le début.');
        }

        return Db::transaction(function () use ($input, $start, $end, $actor) {
            // Serialize scheduling to reject physical bike overlaps even for concurrent requests.
            $this->lockRoom();
            $places = $this->layoutBikes($input['layoutId'])->count();
            if ($places === 0) {
                throw new ApiException(404, 'Plan de salle introuvable ou vide.');
            }
            if ($this->overlaps($start, $end)) {
                throw new ApiException(409, 'Ces vélos sont déjà affectés à une séance sur ce créneau.');
            }
            $id = $this->insertSession($input['layoutId'], $start, $end, $actor);
            $this->audit('SessionCreated', $actor, details: $id);

            return ['id' => $id, 'startsAt' => Time::iso($start), 'endsAt' => Time::iso($end), 'layoutId' => $input['layoutId'], 'totalPlaces' => $places, 'availablePlaces' => $places, 'cancelled' => false];
        });
    }

    /** @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}> */
    private function occurrences(array $input): array
    {
        $first = $input['startDate'];
        $last = $input['endDate'];
        $weekdays = $input['weekdays'];
        if ($last < $first || $input['endTime'] <= $input['startTime'] || $weekdays === [] || array_filter($weekdays, fn ($d) => $d < 0 || $d > 6) !== []) {
            throw new ApiException(400, 'Dates, horaires ou jours de la semaine invalides.');
        }
        $list = [];
        for ($date = $first; $date <= $last; $date = Time::addDays($date, 1)) {
            if (in_array(Time::weekday($date), $weekdays, true)) {
                $start = Time::toUtc($date, $input['startTime']);
                if ($start <= Time::now()) {
                    throw new ApiException(400, 'Toutes les séances doivent être futures.');
                }
                $list[] = [$start, Time::toUtc($date, $input['endTime'])];
            }
            // Protects the shared hosting from unbounded requests (more than ten years of daily sessions).
            if (count($list) > 3700) {
                throw new ApiException(400, 'Dates, horaires ou jours de la semaine invalides.');
            }
        }
        if ($list === []) {
            throw new ApiException(400, 'Aucune séance ne correspond aux jours sélectionnés.');
        }

        return $list;
    }

    private function checkSchedule(string $layoutId, array $dates, ?string $except = null): void
    {
        if (! Sql::table('SpinLayoutBikes')->where('LayoutId', $layoutId)->exists()) {
            throw new ApiException(400, 'Enregistrez d’abord un plan de salle.');
        }
        $min = min(array_column($dates, 0));
        $max = max(array_column($dates, 1));
        $sessions = Sql::table('SpinSessions')->where('Cancelled', false)->when($except, fn ($q) => $q->where('Id', '!=', $except))
            ->where('StartsAt', '<', Time::db($max))->where('EndsAt', '>', Time::db($min))->get(['StartsAt', 'EndsAt'])
            ->map(fn ($s) => [Time::parse($s->StartsAt), Time::parse($s->EndsAt)])->all();
        foreach ($dates as [$start, $end]) {
            foreach ($sessions as [$busyFrom, $busyTo]) {
                if ($busyFrom < $end && $busyTo > $start) {
                    throw new ApiException(409, 'Une séance occupe déjà la salle sur un créneau demandé. Aucune séance n’a été créée.');
                }
            }
        }
    }

    public function previewSchedule(array $input): array
    {
        $dates = $this->occurrences($input);
        $this->checkSchedule($input['layoutId'], $dates);

        return ['count' => count($dates), 'capacity' => Sql::table('SpinLayoutBikes')->where('LayoutId', $input['layoutId'])->count()];
    }

    public function schedule(array $input, string $actor): array
    {
        $dates = $this->occurrences($input);

        return Db::transaction(function () use ($input, $dates, $actor) {
            $this->lockRoom();
            $this->checkSchedule($input['layoutId'], $dates);
            foreach ($dates as [$start, $end]) {
                $id = $this->insertSession($input['layoutId'], $start, $end, $actor);
                $this->audit('SessionCreated', $actor, details: "$id; ".$this->roundTrip($start).'–'.$this->roundTrip($end));
            }

            return ['count' => count($dates)];
        });
    }

    private function roundTrip(CarbonImmutable $instant): string
    {
        return $instant->utc()->format('Y-m-d\TH:i:s.u0\Z');
    }

    private function find(string $id): object
    {
        return Sql::table('SpinSessions')->where('Id', $id)->first() ?? throw new ApiException(404, 'Séance introuvable.');
    }

    public function editSession(string $id, array $input, string $actor): void
    {
        Db::transaction(function () use ($id, $input, $actor) {
            $this->lockRoom();
            $session = $this->find($id);
            $start = $input['startsAt'];
            $end = $input['endsAt'];
            if ($session->Cancelled || Time::parse($session->StartsAt) <= Time::now() || $start <= Time::now() || $end <= $start) {
                throw new ApiException(409, 'Seule une séance future, non annulée, peut être modifiée.');
            }
            if ($input['layoutId'] !== $session->LayoutId) {
                throw new ApiException(409, 'Le plan d’une séance reste figé pour protéger les vélos réservés.');
            }
            $this->checkSchedule($session->LayoutId, [[$start, $end]], $id);
            $this->audit('SessionUpdated', $actor, details: "$id; ".$this->roundTrip(Time::parse($session->StartsAt)).'–'.$this->roundTrip(Time::parse($session->EndsAt)).' → '.$this->roundTrip($start).'–'.$this->roundTrip($end));
            Sql::table('SpinSessions')->where('Id', $id)->update(['StartsAt' => Time::db($start), 'EndsAt' => Time::db($end), 'UpdatedAt' => Time::stamp()]);
        });
    }

    public function cancelSession(string $id, string $actor): void
    {
        Db::transaction(function () use ($id, $actor) {
            $this->lockRoom();
            $session = $this->find($id);
            if ($session->Cancelled) {
                return;
            }
            if (Time::parse($session->EndsAt) <= Time::now()) {
                throw new ApiException(409, 'Une séance terminée ne peut plus être annulée; utilisez la correction des présences.');
            }
            Sql::table('SpinSessions')->where('Id', $id)->update(['Cancelled' => true, 'UpdatedAt' => Time::stamp()]);
            Sql::table('SpinReservations')->where('SessionId', $id)->where('Status', 'Confirmed')
                ->update(['Status' => 'Cancelled', 'CancelledAt' => Time::stamp(), 'UpdatedAt' => Time::stamp()]);
            $this->audit('SessionCancelled', $actor, details: $id);
        });
    }

    /* ---------- reservations ---------- */

    private function reservationQuery()
    {
        return Sql::table('SpinReservations as r')->join('SpinSessions as s', 's.Id', '=', 'r.SessionId')
            ->select('r.*', 's.StartsAt', 's.EndsAt', 's.Cancelled as SessionCancelled');
    }

    private function cancellationReason(object $r, object $policy): ?string
    {
        if ($r->SessionCancelled) {
            return 'Cette séance a été annulée par le club.';
        }
        if ($r->Status !== 'Confirmed') {
            return 'Cette réservation n’est plus annulable.';
        }
        $start = Time::parse($r->StartsAt);
        if (Time::now() > $start) {
            return 'Cette séance a déjà commencé.';
        }
        if (! $policy->CancellationEnabled) {
            return 'Les annulations sont désactivées par le club.';
        }
        if (($start->getPreciseTimestamp(6) - Time::now()->getPreciseTimestamp(6)) / 3.6e9 < $policy->CancellationDeadlineHours) {
            return "Annulation possible au plus tard $policy->CancellationDeadlineHours h avant la séance.";
        }

        return null;
    }

    private function dto(object $r, object $policy): array
    {
        $reason = $this->cancellationReason($r, $policy);

        return [
            'id' => $r->Id, 'sessionId' => $r->SessionId, 'bikeId' => $r->BikeId, 'bikeNumber' => (int) $r->BikeNumber,
            'startsAt' => Time::iso($r->StartsAt), 'endsAt' => Time::iso($r->EndsAt), 'status' => $r->Status,
            'canCancel' => $reason === null, 'cancellationReason' => $reason,
        ];
    }

    public function mine(string $memberId): array
    {
        $policy = $this->currentPolicy();

        return $this->reservationQuery()->where('r.MemberId', $memberId)->orderBy('s.StartsAt')->orderBy('r.CreatedAt')->get()
            ->map(fn ($r) => $this->dto($r, $policy))->all();
    }

    public function dashboard(string $memberId): array
    {
        $counter = $this->counter($memberId);
        $now = Time::now();
        $future = array_values(array_filter($this->mine($memberId), fn ($r) => $r['status'] === 'Confirmed' && CarbonImmutable::parse($r['startsAt']) > $now));
        $policy = $this->currentPolicy();

        return [
            'totalAbsences' => (int) $counter->TotalAbsences, 'sanctionAbsences' => (int) $counter->SanctionAbsences,
            'bookingAllowed' => ! $policy->SanctionsEnabled || $counter->SanctionAbsences < $policy->SanctionThreshold,
            'upcomingCount' => count($future), 'nextReservation' => $future[0] ?? null,
            'sanctionsEnabled' => (bool) $policy->SanctionsEnabled, 'sanctionThreshold' => (int) $policy->SanctionThreshold,
        ];
    }

    public function book(string $sessionId, string $bikeId, string $memberId, ?string $actor = null): array
    {
        return Db::transaction(function () use ($sessionId, $bikeId, $memberId, $actor) {
            $policy = $this->lockRoom();
            $this->lockMember($memberId);
            $this->bookings->checkEligibility($memberId);
            $counter = $this->counter($memberId);
            if ($policy->SanctionsEnabled && $counter->SanctionAbsences >= $policy->SanctionThreshold) {
                throw new ApiException(403, 'Réservation bloquée par la politique de sanction. Contactez l’équipe pour une réinitialisation.', 'spinning_blocked');
            }
            $session = Sql::table('SpinSessions')->where('Id', $sessionId)->lockForUpdate()->first();
            if ($session === null || $session->Cancelled || Time::parse($session->StartsAt) <= Time::now()) {
                throw new ApiException(409, 'Cette séance est passée ou indisponible.');
            }
            $position = Sql::table('SpinLayoutBikes')->where('LayoutId', $session->LayoutId)->where('BikeId', $bikeId)->first()
                ?? throw new ApiException(409, 'Ce vélo n’est pas réservable dans cette salle.');
            if (Sql::table('SpinReservations')->where('SessionId', $sessionId)->where('Status', '!=', 'Cancelled')
                ->where(fn ($q) => $q->where('MemberId', $memberId)->orWhere('BikeId', $bikeId))->exists()) {
                throw new ApiException(409, 'Ce vélo vient d’être réservé, ou vous avez déjà réservé cette séance. Le plan a été actualisé.', 'bike_unavailable');
            }
            $reservation = Db::insert('SpinReservations', [
                'SessionId' => $sessionId, 'LayoutId' => $session->LayoutId, 'BikeId' => $bikeId, 'BikeNumber' => $position->Number,
                'MemberId' => $memberId, 'Status' => 'Confirmed',
            ]);
            if ($actor !== null) {
                $this->audit('StaffReservationCreated', $actor, $memberId, $reservation->Id, "Session: $sessionId; Bike: $bikeId");
            }

            return $this->dto($this->reservationQuery()->where('r.Id', $reservation->Id)->first(), $policy);
        });
    }

    public function cancel(string $id, string $memberId): void
    {
        Db::transaction(function () use ($id, $memberId) {
            $policy = $this->lockRoom();
            $this->lockMember($memberId);
            $booking = $this->reservationQuery()->where('r.Id', $id)->where('r.MemberId', $memberId)->first()
                ?? throw new ApiException(404, 'Réservation introuvable.');
            $reason = $this->cancellationReason($booking, $policy);
            if ($reason !== null) {
                throw new ApiException(409, $reason);
            }
            Sql::table('SpinReservations')->where('Id', $id)->update(['Status' => 'Cancelled', 'CancelledAt' => Time::stamp(), 'UpdatedAt' => Time::stamp()]);
        });
    }

    /* ---------- attendance and sanctions ---------- */

    public function attendance(string $id, string $status, string $actor): void
    {
        Db::transaction(function () use ($id, $status, $actor) {
            $this->lockRoom();
            $this->applyAttendance($id, $status, $actor);
        });
    }

    private function applyAttendance(string $id, ?string $status, string $actor): void
    {
        if (! in_array($status, ['Present', 'Absent'], true)) {
            throw new ApiException(400, 'Statut de présence invalide.');
        }
        $memberId = Sql::table('SpinReservations')->where('Id', $id)->value('MemberId') ?? throw new ApiException(404, 'Réservation introuvable.');
        $this->lockMember($memberId);
        $booking = $this->reservationQuery()->where('r.Id', $id)->first();
        if ($booking->Status === $status) {
            return;
        }
        if ($booking->Status === 'Cancelled' || $booking->SessionCancelled) {
            throw new ApiException(409, 'Cette réservation est annulée.');
        }
        if (Time::parse($booking->EndsAt) > Time::now()) {
            throw new ApiException(409, 'La séance doit être terminée avant de déclarer la présence.');
        }
        $old = $booking->Status;
        $counter = $this->counter($memberId);
        $epoch = $booking->AbsenceEpoch;
        if ($old === 'Absent') {
            $counter->TotalAbsences = max(0, $counter->TotalAbsences - 1);
            if ($epoch !== null && (int) $epoch === (int) $counter->SanctionEpoch) {
                $counter->SanctionAbsences = max(0, $counter->SanctionAbsences - 1);
            }
            $epoch = null;
        }
        if ($status === 'Absent') {
            $counter->TotalAbsences++;
            $counter->SanctionAbsences++;
            $epoch = $counter->SanctionEpoch;
        }
        $this->saveCounter($counter);
        Sql::table('SpinReservations')->where('Id', $id)->update([
            'Status' => $status, 'AbsenceEpoch' => $epoch, 'AttendanceAt' => Time::stamp(), 'AttendanceByUserId' => $actor, 'UpdatedAt' => Time::stamp(),
        ]);
        $this->audit($old === 'Confirmed' ? $status : 'AttendanceCorrected', $actor, $memberId, $id, "$old → $status");
    }

    public function attendanceBatch(string $sessionId, array $entries, string $actor): void
    {
        $ids = array_column($entries, 'reservationId');
        if (count(array_unique($ids)) !== count($ids)) {
            throw new ApiException(400, 'Réservation en double.');
        }
        Db::transaction(function () use ($sessionId, $entries, $ids, $actor) {
            $this->lockRoom();
            if (Sql::table('SpinReservations')->where('SessionId', $sessionId)->whereIn('Id', $ids)->count() !== count($ids)) {
                throw new ApiException(400, 'Réservation hors de cette séance.');
            }
            usort($entries, fn ($a, $b) => $a['reservationId'] <=> $b['reservationId']);
            foreach ($entries as $item) {
                $this->applyAttendance($item['reservationId'], $item['status'], $actor);
            }
        });
    }

    public function reset(string $memberId, string $actor): void
    {
        Db::transaction(function () use ($memberId, $actor) {
            $this->lockRoom();
            $this->lockMember($memberId);
            $counter = $this->counter($memberId);
            $this->audit('SanctionReset', $actor, $memberId, details: "Previous sanction count: $counter->SanctionAbsences");
            $counter->SanctionAbsences = 0;
            $counter->SanctionEpoch++;
            $this->saveCounter($counter);
        });
    }

    /* ---------- staff views ---------- */

    public function participants(string $sessionId): array
    {
        $policy = $this->currentPolicy();

        return $this->reservationQuery()->join('Members as m', 'm.Id', '=', 'r.MemberId')->addSelect('m.FirstName', 'm.LastName')
            ->where('r.SessionId', $sessionId)->orderBy('r.BikeNumber')->get()
            ->map(fn ($r) => ['memberId' => $r->MemberId, 'firstName' => $r->FirstName, 'lastName' => $r->LastName, 'reservation' => $this->dto($r, $policy)])->all();
    }

    private static function auditDto(object $a): array
    {
        return [
            'entityType' => $a->EntityType, 'entityId' => $a->EntityId, 'action' => $a->Action, 'actorUserId' => $a->ActorUserId,
            'memberId' => $a->MemberId, 'reservationId' => $a->ReservationId, 'details' => $a->Details, 'id' => $a->Id,
            'createdAt' => Time::iso($a->CreatedAt), 'updatedAt' => Time::iso($a->UpdatedAt),
        ];
    }

    public function auditHistory(string $memberId): array
    {
        return Sql::table('SpinAudits')->where('MemberId', $memberId)->orderByDesc('CreatedAt')->get()->map(fn ($a) => self::auditDto($a))->all();
    }

    public function globalAudit(int $page): array
    {
        $page = max(1, $page);
        $rows = Sql::table('SpinAudits as a')->join('UserAccounts as u', 'u.Id', '=', 'a.ActorUserId')
            ->orderByDesc('a.CreatedAt')->orderBy('a.Id')->offset(($page - 1) * 50)->limit(50)->get(['a.*', 'u.Username']);

        $readable = (new AuditPresenter)->present($rows);

        return [
            'items' => $rows->map(fn ($a) => $readable[$a->Id] + [
                'id' => $a->Id, 'action' => $a->Action, 'entityType' => $a->EntityType, 'entityId' => $a->EntityId, 'memberId' => $a->MemberId,
                'reservationId' => $a->ReservationId, 'details' => $a->Details, 'createdAt' => Time::iso($a->CreatedAt), 'actor' => $a->Username,
            ])->all(),
            'total' => Sql::table('SpinAudits')->count(), 'page' => $page, 'pageSize' => 50,
        ];
    }

    public function overview(): array
    {
        $policy = $this->currentPolicy();

        return [
            'activeMembers' => Sql::table('UserAccounts')->where('Role', AccountService::MEMBER)->where('IsActive', true)->count(),
            'inactiveMembers' => Sql::table('UserAccounts')->where('Role', AccountService::MEMBER)->where('IsActive', false)->count(),
            'sanctionedMembers' => $policy->SanctionsEnabled ? Sql::table('SpinMemberCounters')->where('SanctionAbsences', '>=', $policy->SanctionThreshold)->count() : 0,
            'nextSession' => $this->sessions()[0] ?? null,
        ];
    }

    public function memberDetails(string $id): array
    {
        if (! Sql::table('Members')->where('Id', $id)->exists()) {
            throw new ApiException(404, 'Adhérent introuvable.');
        }

        return [
            'overview' => $this->dashboard($id),
            'completedCourses' => Sql::table('SpinReservations')->where('MemberId', $id)->where('Status', 'Present')->count(),
            'reservations' => $this->mine($id),
        ];
    }
}
