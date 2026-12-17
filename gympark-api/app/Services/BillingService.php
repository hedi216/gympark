<?php

namespace App\Services;

use App\Support\ApiException;
use App\Support\Db;
use App\Support\Money;
use App\Support\Str;
use App\Support\Time;
use App\Support\ValidationProblem;
use Illuminate\Support\Facades\DB as Sql;

/** Provider billing: dues, payments, yearly renewals, banners, recipients and service control. */
class BillingService
{
    /** The standard banner starts this many calendar months before the due date. */
    private const BANNER_MONTHS = 2;

    /** The critical banner starts this many days before the planned suspension. */
    private const CRITICAL_DAYS = 3;

    public function __construct(private ServiceGate $gate, private BillingNotifier $notifier) {}

    // ---------------------------------------------------------------- status and presentation

    /** paid | pending | overdue | imminent | suspended, evaluated for a Tunis calendar day. */
    public static function status(object $due, string $today): string
    {
        if ($due->IsPaid) {
            return 'paid';
        }
        if (self::suspends($due) && $today >= $due->SuspensionDate) {
            return 'suspended';
        }
        if (self::suspends($due) && $today >= Time::addDays($due->SuspensionDate, -self::CRITICAL_DAYS)) {
            return 'imminent';
        }

        return $today > $due->DueDate ? 'overdue' : 'pending';
    }

    private static function suspends(object $due): bool
    {
        return $due->SuspensionDate !== null && ($due->SuspendApp || $due->SuspendSite);
    }

    private static function servicesOf(object $due): array
    {
        return array_values(array_filter(array_keys(ServiceGate::SERVICES), fn ($s) => $due->{ServiceGate::SERVICES[$s]['column']}));
    }

    public static function dto(object $due, string $today, ?string $nextId = null): array
    {
        return [
            'id' => $due->Id, 'title' => $due->Title, 'amount' => $due->Amount, 'dueDate' => $due->DueDate, 'suspensionDate' => $due->SuspensionDate,
            'isPaid' => (bool) $due->IsPaid, 'paidAt' => Time::iso($due->PaidAt),
            'paidOn' => $due->PaidAt === null ? null : Time::parse($due->PaidAt)->setTimezone(Time::zone())->format('Y-m-d'),
            'showBanner' => (bool) $due->ShowBanner, 'remindersEnabled' => (bool) $due->RemindersEnabled, 'isRecurring' => (bool) $due->IsRecurring,
            'suspendApp' => (bool) $due->SuspendApp, 'suspendSite' => (bool) $due->SuspendSite, 'isArchived' => $due->ArchivedAt !== null,
            'createdAt' => Time::iso($due->CreatedAt), 'updatedAt' => Time::iso($due->UpdatedAt ?? $due->CreatedAt),
            'status' => self::status($due, $today), 'previousDueId' => $due->PreviousDueId, 'nextDueId' => $nextId,
            'services' => self::servicesOf($due),
        ];
    }

    private function find(string $id, bool $lock = false): object
    {
        $query = Sql::table('BillingDues')->where('Id', $id);

        return ($lock ? $query->lockForUpdate() : $query)->first() ?? throw new ApiException(404, 'Échéance introuvable.');
    }

    // ---------------------------------------------------------------- dues

    public function list(bool $archived): array
    {
        $today = Time::today();
        $rows = Sql::table('BillingDues')->when($archived, fn ($q) => $q->whereNotNull('ArchivedAt'), fn ($q) => $q->whereNull('ArchivedAt'))
            ->orderBy('DueDate')->orderBy('CreatedAt')->limit(500)->get();
        $next = Sql::table('BillingDues')->whereIn('PreviousDueId', $rows->pluck('Id'))->pluck('Id', 'PreviousDueId');

        return ['items' => $rows->map(fn ($r) => self::dto($r, $today, $next[$r->Id] ?? null))->all()];
    }

    public function show(string $id): array
    {
        return self::dto($this->find($id), Time::today(), Sql::table('BillingDues')->where('PreviousDueId', $id)->value('Id'));
    }

