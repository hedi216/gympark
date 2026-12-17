<?php

namespace App\Services;

use App\Support\Db;
use App\Support\Guid;
use App\Support\Str;
use App\Support\Time;
use Illuminate\Support\Facades\DB as Sql;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Queue and delivery of the provider e-mails. Every message goes to one recipient only, through the existing
 * No-Reply SMTP configuration. A failed delivery is recorded and retried later; it never undoes a business operation.
 */
class BillingNotifier
{
    private const MAX_ATTEMPTS = 5;

    /** Minutes to wait after the Nth failed attempt. */
    private const BACKOFF = [15, 60, 240, 720];

    public function __construct(private BillingMail $mail) {}

    /** @return string[] active recipient e-mail addresses */
    public static function recipients(): array
    {
        return Sql::table('BillingRecipients')->where('IsActive', true)->orderBy('CreatedAt')->pluck('Email')->all();
    }

    /**
     * Queues one message per active recipient. A repeated call with the same key creates nothing.
     *
     * @return string[] ids of the created rows
     */
    public function queue(string $kind, ?string $dueId, string $dedupeDay, string $scheduledFor, array $payload = [], string $discriminator = ''): array
    {
        $ids = [];
        foreach (self::recipients() as $recipient) {
            $key = sha1(implode('|', [$dueId ?? '-', $kind, $dedupeDay, strtolower($recipient), $discriminator]));
            $row = ['Id' => Guid::create(), 'CreatedAt' => Time::stamp(), 'DueId' => $dueId, 'Kind' => $kind, 'Recipient' => $recipient,
                'ScheduledFor' => $scheduledFor, 'Status' => 'Pending', 'Attempts' => 0, 'DedupeKey' => $key,
                'Payload' => $payload === [] ? null : Audit::json($payload)];
            if (Sql::table('BillingNotifications')->insertOrIgnore($row) === 1) {
                $ids[] = $row['Id'];
            }
        }

        return $ids;
    }

    /** Suspension and reactivation notices for the given state changes (one message per recipient and direction). */
    public function queueTransitions(array $transitions): array
    {
        $ids = [];
        foreach (['suspended' => 'service_suspended', 'available' => 'service_reactivated'] as $to => $kind) {
            $services = array_values(array_map(fn ($t) => $t['service'], array_filter($transitions, fn ($t) => $t['to'] === $to)));
            if ($services !== []) {
                $ids = array_merge($ids, $this->queue($kind, null, Time::today(), Time::today(), ['services' => $services, 'on' => Time::today()], Guid::create()));
            }
        }

        return $ids;
    }

    public static function ready(): bool
    {
        if (config('mail.default') !== 'smtp') {
            return true;
        }

        return ! Str::blank(config('mail.mailers.smtp.host')) && ! Str::blank(config('mail.from.address'));
    }

