<?php

namespace App\Services;

use App\Support\GymConfig;
use App\Support\Money;
use App\Support\Time;

/** Builds the subject, plain text and HTML of every provider e-mail, on the shared Gym Park mail layout. */
final class BillingMail
{
    /** Tone colors on the dark Gym Park layout: information, reminder, late, suspension, confirmation. */
    private const TONES = [
        'info' => ['accent' => '#a9cf03', 'card' => '#182014', 'border' => '#46571a'],
        'reminder' => ['accent' => '#e3b341', 'card' => '#231f10', 'border' => '#6b5a1e'],
        'late' => ['accent' => '#f08a24', 'card' => '#261a0f', 'border' => '#7a4a1a'],
        'critical' => ['accent' => '#ff6b6f', 'card' => '#261213', 'border' => '#7a2a2d'],
        'success' => ['accent' => '#a9cf03', 'card' => '#182014', 'border' => '#46571a'],
    ];

    /** Higher priority wins when several reminders apply to one due on the same day. */
    public const KINDS = [
        'reminder_2m' => ['priority' => 20, 'tone' => 'reminder', 'heading' => 'Rappel : échéance dans deux mois', 'label' => 'Premier rappel'],
        'reminder_1m' => ['priority' => 30, 'tone' => 'reminder', 'heading' => 'Rappel : échéance dans un mois', 'label' => 'Deuxième rappel'],
        'reminder_14d' => ['priority' => 40, 'tone' => 'reminder', 'heading' => 'Rappel : échéance dans 14 jours', 'label' => 'Troisième rappel'],
        'reminder_7d' => ['priority' => 50, 'tone' => 'reminder', 'heading' => 'Rappel : échéance dans 7 jours', 'label' => 'Quatrième rappel'],
        'countdown' => ['priority' => 60, 'tone' => 'reminder', 'heading' => 'Rappel : échéance imminente', 'label' => 'Rappel quotidien'],
        'due_today' => ['priority' => 70, 'tone' => 'late', 'heading' => 'Rappel de paiement : échéance aujourd’hui', 'label' => 'Échéance du jour'],
        'overdue' => ['priority' => 80, 'tone' => 'late', 'heading' => 'Paiement en retard', 'label' => 'Retard de paiement'],
        'suspension_warning' => ['priority' => 90, 'tone' => 'critical', 'heading' => 'Suspension imminente des services', 'label' => 'Suspension imminente'],
        'suspended_reminder' => ['priority' => 100, 'tone' => 'critical', 'heading' => 'Services suspendus', 'label' => 'Services suspendus'],
    ];

    public static function isReminder(string $kind): bool
    {
        return isset(self::KINDS[$kind]);
    }

    public static function date(?string $date): string
    {
        return $date === null ? '' : Time::day(substr($date, 0, 10))->format('d/m/Y');
    }

    private static function services(object $due): string
    {
        $labels = [];
        foreach (ServiceGate::SERVICES as $key => $service) {
            if ($due->{$service['column']}) {
                $labels[] = $service['label'];
            }
        }

        return implode(' et ', $labels);
    }

    private static function sentence(string $kind, object $due, string $today): string
    {
        $title = "« $due->Title »";
        $amount = Money::format($due->Amount);
        $when = self::date($due->DueDate);
        $days = (int) Time::day($due->DueDate)->diffInDays(Time::day($today), false);
        $suspension = $due->SuspensionDate === null ? '' : ' Une suspension des services concernés ('.self::services($due).') est prévue le '.self::date($due->SuspensionDate).'.';

        return match ($kind) {
            'due_today' => "Votre échéance $title, d’un montant de $amount, arrive à terme aujourd’hui ($when).",
            'overdue' => "Votre échéance $title, d’un montant de $amount, est dépassée depuis le $when ($days jour".($days > 1 ? 's' : '').' de retard).'.$suspension,
            'suspension_warning' => "Sans régularisation de votre paiement relatif à $title ($amount), l’accès aux services concernés (".self::services($due).') sera suspendu le '.self::date($due->SuspensionDate).'.',
            'suspended_reminder' => 'Les services suivants sont actuellement suspendus : '.self::services($due).". Cette suspension fait suite au non-règlement de $title ($amount, échéance du $when).",
            default => "Votre échéance $title, d’un montant de $amount, est prévue le $when.".($due->SuspensionDate === null ? '' : $suspension),
        };
    }

    private static function card(string $kind, object $due, string $today): array
    {
        $rows = [['Objet', $due->Title], ['Montant', Money::format($due->Amount)], ['Date limite de paiement', self::date($due->DueDate)]];
        if ($due->SuspensionDate !== null && ($due->SuspendApp || $due->SuspendSite)) {
            $rows[] = ['Suspension prévue le', self::date($due->SuspensionDate).' — '.self::services($due)];
        }
        $days = (int) Time::day($today)->diffInDays(Time::day($due->DueDate), false);
        $label = self::KINDS[$kind]['label'];
        if ($kind === 'countdown') {
            $label .= " · J-$days";
        }

        return ['label' => $label, 'rows' => $rows];
    }