    /** Dates and suspension flags must be coherent: a flagged service needs a date, and a date cannot precede the due date. */
    private function validate(array $in): void
    {
        $errors = [];
        if ($in['suspensionDate'] !== null && $in['suspensionDate'] < $in['dueDate']) {
            $errors['suspensionDate'][] = 'La date de suspension ne peut pas précéder la date limite de paiement.';
        }
        if (($in['suspendApp'] || $in['suspendSite']) && $in['suspensionDate'] === null) {
            $errors['suspensionDate'][] = 'Indiquez une date de suspension pour suspendre un service.';
        }
        if ($errors !== []) {
            throw new ValidationProblem($errors);
        }
    }

    public function create(array $in, string $actor): array
    {
        $this->validate($in);
        $result = Db::transaction(function () use ($in, $actor) {
            Db::lock('billing');
            $due = Db::insert('BillingDues', $this->columns($in) + ['IsPaid' => false, 'CreatedByUserId' => $actor, 'UpdatedByUserId' => $actor]);
            BillingAudit::write($actor, 'DueCreated', 'Due', $due->Id, ['title' => $in['title'], 'amount' => $in['amount'], 'dueDate' => $in['dueDate']]);
            $queued = $in['isPaid'] ? $this->settle($due->Id, $actor) : $this->afterChange($actor);

            return ['id' => $due->Id, 'queued' => $queued];
        });
        $this->afterCommit($result['queued']);

        return $this->show($result['id']);
    }

    private function columns(array $in): array
    {
        return [
            'Title' => $in['title'], 'Amount' => $in['amount'], 'DueDate' => $in['dueDate'], 'SuspensionDate' => $in['suspensionDate'],
            'ShowBanner' => $in['showBanner'], 'RemindersEnabled' => $in['remindersEnabled'], 'IsRecurring' => $in['isRecurring'],
            'SuspendApp' => $in['suspendApp'], 'SuspendSite' => $in['suspendSite'],
        ];
    }

    public function update(string $id, array $in, string $actor): array
    {
        $this->validate($in);
        $queued = Db::transaction(function () use ($id, $in, $actor) {
            Db::lock('billing');
            $due = $this->find($id, true);
            if ($due->ArchivedAt !== null) {
                throw new ApiException(409, 'Cette échéance est archivée.');
            }
            $new = $this->columns($in);
            $labels = ['Title' => 'Objet', 'Amount' => 'Montant', 'DueDate' => 'Date limite', 'SuspensionDate' => 'Date de suspension', 'ShowBanner' => 'Bannière',
                'RemindersEnabled' => 'Rappels e-mail', 'IsRecurring' => 'Récurrent annuel', 'SuspendApp' => 'Suspension application', 'SuspendSite' => 'Suspension site'];
            $changes = [];
            foreach ($new as $column => $value) {
                $old = $due->$column;
                if (is_bool($value) ? (bool) $old !== $value : (string) $old !== (string) $value) {
                    $changes[$labels[$column]] = [self::display($old), self::display($value)];
                }
            }
            if ($changes !== []) {
                Sql::table('BillingDues')->where('Id', $id)->update($new + ['UpdatedAt' => Time::stamp(), 'UpdatedByUserId' => $actor]);
                BillingAudit::write($actor, 'DueUpdated', 'Due', $id, ['title' => $in['title'], 'changes' => $changes]);
            }
            if ($due->IsPaid && $in['isRecurring'] && ! Sql::table('BillingDues')->where('PreviousDueId', $id)->exists()) {
                $this->generateNext(Sql::table('BillingDues')->where('Id', $id)->first(), $actor);
            }

            return $this->afterChange($actor);
        });
        $this->afterCommit($queued);

        return $this->show($id);
    }

    private static function display(mixed $value): string
    {
        return match (true) {
            $value === null => '—', is_bool($value) || $value === 0 || $value === 1 => $value ? 'oui' : 'non', default => (string) $value,
        };
    }

