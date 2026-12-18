<?php

namespace App\Services;

use App\Support\ApiException;
use App\Support\Db;
use App\Support\Time;
use Illuminate\Support\Facades\DB as Sql;

class CourseService
{
    public static function courseDto(object $c, bool $staff = false): array
    {
        return [
            'id' => $c->Id, 'name' => $c->Name, 'description' => $c->Description, 'category' => $c->Category, 'coachName' => $c->CoachName,
            'defaultDurationMinutes' => (int) $c->DefaultDurationMinutes, 'defaultCapacity' => (int) $c->DefaultCapacity,
            'reservationRequired' => (bool) $c->ReservationRequired, 'womenOnly' => (bool) $c->WomenOnly, 'active' => (bool) $c->Active,
            'publiclyVisible' => (bool) $c->PubliclyVisible, 'imageUrl' => $c->ImageUrl, 'notes' => $staff ? $c->Notes : null,
        ];
    }

    /** Sessions joined with their course. */
    public static function sessions()
    {
        return Sql::table('ClassSessions as s')->join('Courses as c', 'c.Id', '=', 's.CourseId')
            ->select('s.*', 'c.Name as CourseName', 'c.Category', 'c.CoachName', 'c.WomenOnly', 'c.ReservationRequired');
    }

    public static function sessionDto(object $s, bool $staff = false): array
    {
        return [
            'id' => $s->Id, 'courseId' => $s->CourseId, 'seriesId' => $s->SeriesId, 'courseName' => $s->CourseName, 'category' => $s->Category,
            'startsAt' => Time::iso($s->StartsAt), 'endsAt' => Time::iso($s->EndsAt), 'capacity' => (int) $s->Capacity,
            'bookedCount' => (int) $s->BookedCount, 'remainingPlaces' => max(0, $s->Capacity - $s->BookedCount), 'status' => $s->Status,
            'coach' => $s->CoachOverride ?? $s->CoachName, 'womenOnly' => (bool) $s->WomenOnly, 'reservationRequired' => (bool) $s->ReservationRequired,
            'isOverride' => (bool) $s->IsOverride, 'notes' => $staff ? $s->NotesOverride : null,
        ];
    }

    public function courses(bool $staff): array
    {
        return Sql::table('Courses')->when(! $staff, fn ($q) => $q->where('Active', true)->where('PubliclyVisible', true))
            ->orderBy('Name')->get()->map(fn ($c) => self::courseDto($c, $staff))->all();
    }

    public function saveCourse(array $input, string $actor, ?string $id = null): array
    {
        if (\App\Support\Str::blank($input['Name'])) {
            throw new ApiException(400, 'Le nom du cours est obligatoire.');
        }
        $image = $input['ImageUrl'];
        if (! \App\Support\Str::blank($image) && ! preg_match('#^https://[^/\s?\#]+#i', $image)) {
            throw new ApiException(400, 'L’image doit utiliser une URL HTTPS.');
        }
        $columns = ['Name' => \App\Support\Str::trim($input['Name']), 'UpdatedByUserId' => $actor, 'UpdatedAt' => Time::stamp()] + $input;
        if ($id === null) {
            $id = Db::insert('Courses', ['CreatedByUserId' => $actor] + $columns)->Id;
        } elseif (Sql::table('Courses')->where('Id', $id)->update($columns) === 0) {
            throw new ApiException(404, 'Cours introuvable.');
        }

        return self::courseDto(Sql::table('Courses')->where('Id', $id)->first(), true);
    }

    public function series(): array
    {
        return Sql::table('ClassSeries as s')->join('Courses as c', 'c.Id', '=', 's.CourseId')
            ->orderByDesc('s.CreatedAt')->select('s.*', 'c.Name as CourseName')->get()->map(fn ($s) => [
                'id' => $s->Id, 'courseId' => $s->CourseId, 'courseName' => $s->CourseName, 'startDate' => $s->StartDate, 'endDate' => $s->EndDate,
                'recurrence' => $s->Recurrence, 'weekdays' => $s->Weekdays, 'startTime' => Time::clock($s->StartTime),
                'durationMinutes' => (int) $s->DurationMinutes, 'capacity' => (int) $s->Capacity, 'active' => (bool) $s->Active,
            ])->all();
    }

