<?php

namespace App\Services;

use App\Support\Db;
use App\Support\Time;
use Illuminate\Support\Facades\DB as Sql;

/**
 * The permanent Cron job (php artisan gym:billing-run). Idempotent: a repeated or overlapping run creates no duplicate,
 * and a run after a downtime sends only the reminder that is relevant today, never the missed ones in a burst.
 */
class BillingScheduler
{
    private const LOCK = 'gympark_billing_run';

    public function __construct(private ServiceGate $gate, private BillingNotifier $notifier, private BillingService $billing) {}

    /** @return array<string, mixed> */
    public function run(): array
    {
        $acquired = (int) Sql::selectOne('SELECT GET_LOCK(?, 0) AS acquired', [self::LOCK])->acquired === 1;
        if (! $acquired) {
            return ['busy' => true];
        }
        try {
            $summary = ['busy' => false];
            $queued = Db::transaction(function () use (&$summary) {
                Db::lock('billing');
                $transitions = $this->gate->reconcile(null);
                $summary['transitions'] = count($transitions);

                return $this->notifier->queueTransitions($transitions);
            });
            ServiceGate::syncSiteFlag();
            $summary['renewals'] = $this->renewals();
            $summary['queued'] = count($queued) + $this->plan(Time::today());
            $summary['delivery'] = $this->notifier->deliver();
            $summary['pruned'] = $this->prune();

            return $summary;
        } finally {
            Sql::select('SELECT RELEASE_LOCK(?)', [self::LOCK]);
        }
    }

    /** Safety net: a recently paid recurring due always has its renewal. */
    private function renewals(): int
    {
        $count = 0;
        $dues = Sql::table('BillingDues')->where('IsPaid', true)->where('IsRecurring', true)->whereNull('ArchivedAt')
            ->where('PaidAt', '>=', Time::db(Time::now()->subDays(7)))
            ->whereNotExists(fn ($q) => $q->from('BillingDues as n')->whereColumn('n.PreviousDueId', 'BillingDues.Id'))->get();
        foreach ($dues as $due) {
            Db::transaction(function () use ($due, &$count) {
                Db::lock('billing');
                $this->billing->generateNext($due, '');
                $count++;
            });
        }

        return $count;
    }

    /** Creates today's reminder rows. Public for tests, which drive the calendar with a simulated clock. */
    public function plan(string $today): int
    {
        $created = 0;
        $dues = Sql::table('BillingDues')->where('IsPaid', false)->where('RemindersEnabled', true)->whereNull('ArchivedAt')->get();
        foreach ($dues as $due) {
            $milestone = self::milestone($due, $today);
            if ($milestone !== null) {
                $created += count($this->notifier->queue($milestone['kind'], $due->Id, $milestone['date'], $today));
            }
        }

        return $created;
    }

    /**
     * The one reminder that matters today: the latest milestone already reached (ties go to the most important),
     * so a due created late, or a Cron job that missed days, never triggers the whole backlog.
     *
     * @return array{kind: string, date: string}|null
     */
    public static function milestone(object $due, string $today): ?array
    {
        $dueDay = Time::day($due->DueDate);
        $candidates = [
            ['reminder_2m', $dueDay->subMonthsNoOverflow(2)->format('Y-m-d')], ['reminder_1m', $dueDay->subMonthsNoOverflow(1)->format('Y-m-d')],
            ['reminder_14d', Time::addDays($due->DueDate, -14)], ['reminder_7d', Time::addDays($due->DueDate, -7)], ['due_today', $due->DueDate],
        ];
        for ($n = 6; $n >= 1; $n--) {
            $candidates[] = ['countdown', Time::addDays($due->DueDate, -$n)];
        }
        if ($today > $due->DueDate) {
            $candidates[] = ['overdue', $today];
        }
        if ($due->SuspensionDate !== null && ($due->SuspendApp || $due->SuspendSite)) {
            // The day the suspension takes effect, its own notice is the only message (no redundant reminder).
            if ($today === $due->SuspensionDate) {
                return null;
            }
            $candidates[] = ['suspension_warning', Time::addDays($due->SuspensionDate, -3)];
            if ($today > $due->SuspensionDate) {
                $candidates[] = ['suspended_reminder', $today];
            }
        }
        $best = null;
        foreach ($candidates as [$kind, $date]) {
            if ($date > $today) {
                continue;
            }
            $key = [$date, BillingMail::KINDS[$kind]['priority']];
            if ($best === null || $key > $best['key']) {
                $best = ['kind' => $kind, 'date' => $date, 'key' => $key];
            }
        }

        return $best === null ? null : ['kind' => $best['kind'], 'date' => $best['date']];
    }

    /** Notification history older than two years (financial dues and the audit log are never removed). */
    private function prune(): int
    {
        return Sql::table('BillingNotifications')->whereIn('Status', ['Sent', 'Failed', 'Cancelled'])
            ->where('CreatedAt', '<', Time::db(Time::now()->subYears(2)))->delete();
    }
}