    public function archive(string $id, string $actor): array
    {
        $queued = Db::transaction(function () use ($id, $actor) {
            Db::lock('billing');
            $due = $this->find($id, true);
            if ($due->ArchivedAt !== null) {
                throw new ApiException(409, 'Cette échéance est déjà archivée.');
            }
            Sql::table('BillingDues')->where('Id', $id)->update(['ArchivedAt' => Time::stamp(), 'UpdatedAt' => Time::stamp(), 'UpdatedByUserId' => $actor]);
            BillingAudit::write($actor, 'DueArchived', 'Due', $id, ['title' => $due->Title, 'wasPaid' => (bool) $due->IsPaid]);

            return $this->afterChange($actor);
        });
        $this->afterCommit($queued);

        return $this->show($id);
    }

    // ---------------------------------------------------------------- payments

    /**
     * Records the payment, stops the reminders, lifts the suspension it caused (unless something else still applies),
     * renews a recurring due and queues one confirmation per recipient. Repeated or concurrent calls: the second gets a 409.
     */
    public function pay(string $id, string $actor): array
    {
        $queued = Db::transaction(function () use ($id, $actor) {
            Db::lock('billing');

            return $this->settle($id, $actor);
        });
        $this->afterCommit($queued);

        return $this->show($id);
    }

    /** Must run inside a transaction holding the billing lock. @return string[] queued notification ids */
    private function settle(string $id, string $actor): array
    {
        $due = $this->find($id, true);
        if ($due->ArchivedAt !== null) {
            throw new ApiException(409, 'Cette échéance est archivée.');
        }
        if ($due->IsPaid) {
            throw new ApiException(409, 'Cette échéance est déjà enregistrée comme payée.');
        }
        $before = ServiceGate::live();
        $now = Time::now();
        Sql::table('BillingDues')->where('Id', $id)->update(['IsPaid' => true, 'PaidAt' => Time::db($now), 'UpdatedAt' => Time::stamp(), 'UpdatedByUserId' => $actor]);
        BillingAudit::write($actor, 'PaymentRecorded', 'Due', $id, ['title' => $due->Title, 'amount' => $due->Amount]);
        $next = $due->IsRecurring ? $this->generateNext(Sql::table('BillingDues')->where('Id', $id)->first(), $actor) : null;
        $after = ServiceGate::live();
        $reactivated = array_values(array_filter(array_keys($before), fn ($s) => $before[$s] && ! $after[$s]));
        $transitions = array_filter($this->gate->reconcile($actor), fn ($t) => ! ($t['to'] === 'available' && in_array($t['service'], $reactivated, true)));
        $queued = $this->notifier->queue('payment_confirmed', $id, Time::today(), Time::today(), [
            'paidOn' => $now->setTimezone(Time::zone())->format('Y-m-d'), 'nextDueDate' => $next?->DueDate, 'reactivated' => $reactivated,
        ]);

        return array_merge($queued, $this->notifier->queueTransitions(array_values($transitions)));
    }

    /** Annual renewal: same title, amount, options and suspension interval, unpaid. Never twice for one due. */
    public function generateNext(object $due, string $actor): ?object
    {
        $existing = Sql::table('BillingDues')->where('PreviousDueId', $due->Id)->first();
        if ($existing !== null || $due->ArchivedAt !== null) {
            return $existing;
        }
        $anchor = Time::day($due->DueDate);
        $today = Time::day(Time::today());
        $years = 1;
        // A late payment must not produce a renewal that is already in the past.
        while ($anchor->addYearsNoOverflow($years) <= $today) {
            $years++;
        }
        $next = $anchor->addYearsNoOverflow($years);
        $gap = $due->SuspensionDate === null ? null : (int) $anchor->diffInDays(Time::day($due->SuspensionDate));
        $row = Db::insert('BillingDues', [
            'Title' => $due->Title, 'Amount' => $due->Amount, 'DueDate' => $next->format('Y-m-d'),
            'SuspensionDate' => $gap === null ? null : $next->addDays($gap)->format('Y-m-d'), 'IsPaid' => false,
            'ShowBanner' => $due->ShowBanner, 'RemindersEnabled' => $due->RemindersEnabled, 'IsRecurring' => true,
            'SuspendApp' => $due->SuspendApp, 'SuspendSite' => $due->SuspendSite, 'PreviousDueId' => $due->Id,
            'CreatedByUserId' => $actor === '' ? null : $actor, 'UpdatedByUserId' => $actor === '' ? null : $actor,
        ]);
        BillingAudit::write($actor === '' ? null : $actor, 'NextDueGenerated', 'Due', $row->Id, ['from' => $due->Id, 'title' => $due->Title, 'dueDate' => $row->DueDate, 'yearsAhead' => $years]);

        return $row;
    }