    private function validateSeries(array $input): void
    {
        if (! in_array($input['recurrence'], ['Once', 'Daily', 'Weekly'], true)) {
            throw new ApiException(400, 'Récurrence invalide.');
        }
        $start = $input['startDate'];
        $end = $input['endDate'];
        if (($end !== null && $end < $start) || $start < '2020-01-01' || $start > '2100-12-31' || ($end !== null && $end > '2100-12-31')) {
            throw new ApiException(400, 'Dates de série invalides.');
        }
        if ($input['recurrence'] === 'Weekly' && ($input['weekdays'] === [] || array_filter($input['weekdays'], fn ($d) => $d < 0 || $d > 6) !== [])) {
            throw new ApiException(400, 'Choisissez les jours de la semaine.');
        }
        if ($input['effectiveFrom'] !== null && $input['effectiveFrom'] < Time::today()) {
            throw new ApiException(400, 'Les séances passées ne peuvent pas être modifiées via la série.');
        }
    }

    public function saveSeries(array $input, string $actor, ?string $id = null): array
    {
        $this->validateSeries($input);

        return Db::transaction(function () use ($input, $actor, $id) {
            Db::lock('accounts'); // Same serialization lock as the former implementation.
            if (! Sql::table('Courses')->where('Id', $input['courseId'])->exists()) {
                throw new ApiException(404, 'Cours introuvable.');
            }
            $existing = null;
            if ($id !== null) {
                $existing = Sql::table('ClassSeries')->where('Id', $id)->first() ?? throw new ApiException(404, 'Série introuvable.');
                if ($existing->CourseId !== $input['courseId']) {
                    throw new ApiException(400, 'Le cours d’une série ne peut pas être remplacé.');
                }
            }
            $weekdays = array_values(array_unique($input['weekdays']));
            sort($weekdays);
            $from = $input['effectiveFrom'] ?? Time::today();
            $columns = [
                'AppliesFrom' => $from, 'StartDate' => $input['startDate'], 'EndDate' => $input['endDate'], 'Recurrence' => $input['recurrence'],
                'Weekdays' => substr(implode(',', $weekdays), 0, 32), 'StartTime' => $input['startTime'], 'DurationMinutes' => $input['durationMinutes'],
                'Capacity' => $input['capacity'], 'Active' => $input['active'], 'UpdatedAt' => Time::stamp(), 'UpdatedByUserId' => $actor,
            ];
            if ($existing === null) {
                $id = Db::insert('ClassSeries', ['CourseId' => $input['courseId'], 'CreatedByUserId' => $actor] + $columns)->Id;
            } else {
                Sql::table('ClassSeries')->where('Id', $id)->update($columns);
            }
            $preserved = $this->materialize(Sql::table('ClassSeries')->where('Id', $id)->first(), $from, $actor);

            return [
                'id' => $id, 'preservedBookedOrOverriddenSessions' => $preserved,
                'message' => $preserved > 0 ? 'Les séances réservées ou modifiées individuellement sont conservées. Modifiez-les une par une si nécessaire.' : 'Planning enregistré.',
            ];
        });
    }

    /** Creates / updates the sessions of a series over the next 84 days. Returns the preserved count. */
    private function materialize(object $series, string $from, string $actor): int
    {
        $horizon = Time::addDays(Time::today(), 84);
        $existing = Sql::table('ClassSessions')->where('SeriesId', $series->Id)->where('OccurrenceDate', '>=', $from)
            ->where('StartsAt', '>', Time::stamp())->orderBy('Id')->lockForUpdate()->get();
        $desired = [];
        if ($series->Active) {
            $weekdays = explode(',', $series->Weekdays);
            $end = $series->EndDate !== null && $series->EndDate < $horizon ? $series->EndDate : $horizon;
            for ($day = max($from, $series->StartDate); $day <= $end; $day = Time::addDays($day, 1)) {
                $matches = $series->Recurrence === 'Daily'
                    || ($series->Recurrence === 'Once' && $day === $series->StartDate)
                    || ($series->Recurrence === 'Weekly' && in_array((string) Time::weekday($day), $weekdays, true));
                if ($matches && Time::toUtc($day, $series->StartTime) > Time::now()) {
                    $desired[$day] = true;
                }
            }
        }
        $preserved = 0;
        foreach ($existing as $s) {
            if ($s->BookedCount > 0 || $s->IsOverride) {
                $preserved++;
                unset($desired[$s->OccurrenceDate]);

                continue;
            }
            if (! isset($desired[$s->OccurrenceDate])) {
                $update = ['Status' => 'Cancelled', 'CancelledAt' => $s->CancelledAt ?? Time::stamp()];
            } else {
                unset($desired[$s->OccurrenceDate]);
                $start = Time::toUtc($s->OccurrenceDate, $series->StartTime);
                $update = ['StartsAt' => Time::db($start), 'EndsAt' => Time::db($start->addMinutes((int) $series->DurationMinutes)), 'Capacity' => $series->Capacity, 'Status' => 'Scheduled', 'CancelledAt' => null];
            }
            Sql::table('ClassSessions')->where('Id', $s->Id)->update($update + ['UpdatedAt' => Time::stamp(), 'UpdatedByUserId' => $actor]);
        }
        // Do not regenerate past/cancelled unique occurrences omitted by the future-only query.
        foreach (Sql::table('ClassSessions')->where('SeriesId', $series->Id)->pluck('OccurrenceDate') as $date) {
            unset($desired[$date]);
        }
        foreach (array_keys($desired) as $day) {
            $start = Time::toUtc($day, $series->StartTime);
            Db::insert('ClassSessions', [
                'CourseId' => $series->CourseId, 'SeriesId' => $series->Id, 'OccurrenceDate' => $day, 'StartsAt' => Time::db($start),
                'EndsAt' => Time::db($start->addMinutes((int) $series->DurationMinutes)), 'Capacity' => $series->Capacity, 'BookedCount' => 0,
                'Status' => 'Scheduled', 'IsOverride' => false, 'CreatedByUserId' => $actor,
            ]);
        }

        return $preserved;
    }

