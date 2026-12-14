<?php

namespace App\Services;

use App\Support\GymConfig;
use App\Support\Guid;
use App\Support\Time;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB as Sql;

/**
 * Turns stored audit rows into what the team can read: who acted, on whom or what, and what changed.
 * The trail itself keeps identifiers and is never rewritten; names are those of today.
 */
final class AuditPresenter
{
    private const ROLES = ['ADMIN' => 'Administrateur', 'EMPLOYEE' => 'Employé', 'MEMBER' => 'Adhérent'];

    private const STATUSES = ['Confirmed' => 'Confirmée', 'Cancelled' => 'Annulée', 'Present' => 'Présent', 'Absent' => 'Absent'];

    private const FIELDS = ['FirstName' => 'Prénom', 'LastName' => 'Nom', 'Username' => 'Username', 'Email' => 'E-mail', 'Phone' => 'Téléphone'];

    private Collection $accounts;

    private Collection $members;

    private Collection $reservations;

    private Collection $sessions;

    private Collection $layouts;

    /**
     * @param  Collection  $rows  one page of SpinAudits
     * @return array<string, array> per audit id: actorName, actorEmail, actorRole, target, changes
     */
    public function present(Collection $rows): array
    {
        $this->load($rows);

        return $rows->mapWithKeys(function ($row) {
            $actor = $this->accounts->get($row->ActorUserId);

            return [$row->Id => [
                'actorName' => $actor === null ? '' : $this->name($actor),
                'actorEmail' => $actor?->Email ?? '',
                'actorRole' => self::ROLES[$actor?->Role] ?? '',
                'target' => $this->target($row),
                'changes' => $this->changes($row),
            ]];
        })->all();
    }

    private function load(Collection $rows): void
    {
        $ids = fn (Collection $values) => $values->filter(fn ($v) => Guid::valid($v))->unique()->values()->all();
        $this->reservations = Sql::table('SpinReservations')->whereIn('Id', $ids($rows->pluck('ReservationId')))->get()->keyBy('Id');
        $sessionIds = $rows->where('EntityType', 'Session')->pluck('EntityId')->merge($this->reservations->pluck('SessionId'));
        $this->sessions = Sql::table('SpinSessions')->whereIn('Id', $ids($sessionIds))->get()->keyBy('Id');
        $this->layouts = Sql::table('SpinLayoutBikes')->whereIn('LayoutId', $ids($rows->where('EntityType', 'Layout')->pluck('EntityId')))
            ->groupBy('LayoutId')->selectRaw('`LayoutId`, count(*) as `Bikes`')->get()->keyBy('LayoutId');
        $accountIds = $ids($rows->pluck('ActorUserId')->merge($rows->where('EntityType', 'Account')->pluck('EntityId')));
        $memberIds = $ids($rows->pluck('MemberId'));
        $accounts = AuthService::accounts()->where(fn ($q) => $q->whereIn('a.Id', $accountIds)->orWhereIn('a.MemberId', $memberIds))->get();
        $this->accounts = $accounts->keyBy('Id');
        $this->members = $accounts->whereNotNull('MemberId')->keyBy('MemberId');
    }

    /** "Prénom Nom (username)", or the username alone for an account without a name. */
    private function name(object $account): string
    {
        $full = trim("$account->FirstName $account->LastName");

        return $full === '' ? $account->Username : "$full ($account->Username)";
    }

    private function date(string $instant): string
    {
        return Time::parse($instant)->setTimezone(Time::zone())->locale('fr')->isoFormat('dddd D MMMM YYYY [à] HH:mm');
    }

    private function session(?string $id): string
    {
        $session = $this->sessions->get($id);

        return $session === null ? '' : 'Séance du '.$this->date($session->StartsAt);
    }

    private function target(object $row): string
    {
        $account = $row->EntityType === 'Account' ? $this->accounts->get($row->EntityId) : $this->members->get($row->MemberId);
        $parts = [];
        if ($account !== null) {
            $parts[] = (self::ROLES[$account->Role] ?? 'Compte').' : '.$this->name($account);
        }
        if (($reservation = $this->reservations->get($row->ReservationId)) !== null) {
            $parts[] = $this->session($reservation->SessionId);
            $parts[] = "Vélo $reservation->BikeNumber";
        }
        $parts[] = match ($row->EntityType) {
            'Session' => $this->session($row->EntityId),
            'Layout' => ($layout = $this->layouts->get($row->EntityId)) === null ? 'Plan de la salle' : "Plan de la salle : $layout->Bikes vélos",
            'Policy' => 'Règles de réservation du Spinning',
            'PublicPricing' => 'Tarifs publics',
            default => '',
        };

        return implode(' · ', array_filter($parts));
    }

    /** @return string[] */
    private function changes(object $row): array
    {
        $details = (string) $row->Details;
        if ($details === '') {
            return [];
        }

        return match ($row->Action) {
            'AccountUpdated' => $this->accountChanges($details),
            'AccountCreated' => preg_match('/^Role: (\w+); Active: (True|False)$/', $details, $m)
                ? ['Rôle : '.(self::ROLES[$m[1]] ?? $m[1]), 'Compte actif : '.$this->yesNo($m[2] === 'True')] : [$details],
            'RoleChanged', 'Present', 'Absent', 'AttendanceCorrected' => [strtr($details, self::ROLES + self::STATUSES)],
            'SanctionReset' => [str_replace('Previous sanction count:', 'Absences comptées avant la remise à zéro :', $details)],
            'PolicyChanged' => $this->policy($details),
            'PublicPricingChanged' => $this->pricing($details),
            'SessionCreated', 'SessionUpdated' => $this->schedule($details),
            // Identifiers only: the target line already says which one.
            'SessionCancelled', 'LayoutCreated', 'StaffReservationCreated' => [],
            default => [$details],
        };
    }