    /** Correction of a payment recorded by mistake. Refused once the next yearly due exists. */
    public function unpay(string $id, string $actor): array
    {
        $queued = Db::transaction(function () use ($id, $actor) {
            Db::lock('billing');
            $due = $this->find($id, true);
            if (! $due->IsPaid) {
                throw new ApiException(409, 'Cette échéance n’est pas enregistrée comme payée.');
            }
            if (Sql::table('BillingDues')->where('PreviousDueId', $id)->exists()) {
                throw new ApiException(409, 'L’échéance suivante a déjà été générée : le paiement ne peut plus être annulé. Modifiez plutôt la nouvelle échéance.');
            }
            Sql::table('BillingDues')->where('Id', $id)->update(['IsPaid' => false, 'PaidAt' => null, 'UpdatedAt' => Time::stamp(), 'UpdatedByUserId' => $actor]);
            BillingAudit::write($actor, 'PaymentCorrected', 'Due', $id, ['title' => $due->Title, 'amount' => $due->Amount]);

            return $this->afterChange($actor);
        });
        $this->afterCommit($queued);

        return $this->show($id);
    }

    /** Reconciles the services after any change and queues the resulting notices. @return string[] */
    private function afterChange(string $actor): array
    {
        return $this->notifier->queueTransitions($this->gate->reconcile($actor));
    }