    /**
     * One message per recipient and day: when several reminders apply, the most important leads and nothing is repeated.
     *
     * @param  array<int, array{kind: string, due: object}>  $items
     * @return array{subject: string, text: string, html: string}
     */
    public function digest(array $items, string $today): array
    {
        usort($items, fn ($a, $b) => [self::KINDS[$b['kind']]['priority'], $a['due']->DueDate] <=> [self::KINDS[$a['kind']]['priority'], $b['due']->DueDate]);
        $top = self::KINDS[$items[0]['kind']];
        $single = count($items) === 1;
        $heading = $single ? $top['heading'] : ($top['tone'] === 'critical' ? 'Suspension des services : action requise' : 'Plusieurs échéances nécessitent votre attention');
        $sentences = array_map(fn ($i) => self::sentence($i['kind'], $i['due'], $today), $items);
        $intro = "Bonjour,\n".($single ? $sentences[0] : 'Voici l’état de vos échéances au '.self::date($today).'.');
        $cards = array_map(fn ($i) => self::card($i['kind'], $i['due'], $today), $items);
        $paragraphs = array_merge($single ? [] : $sentences, ['Si vous avez déjà réglé cette échéance, merci d’en informer votre prestataire Comeleon Studio. Pour toute question, veuillez le contacter.']);

        return $this->compose($top['tone'], 'Gym Park — '.$heading, $heading, $top['label'], $intro, $cards, $paragraphs);
    }

    /** @return array{subject: string, text: string, html: string} */
    public function paymentConfirmed(object $due, array $payload): array
    {
        $rows = [['Objet', $due->Title], ['Montant', Money::format($due->Amount)], ['Date limite de paiement', self::date($due->DueDate)],
            ['Date de paiement', self::date($payload['paidOn'] ?? null)], ['Statut', 'Payé']];
        if (! empty($payload['nextDueDate'])) {
            $rows[] = ['Prochaine date de renouvellement', self::date($payload['nextDueDate'])];
        }
        $paragraphs = ['Votre paiement a bien été enregistré. Les rappels associés à cette échéance sont désormais désactivés.'];
        if (! empty($payload['reactivated'])) {
            $paragraphs[] = 'Les services suivants ont été réactivés : '.implode(' et ', array_map([ServiceGate::class, 'label'], $payload['reactivated'])).'.';
        }
        $paragraphs[] = 'Nous vous remercions pour votre confiance.';

        return $this->compose('success', 'Gym Park — Confirmation de paiement', 'Paiement enregistré', 'Confirmation de paiement',
            "Bonjour,\nNous vous confirmons l’enregistrement de votre paiement relatif à « $due->Title ».", [['label' => 'Paiement enregistré', 'rows' => $rows]], $paragraphs);
    }

    /** @return array{subject: string, text: string, html: string} */
    public function serviceEvent(bool $suspended, array $payload): array
    {
        $labels = array_map([ServiceGate::class, 'label'], $payload['services'] ?? []);
        $rows = [['Services', implode(' et ', $labels)], ['Date', self::date($payload['on'] ?? null)]];
        $heading = $suspended ? 'Services suspendus' : 'Services réactivés';
        $paragraphs = $suspended
            ? ['Toutes les données sont conservées. Les services seront rétablis dès la régularisation de votre situation auprès de votre prestataire Comeleon Studio.']
            : ['Vos services sont de nouveau disponibles. Toutes les données ont été conservées.'];

        return $this->compose($suspended ? 'critical' : 'success', "Gym Park — $heading", $heading, $suspended ? 'Suspension des services' : 'Réactivation des services',
            $suspended ? "Bonjour,\nLes services suivants viennent d’être suspendus." : "Bonjour,\nLes services suivants viennent d’être réactivés.",
            [['label' => $suspended ? 'Suspension' : 'Réactivation', 'rows' => $rows]], $paragraphs);
    }

    private function compose(string $tone, string $subject, string $heading, string $eyebrow, string $intro, array $cards, array $paragraphs): array
    {
        $colors = self::TONES[$tone];
        $club = GymConfig::data();
        $url = rtrim((string) (config('gym.public_url') ?: config('app.url')), '/');
        $html = view('emails.billing', [
            'url' => $url, 'club' => $club, 'accent' => $colors['accent'], 'tone' => $colors, 'subject' => $subject, 'preheader' => $heading,
            'eyebrow' => $eyebrow, 'heading' => $heading, 'intro' => $intro, 'cards' => $cards, 'paragraphs' => $paragraphs,
        ])->render();
        $text = $intro."\n\n";
        foreach ($cards as $card) {
            $text .= mb_strtoupper($card['label'])."\n";
            foreach ($card['rows'] as [$name, $value]) {
                $text .= "$name : $value\n";
            }
            $text .= "\n";
        }
        $text .= implode("\n\n", $paragraphs)."\n\nCordialement,\nComeleon Studio";

        return ['subject' => $subject, 'text' => $text, 'html' => $html];
    }
}
