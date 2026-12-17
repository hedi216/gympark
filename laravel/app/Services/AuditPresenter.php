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
    private const ROLES = ['SUPER_ADMIN' => 'Prestataire (Comeleon Studio)', 'ADMIN' => 'Administrateur', 'EMPLOYEE' => 'Employé', 'MEMBER' => 'Adhérent'];

    private const STATUSES = ['Confirmed' => 'Confirmée', 'Cancelled' => 'Annulée', 'Present' => 'Présent', 'Absent' => 'Absent'];

    private const FIELDS = ['FirstName' => 'Prénom', 'LastName' => 'Nom', 'Username' => 'Username', 'Email' => 'E-mail', 'Phone' => 'Téléphone'];

    private Collection $accounts;

    private Collection $members;

    private Collection $reservations;

    private Collection $sessions;

    private Collection $layouts;

    /**
     * @param  Collection  $rows  one page of SpinAudits
     * @return array<string, array> per audit id: actorName, actorRole, target, changes
     */
    public function present(Collection $rows): array
    {
        $this->load($rows);

        return $rows->mapWithKeys(function ($row) {
            $actor = $this->accounts->get($row->ActorUserId);

            return [$row->Id => [
                'actorName' => $actor === null ? '' : $this->name($actor),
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

    /**
     * Only the values that changed, each with its old and new value.
     *
     * @return array<array{field: string, before: ?string, after: string}>
     */
    private function changes(object $row): array
    {
        $details = (string) $row->Details;

        return match ($row->Action) {
            'AccountUpdated' => $this->accountChanges($details),
            'RoleChanged' => $this->arrow('Rôle', $details, self::ROLES),
            'Present', 'Absent', 'AttendanceCorrected' => $this->arrow('Présence', $details, self::STATUSES),
            'AccountActivated' => [$this->line('Compte', 'Désactivé', 'Actif')],
            'AccountDeactivated' => [$this->line('Compte', 'Actif', 'Désactivé')],
            'SessionCancelled' => [$this->line('Séance', 'Programmée', 'Annulée')],
            'SanctionReset' => preg_match('/(\d+)$/', $details, $m) ? [$this->line('Absences comptées', $m[1], '0')] : [],
            'PolicyChanged' => $this->policy($row),
            'PublicPricingChanged' => $this->pricing($details),
            'SessionUpdated' => $this->schedule($details),
            // Creations, resets and e-mails change no earlier value: the object line says it all.
            default => [],
        };
    }

    private function line(string $field, ?string $before, string $after): array
    {
        return ['field' => $field, 'before' => $before, 'after' => $after];
    }

    /** Stored as "old → new". */
    private function arrow(string $field, string $details, array $labels): array
    {
        $values = explode(' → ', strtr($details, $labels));

        return count($values) === 2 ? [$this->line($field, $values[0], $values[1])] : [];
    }

    private function yesNo(mixed $value): string
    {
        return $value ? 'oui' : 'non';
    }

    private function shown(mixed $value): string
    {
        return trim((string) $value) === '' ? '(vide)' : trim((string) $value);
    }

    private function accountChanges(string $details): array
    {
        $data = json_decode($details, true);
        if (! isset($data['before'], $data['after'])) {
            return [];
        }
        ['before' => $before, 'after' => $after] = $data;
        $lines = [];
        foreach (self::FIELDS as $key => $label) {
            $old = trim((string) ($before[$key] ?? ''));
            $new = trim((string) ($after[$key] ?? ''));
            // A username that was not sent stays as it was.
            if (array_key_exists($key, $after) && $old !== $new && ! ($key === 'Username' && $new === '')) {
                $lines[] = $this->line($label, $this->shown($old), $this->shown($new));
            }
        }
        if (isset($after['IsActive']) && (bool) ($before['IsActive'] ?? false) !== (bool) $after['IsActive']) {
            $lines[] = $this->line('Compte actif', $this->yesNo($before['IsActive'] ?? false), $this->yesNo($after['IsActive']));
        }
        $role = $before['Role'] ?? null;
        if ($role !== null && $role !== 'MEMBER' && isset($after['IsAdmin']) && ($role === 'ADMIN') !== (bool) $after['IsAdmin']) {
            $lines[] = $this->line('Rôle', self::ROLES[$role], self::ROLES[$after['IsAdmin'] ? 'ADMIN' : 'EMPLOYEE']);
        }

        return $lines;
    }

    private function policy(object $row): array
    {
        $data = json_decode((string) $row->Details, true);
        $after = $data['after'] ?? $data;
        $before = $data['before'] ?? null;
        if ($before === null) {
            // Older entries only kept the new rules: the previous entry says what they replaced.
            $previous = Sql::table('SpinAudits')->where('Action', 'PolicyChanged')->where('CreatedAt', '<', $row->CreatedAt)
                ->orderByDesc('CreatedAt')->value('Details');
            $stored = json_decode((string) $previous, true);
            $before = $stored['after'] ?? $stored;
        }
        $fields = [
            'CancellationEnabled' => ['Annulation par les adhérents', fn ($v) => $this->yesNo($v)],
            'CancellationDeadlineHours' => ['Délai d’annulation', fn ($v) => "$v h"],
            'SanctionsEnabled' => ['Sanctions', fn ($v) => $this->yesNo($v)],
            'SanctionThreshold' => ['Absences avant blocage', fn ($v) => (string) $v],
        ];
        $lines = [];
        foreach ($fields as $key => [$label, $show]) {
            $old = isset($before[$key]) ? $show($before[$key]) : null;
            if (isset($after[$key]) && $old !== $show($after[$key])) {
                $lines[] = $this->line($label, $old, $show($after[$key]));
            }
        }

        return $lines;
    }

    private function pricing(string $details): array
    {
        $data = json_decode($details, true);
        if (! isset($data['before'], $data['after'])) {
            return [];
        }
        ['before' => $before, 'after' => $after] = $data;
        $lines = [];
        $change = function (string $label, string $old, string $new) use (&$lines) {
            if ($old !== $new) {
                $lines[] = $this->line($label, $old, $new);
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

        return $lines;
    }

    /** "<session>; start–end → start–end" */
    private function schedule(string $details): array
    {
        $read = [];
        foreach (explode(' → ', explode('; ', $details, 2)[1] ?? '') as $range) {
            $instants = explode('–', $range);
            if (count($instants) !== 2 || strtotime($instants[0]) === false || strtotime($instants[1]) === false) {
                return [];
            }
            $read[] = $this->date($instants[0]).' – '.Time::parse($instants[1])->setTimezone(Time::zone())->format('H:i');
        }

        return count($read) === 2 ? [$this->line('Horaire', $read[0], $read[1])] : [];
    }
}