    /**
     * After the commit: the site flag file, then a best-effort delivery. A mail failure never undoes the operation.
     * The messages are already stored (Pending): they are sent once the response has left, so the SMTP round trips
     * (one per recipient) never delay the screen; whatever does not go out is retried by the Cron job.
     */
    private function afterCommit(array $queued): void
    {
        ServiceGate::syncSiteFlag();
        if ($queued === []) {
            return;
        }
        app()->terminating(function () use ($queued) {
            ignore_user_abort(true);
            try {
                $this->notifier->deliver($queued);
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    // ---------------------------------------------------------------- services

    public function services(): array
    {
        return ['items' => ServiceGate::overview(), 'siteFlag' => ['configured' => ServiceGate::siteFlagPresent() !== null, 'present' => ServiceGate::siteFlagPresent()]];
    }

    public function setService(string $service, bool $suspend, ?string $note, string $actor): array
    {
        $queued = Db::transaction(function () use ($service, $suspend, $note, $actor) {
            Db::lock('billing');
            $this->gate->setManual($service, $suspend, $actor, $note);

            return $this->afterChange($actor);
        });
        $this->afterCommit($queued);

        return $this->services();
    }

    // ---------------------------------------------------------------- recipients

    private function recipient(string $id): object
    {
        return Sql::table('BillingRecipients')->where('Id', $id)->first() ?? throw new ApiException(404, 'Destinataire introuvable.');
    }

    private static function recipientDto(object $r): array
    {
        return ['id' => $r->Id, 'email' => $r->Email, 'isActive' => (bool) $r->IsActive, 'createdAt' => Time::iso($r->CreatedAt)];
    }

    public function recipients(): array
    {
        return ['items' => Sql::table('BillingRecipients')->orderBy('CreatedAt')->get()->map(fn ($r) => self::recipientDto($r))->all()];
    }

    public function addRecipient(string $email, bool $active, string $actor): array
    {
        $email = Str::trim($email);
        $normalized = Str::normalizeEmail($email);
        return Db::transaction(function () use ($email, $normalized, $active, $actor) {
            Db::lock('billing');
            if (Sql::table('BillingRecipients')->where('NormalizedEmail', $normalized)->exists()) {
                throw new ApiException(409, 'Cette adresse e-mail est déjà enregistrée.');
            }
            $row = Db::insert('BillingRecipients', ['Email' => $email, 'NormalizedEmail' => $normalized, 'IsActive' => $active, 'CreatedByUserId' => $actor]);
            BillingAudit::write($actor, 'RecipientAdded', 'Recipient', $row->Id, ['email' => $email, 'active' => $active]);

            return self::recipientDto($row);
        });
    }

    public function updateRecipient(string $id, string $email, bool $active, string $actor): array
    {
        $email = Str::trim($email);
        $normalized = Str::normalizeEmail($email);
        return Db::transaction(function () use ($id, $email, $normalized, $active, $actor) {
            Db::lock('billing');
            $old = $this->recipient($id);
            if (Sql::table('BillingRecipients')->where('NormalizedEmail', $normalized)->where('Id', '!=', $id)->exists()) {
                throw new ApiException(409, 'Cette adresse e-mail est déjà enregistrée.');
            }
            Sql::table('BillingRecipients')->where('Id', $id)->update(['Email' => $email, 'NormalizedEmail' => $normalized, 'IsActive' => $active, 'UpdatedAt' => Time::stamp()]);
            BillingAudit::write($actor, 'RecipientUpdated', 'Recipient', $id, ['from' => $old->Email, 'to' => $email, 'active' => $active]);

            return self::recipientDto($this->recipient($id));
        });
    }

    public function deleteRecipient(string $id, string $actor): void
    {
        Db::transaction(function () use ($id, $actor) {
            Db::lock('billing');
            $old = $this->recipient($id);
            Sql::table('BillingRecipients')->where('Id', $id)->delete();
            BillingAudit::write($actor, 'RecipientRemoved', 'Recipient', $id, ['email' => $old->Email]);
        });
    }

    // ---------------------------------------------------------------- banners (Gym Park administrator only)

    /** Prioritized: critical first, then late, then information. A paid due never appears. */
    public function banners(): array
    {
        $today = Time::today();
        $rows = Sql::table('BillingDues')->where('IsPaid', false)->whereNull('ArchivedAt')->where('ShowBanner', true)->orderBy('DueDate')->get();
        $banners = [];
        foreach ($rows as $due) {
            $amount = Money::format($due->Amount);
            $services = implode(' et ', array_map(fn ($s) => ServiceGate::label($s), self::servicesOf($due)));
            $status = self::status($due, $today);
            if ($status === 'imminent') {
                $banner = ['level' => 'critical', 'title' => 'Suspension imminente', 'message' => 'ATTENTION — Suspension imminente : sans régularisation de votre paiement, l’accès aux services concernés ('.$services.') sera suspendu le '.BillingMail::date($due->SuspensionDate).'. Veuillez contacter votre prestataire Comeleon Studio.'];
            } elseif ($status === 'suspended') {
                $banner = ['level' => 'critical', 'title' => 'Services suspendus', 'message' => 'ATTENTION — Services suspendus : '.$services.'. Veuillez régulariser votre situation auprès de votre prestataire Comeleon Studio pour les rétablir.'];
            } elseif ($status === 'overdue') {
                $banner = ['level' => 'late', 'title' => 'Paiement en retard', 'message' => "Paiement en retard : votre échéance concernant « $due->Title » de $amount est dépassée. Veuillez régulariser votre situation auprès de votre prestataire."];
            } elseif ($today >= Time::day($due->DueDate)->subMonthsNoOverflow(self::BANNER_MONTHS)->format('Y-m-d')) {
                $banner = ['level' => 'info', 'title' => 'Rappel de paiement', 'message' => "Rappel de paiement : votre échéance concernant $due->Title, d’un montant de $amount, est prévue le ".BillingMail::date($due->DueDate).'. Veuillez contacter votre prestataire Comeleon Studio.'];
            } else {
                continue;
            }
            $banners[] = $banner + ['id' => $due->Id];
        }
        $rank = ['critical' => 0, 'late' => 1, 'info' => 2];
        usort($banners, fn ($a, $b) => $rank[$a['level']] <=> $rank[$b['level']]);

        return ['items' => $banners];
    }

    // ---------------------------------------------------------------- dashboard and histories

    public function dashboard(): array
    {
        $today = Time::today();
        $open = Sql::table('BillingDues')->whereNull('ArchivedAt');
        $sums = (clone $open)->selectRaw('COALESCE(SUM(`Amount`), 0) as total, COALESCE(SUM(CASE WHEN `IsPaid` = 1 THEN `Amount` ELSE 0 END), 0) as paid')->first();
        $total = Money::millimes((string) $sums->total);
        $paid = Money::millimes((string) $sums->paid);
        $unpaid = (clone $open)->where('IsPaid', false);
        $upcoming = (clone $unpaid)->where('DueDate', '>=', $today)->orderBy('DueDate')->limit(5)->get();
        $suspensions = (clone $unpaid)->whereNotNull('SuspensionDate')->where('SuspensionDate', '>=', $today)
            ->where(fn ($q) => $q->where('SuspendApp', true)->orWhere('SuspendSite', true))->orderBy('SuspensionDate')->limit(5)->get();

        return [
            'today' => $today,
            'totals' => ['total' => Money::fromMillimes($total), 'paid' => Money::fromMillimes($paid), 'remaining' => Money::fromMillimes($total - $paid)],
            'counts' => [
                'pending' => (clone $unpaid)->where('DueDate', '>=', $today)->count(),
                'overdue' => (clone $unpaid)->where('DueDate', '<', $today)->count(),
            ],
            'upcomingDues' => $upcoming->map(fn ($d) => self::dto($d, $today))->all(),
            'upcomingSuspensions' => $suspensions->map(fn ($d) => self::dto($d, $today))->all(),
            'services' => ServiceGate::overview(),
            'recentActivity' => $this->audit(1, 8)['items'],
            'recipientsActive' => Sql::table('BillingRecipients')->where('IsActive', true)->count(),
        ];
    }

    /**
     * Read-only view for the Gym Park administrator: paid and upcoming payments plus the two totals, straight from
     * the dues (no copy). Only what the client needs to see: no reminder, recipient, recurrence or audit data.
     */
    public function payments(): array
    {
        $today = Time::today();
        $rows = Sql::table('BillingDues')->whereNull('ArchivedAt')->orderBy('DueDate')->orderBy('CreatedAt')->limit(1000)->get();
        $view = fn ($d) => [
            'id' => $d->Id, 'title' => $d->Title, 'amount' => $d->Amount, 'dueDate' => $d->DueDate,
            'suspensionDate' => self::suspends($d) ? $d->SuspensionDate : null,
            'paidOn' => $d->PaidAt === null ? null : Time::parse($d->PaidAt)->setTimezone(Time::zone())->format('Y-m-d'),
            'status' => self::status($d, $today),
        ];
        $paid = $rows->filter(fn ($d) => $d->IsPaid)->sortByDesc('PaidAt')->values();
        $upcoming = $rows->filter(fn ($d) => ! $d->IsPaid)->values();
        $sum = fn ($list) => $list->reduce(fn ($carry, $d) => $carry + Money::millimes((string) $d->Amount), 0);

        return [
            'today' => $today,
            'totals' => ['paid' => Money::fromMillimes($sum($paid)), 'remaining' => Money::fromMillimes($sum($upcoming))],
            'paid' => $paid->map($view)->all(),
            'upcoming' => $upcoming->map($view)->all(),
        ];
    }

    private const LABELS = [
        'DueCreated' => 'Échéance créée', 'DueUpdated' => 'Échéance modifiée', 'DueArchived' => 'Échéance archivée', 'PaymentRecorded' => 'Paiement enregistré',
        'PaymentCorrected' => 'Paiement annulé (correction)', 'NextDueGenerated' => 'Échéance annuelle générée', 'RecipientAdded' => 'Destinataire ajouté',
        'RecipientUpdated' => 'Destinataire modifié', 'RecipientRemoved' => 'Destinataire supprimé', 'ServiceSuspended' => 'Service suspendu',
        'ServiceReactivated' => 'Service réactivé', 'ServiceManuallySuspended' => 'Suspension manuelle', 'ServiceManuallyResumed' => 'Réactivation manuelle',
        'SiteFlagFailed' => 'Échec de la mise à jour du site vitrine', 'SuperAdminCreated' => 'Compte Super Admin créé',
    ];

    public function audit(int $page, int $pageSize = 25): array
    {
        $page = max($page, 1);
        $total = Sql::table('BillingAudits')->count();
        $rows = Sql::table('BillingAudits as a')->leftJoin('UserAccounts as u', 'u.Id', '=', 'a.ActorUserId')
            ->select('a.*', 'u.Email as ActorEmail')->orderByDesc('a.CreatedAt')->orderByDesc('a.Id')->offset(($page - 1) * $pageSize)->limit($pageSize)->get();

        return ['items' => $rows->map(function ($r) {
            $d = json_decode((string) $r->Details, true) ?: [];

            return ['id' => $r->Id, 'at' => Time::iso($r->CreatedAt), 'action' => $r->Action, 'label' => self::LABELS[$r->Action] ?? $r->Action,
                'actor' => $r->ActorEmail ?? 'Système', 'summary' => $this->summary($r->Action, $d)];
        })->all(), 'total' => $total, 'page' => $page, 'pageSize' => $pageSize];
    }

    private function summary(string $action, array $d): string
    {
        $services = fn ($list) => implode(', ', array_map([ServiceGate::class, 'label'], (array) $list));

        return match ($action) {
            'DueUpdated' => ($d['title'] ?? '').' — '.implode(' ; ', array_map(fn ($k, $v) => "$k : $v[0] → $v[1]", array_keys($d['changes'] ?? []), $d['changes'] ?? [])),
            'DueCreated', 'PaymentRecorded', 'PaymentCorrected' => ($d['title'] ?? '').(isset($d['amount']) ? ' — '.Money::format($d['amount']) : ''),
            'NextDueGenerated' => ($d['title'] ?? '').' — échéance du '.BillingMail::date($d['dueDate'] ?? null),
            'DueArchived' => $d['title'] ?? '',
            'RecipientAdded', 'RecipientRemoved' => $d['email'] ?? '',
            'RecipientUpdated' => ($d['from'] ?? '').' → '.($d['to'] ?? ''),
            'ServiceSuspended', 'ServiceReactivated' => $services([$d['service'] ?? '']).(($d['manual'] ?? false) ? ' (suspension manuelle active)' : ''),
            'ServiceManuallySuspended', 'ServiceManuallyResumed' => $services([$d['service'] ?? '']).(! empty($d['note']) ? ' — '.$d['note'] : ''),
            default => '',
        };
    }

    public function notifications(int $page, int $pageSize = 25): array
    {
        $page = max($page, 1);
        $total = Sql::table('BillingNotifications')->count();
        $rows = Sql::table('BillingNotifications as n')->leftJoin('BillingDues as d', 'd.Id', '=', 'n.DueId')
            ->select('n.*', 'd.Title as DueTitle')->orderByDesc('n.CreatedAt')->orderByDesc('n.Id')->offset(($page - 1) * $pageSize)->limit($pageSize)->get();
        $kinds = ['payment_confirmed' => 'Confirmation de paiement', 'service_suspended' => 'Suspension des services', 'service_reactivated' => 'Réactivation des services'];

        return ['items' => $rows->map(fn ($n) => [
            'id' => $n->Id, 'dueId' => $n->DueId, 'dueTitle' => $n->DueTitle, 'kind' => $n->Kind, 'kindLabel' => $kinds[$n->Kind] ?? (BillingMail::KINDS[$n->Kind]['label'] ?? $n->Kind),
            'recipient' => $n->Recipient, 'scheduledFor' => $n->ScheduledFor, 'sentAt' => Time::iso($n->SentAt), 'status' => $n->Status,
            'attempts' => (int) $n->Attempts, 'error' => $n->LastError,
        ])->all(), 'total' => $total, 'page' => $page, 'pageSize' => $pageSize];
    }
}