    private function yesNo(mixed $value): string
    {
        return $value ? 'oui' : 'non';
    }

    private function shown(mixed $value): string
    {
        return trim((string) $value) === '' ? '(vide)' : trim((string) $value);
    }

    /** @return string[] */
    private function accountChanges(string $details): array
    {
        $data = json_decode($details, true);
        if (! isset($data['before'], $data['after'])) {
            return [$details];
        }
        ['before' => $before, 'after' => $after] = $data;
        $lines = [];
        foreach (self::FIELDS as $key => $label) {
            $old = trim((string) ($before[$key] ?? ''));
            $new = trim((string) ($after[$key] ?? ''));
            // A username that was not sent stays as it was.
            if (array_key_exists($key, $after) && $old !== $new && ! ($key === 'Username' && $new === '')) {
                $lines[] = "$label : {$this->shown($old)} → {$this->shown($new)}";
            }
        }
        if (isset($after['IsActive']) && (bool) ($before['IsActive'] ?? false) !== (bool) $after['IsActive']) {
            $lines[] = 'Compte actif : '.$this->yesNo($before['IsActive'] ?? false).' → '.$this->yesNo($after['IsActive']);
        }
        $role = $before['Role'] ?? null;
        if ($role !== null && $role !== 'MEMBER' && isset($after['IsAdmin']) && ($role === 'ADMIN') !== (bool) $after['IsAdmin']) {
            $lines[] = 'Rôle : '.self::ROLES[$role].' → '.self::ROLES[$after['IsAdmin'] ? 'ADMIN' : 'EMPLOYEE'];
        }

        return $lines ?: ['Enregistré sans modification.'];
    }

    /** @return string[] */
    private function policy(string $details): array
    {
        $data = json_decode($details, true);
        if (! isset($data['CancellationEnabled'], $data['SanctionsEnabled'])) {
            return [$details];
        }

        return [
            'Annulation par les adhérents : '.$this->yesNo($data['CancellationEnabled']),
            "Délai d’annulation : {$data['CancellationDeadlineHours']} h avant la séance",
            'Sanctions : '.$this->yesNo($data['SanctionsEnabled']),
            "Absences avant blocage : {$data['SanctionThreshold']}",
        ];
    }

    /** @return string[] */
    private function pricing(string $details): array
    {
        $data = json_decode($details, true);
        if (! isset($data['before'], $data['after'])) {
            return [$details];
        }
        ['before' => $before, 'after' => $after] = $data;
        $lines = [];
        $change = function (string $label, string $old, string $new) use (&$lines) {
            if ($old !== $new) {
                $lines[] = "$label : $old → $new";
            }
        };
        $amount = fn ($value) => rtrim(rtrim(number_format((float) $value, 3, ',', ' '), '0'), ',');
        $change('Tarifs visibles', $this->yesNo($before['Visible'] ?? false), $this->yesNo($after['Visible'] ?? false));
        $change('Promotion active', $this->yesNo($before['PromotionEnabled'] ?? false), $this->yesNo($after['PromotionEnabled'] ?? false));
        $change('Titre de la promotion', $this->shown($before['PromotionTitle'] ?? ''), $this->shown($after['PromotionTitle'] ?? ''));
        $modes = ['Custom' => 'prix personnalisés', 'Percentage' => 'pourcentage'];
        $change('Type de promotion', strtr($this->shown($before['PromotionMode'] ?? ''), $modes), strtr($this->shown($after['PromotionMode'] ?? ''), $modes));
        $change('Pourcentage', $amount($before['Percentage'] ?? 0).' %', $amount($after['Percentage'] ?? 0).' %');
        $plans = collect(GymConfig::data()['plans'])->keyBy('id');
        $previous = collect($before['prices'] ?? [])->keyBy('Id');
        foreach ($after['Prices'] ?? [] as $price) {
            $old = $previous->get($price['Id']) ?? [];
            $plan = $plans->get($price['Id']);
            $label = $plan === null ? $price['Id'] : "{$plan['name']} {$plan['durationLabel']}";
            $change("$label, tarif", $amount($old['StandardPrice'] ?? 0).' DT', $amount($price['StandardPrice']).' DT');
            $change("$label, prix promotionnel", $amount($old['promotionalPrice'] ?? 0).' DT', $amount($price['PromotionalPrice']).' DT');
        }

        return $lines ?: ['Enregistré sans modification.'];
    }

    /** "<session>; start–end → start–end" for a change, "<session>; start–end" for a creation. @return string[] */
    private function schedule(string $details): array
    {
        $times = explode('; ', $details, 2)[1] ?? '';
        $ranges = array_filter(explode(' → ', $times));
        $read = [];
        foreach ($ranges as $range) {
            $instants = explode('–', $range);
            if (count($instants) !== 2 || strtotime($instants[0]) === false || strtotime($instants[1]) === false) {
                return [$details];
            }
            $end = Time::parse($instants[1])->setTimezone(Time::zone())->format('H:i');
            $read[] = $this->date($instants[0]).' – '.$end;
        }

        return match (count($read)) {
            2 => ["Horaire : {$read[0]} → {$read[1]}"],
            1 => ["Horaire : {$read[0]}"],
            default => [],
        };
    }
}