    public function ensureHorizon(): void
    {
        Db::transaction(function () {
            Db::lock('accounts');
            $all = Sql::table('ClassSeries as s')->join('Courses as c', 'c.Id', '=', 's.CourseId')
                ->where('s.Active', true)->where('c.Active', true)->select('s.*')->get();
            foreach ($all as $series) {
                $this->materialize($series, max($series->AppliesFrom, Time::today()), $series->CreatedByUserId);
            }
        });
    }

    public function list(?string $from, ?string $to, bool $staff): array
    {
        $first = $from ?? Time::today();
        $last = $to ?? Time::addDays($first, 7);
        if ($last < $first || Time::day($first)->diffInDays(Time::day($last)) > 93) {
            throw new ApiException(400, 'Choisissez une période de 93 jours maximum.');
        }

        return self::sessions()
            ->where('s.StartsAt', '>=', Time::db(Time::toUtc($first, '00:00:00')))
            ->where('s.StartsAt', '<', Time::db(Time::toUtc(Time::addDays($last, 1), '00:00:00')))
            ->when(! $staff, fn ($q) => $q->where('c.PubliclyVisible', true)->where('c.Active', true))
            ->orderBy('s.StartsAt')->get()->map(fn ($s) => self::sessionDto($s, $staff))->all();
    }

    public function session(string $id, bool $staff): array
    {
        $s = self::sessions()->where('s.Id', $id)
            ->when(! $staff, fn ($q) => $q->where('c.PubliclyVisible', true)->where('c.Active', true))->first()
            ?? throw new ApiException(404, 'Séance introuvable.');

        return self::sessionDto($s, $staff);
    }

    public function editSession(string $id, array $input, string $actor): array
    {
        $start = $input['startsAt'];
        $end = $input['endsAt'];
        if ($start <= Time::now() || $end <= $start || $end->getTimestamp() - $start->getTimestamp() > 4 * 3600) {
            throw new ApiException(400, 'Horaire invalide (séance future, durée maximale de 4 heures).');
        }
        $affected = Sql::table('ClassSessions')->where('Id', $id)->where('StartsAt', '>', Time::stamp())->where('Status', 'Scheduled')
            ->where('BookedCount', '<=', $input['capacity'])->update([
                'StartsAt' => Time::db($start), 'EndsAt' => Time::db($end), 'Capacity' => $input['capacity'], 'CoachOverride' => $input['coachOverride'],
                'NotesOverride' => $input['notesOverride'], 'IsOverride' => true, 'UpdatedAt' => Time::stamp(), 'UpdatedByUserId' => $actor,
            ]);
        if ($affected === 0) {
            throw new ApiException(409, 'Séance absente, passée, annulée ou capacité inférieure au nombre de réservations.');
        }

        return $this->session($id, true);
    }

    public function cancelSession(string $id, string $actor): void
    {
        $count = Sql::table('ClassSessions')->where('Id', $id)->where('StartsAt', '>', Time::stamp())
            ->update(['Status' => 'Cancelled', 'CancelledAt' => Time::stamp(), 'IsOverride' => true, 'UpdatedByUserId' => $actor, 'UpdatedAt' => Time::stamp()]);
        if ($count === 0) {
            throw new ApiException(404, 'Séance future introuvable.');
        }
    }
}