    /**
     * Sends what is due. Rows are claimed atomically first, so concurrent runs never send a message twice.
     *
     * @param  string[]|null  $only  restrict to these notification ids
     * @return array{sent: int, failed: int, cancelled: int}
     */
    public function deliver(?array $only = null, int $limit = 200): array
    {
        $summary = ['sent' => 0, 'failed' => 0, 'cancelled' => 0];
        $now = Time::stamp();
        $query = Sql::table('BillingNotifications')->where('Status', 'Pending')->where('Attempts', '<', self::MAX_ATTEMPTS)
            ->where(fn ($q) => $q->whereNull('NextAttemptAt')->orWhere('NextAttemptAt', '<=', $now))
            ->when($only !== null, fn ($q) => $q->whereIn('Id', $only))->orderBy('CreatedAt')->limit($limit);
        $claimed = [];
        foreach ($query->get() as $row) {
            $won = Sql::table('BillingNotifications')->where('Id', $row->Id)->where('Status', 'Pending')->where('Attempts', $row->Attempts)
                ->update(['Attempts' => $row->Attempts + 1, 'NextAttemptAt' => Time::db(Time::now()->addMinutes(10)), 'UpdatedAt' => $now]);
            if ($won === 1) {
                $row->Attempts++;
                $claimed[] = $row;
            }
        }
        $today = Time::today();
        $digests = [];
        foreach ($claimed as $row) {
            if (BillingMail::isReminder($row->Kind)) {
                $due = Sql::table('BillingDues')->where('Id', $row->DueId)->first();
                if ($due === null || $due->IsPaid || $due->ArchivedAt !== null || ! $due->RemindersEnabled) {
                    $this->close($row, 'Cancelled', 'Échéance payée, archivée ou sans rappel : message annulé.');
                    $summary['cancelled']++;

                    continue;
                }
                $digests[$row->Recipient.'|'.$row->ScheduledFor][] = ['row' => $row, 'kind' => $row->Kind, 'due' => $due];

                continue;
            }
            $this->send([$row], $row->Recipient, $this->event($row), $summary);
        }
        foreach ($digests as $items) {
            $this->send(array_column($items, 'row'), $items[0]['row']->Recipient,
                fn () => $this->mail->digest(array_map(fn ($i) => ['kind' => $i['kind'], 'due' => $i['due']], $items), $today), $summary);
        }

        return $summary;
    }

    private function event(object $row): \Closure
    {
        $payload = json_decode((string) $row->Payload, true) ?: [];

        return match ($row->Kind) {
            'payment_confirmed' => fn () => $this->mail->paymentConfirmed(Sql::table('BillingDues')->where('Id', $row->DueId)->first(), $payload),
            'service_suspended' => fn () => $this->mail->serviceEvent(true, $payload),
            default => fn () => $this->mail->serviceEvent(false, $payload),
        };
    }

    private function send(array $rows, string $recipient, \Closure $build, array &$summary): void
    {
        try {
            if (! self::ready()) {
                throw new \RuntimeException('Le serveur SMTP n’est pas configuré.');
            }
            $message = $build();
            Mail::send([], [], fn ($m) => $m->to($recipient)->subject($message['subject'])->text($message['text'])->html($message['html']));
        } catch (\Throwable $e) {
            report($e);
            foreach ($rows as $row) {
                $this->fail($row, $e);
                $summary['failed']++;
            }

            return;
        }
        foreach ($rows as $row) {
            Sql::table('BillingNotifications')->where('Id', $row->Id)
                ->update(['Status' => 'Sent', 'SentAt' => Time::stamp(), 'NextAttemptAt' => null, 'LastError' => null, 'UpdatedAt' => Time::stamp()]);
            $summary['sent']++;
        }
    }

    private function fail(object $row, \Throwable $e): void
    {
        $exhausted = $row->Attempts >= self::MAX_ATTEMPTS;
        $wait = self::BACKOFF[min($row->Attempts, count(self::BACKOFF)) - 1];
        // Only the class and a trimmed message: never a stack trace, credentials or the message body.
        $error = mb_substr(class_basename($e).' : '.preg_replace('/\s+/', ' ', $e->getMessage()), 0, 300);
        Sql::table('BillingNotifications')->where('Id', $row->Id)->update([
            'Status' => $exhausted ? 'Failed' : 'Pending', 'NextAttemptAt' => $exhausted ? null : Time::db(Time::now()->addMinutes($wait)),
            'LastError' => $error, 'UpdatedAt' => Time::stamp(),
        ]);
        Log::warning('Billing e-mail not delivered', ['notification' => $row->Id, 'kind' => $row->Kind, 'attempt' => $row->Attempts]);
    }

    private function close(object $row, string $status, string $reason): void
    {
        Sql::table('BillingNotifications')->where('Id', $row->Id)->update(['Status' => $status, 'NextAttemptAt' => null, 'LastError' => $reason, 'UpdatedAt' => Time::stamp()]);
    }
}
