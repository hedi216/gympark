<?php

namespace App\Services;

use App\Support\ApiException;
use App\Support\Time;
use Illuminate\Support\Facades\DB as Sql;
use Illuminate\Support\Facades\Log;

/**
 * Availability of the two services, computed live from the database: a service is suspended when an operator
 * suspended it by hand, or when an unpaid due with a suspension date that has been reached targets it.
 * Nothing is deleted or modified by a suspension, and paying or editing a due lifts it at once.
 */
final class ServiceGate
{
    public const SERVICES = [
        'app' => ['label' => 'Application Gym Park', 'column' => 'SuspendApp'],
        'site' => ['label' => 'Site vitrine et visite virtuelle', 'column' => 'SuspendSite'],
    ];

    /** Dot file read by Apache (see deploy/cpanel/www.htaccess). Written and removed by the application only. */
    public const FLAG = '.service-suspended';

    public static function label(string $service): string
    {
        return self::SERVICES[$service]['label'] ?? $service;
    }

    public static function valid(string $service): bool
    {
        return isset(self::SERVICES[$service]);
    }

    private static function causes(string $service)
    {
        return Sql::table('BillingDues')->where('IsPaid', false)->whereNull('ArchivedAt')->whereNotNull('SuspensionDate')
            ->where('SuspensionDate', '<=', Time::today())->where(self::SERVICES[$service]['column'], true);
    }

    public static function isSuspended(string $service): bool
    {
        return (bool) Sql::table('ServiceStates')->where('Name', $service)->value('ManualSuspended') || self::causes($service)->exists();
    }

    /** @return array<string, bool> */
    public static function live(): array
    {
        return array_combine(array_keys(self::SERVICES), array_map(fn ($s) => self::isSuspended($s), array_keys(self::SERVICES)));
    }

    /** Full picture for the Super Admin screens. */
    public static function overview(): array
    {
        $out = [];
        foreach (array_keys(self::SERVICES) as $service) {
            $row = Sql::table('ServiceStates')->where('Name', $service)->first();
            $dues = self::causes($service)->orderBy('SuspensionDate')->get(['Id', 'Title', 'SuspensionDate']);
            $out[] = [
                'key' => $service, 'label' => self::label($service), 'suspended' => (bool) $row->ManualSuspended || $dues->isNotEmpty(),
                'manual' => (bool) $row->ManualSuspended, 'manualNote' => $row->ManualNote, 'manualSince' => Time::iso($row->ManualSince),
                'dueCauses' => $dues->map(fn ($d) => ['id' => $d->Id, 'title' => $d->Title, 'suspensionDate' => $d->SuspensionDate])->all(),
                'appliedAt' => Time::iso($row->AppliedAt),
                'includes' => $service === 'app'
                    ? ['Application web', 'Application Android', 'Application iOS', 'Accès administrateur', 'Accès employés et coachs', 'Accès adhérents']
                    : ['Site web public www.gympark.tn', 'Visite virtuelle 360°'],
            ];
        }

        return $out;
    }

    /**
     * Records every change of state since the last call (audit entry, "applied" marker) and returns them.
     * Call inside the transaction that caused the change, then syncSiteFlag() once it is committed.
     *
     * @return array<int, array{service: string, to: string, manual: bool, dueIds: string[]}>
     */
    public function reconcile(?string $actor): array
    {
        $transitions = [];
        foreach (array_keys(self::SERVICES) as $service) {
            $row = Sql::table('ServiceStates')->where('Name', $service)->lockForUpdate()->first();
            $dues = self::causes($service)->pluck('Id')->all();
            $suspended = (bool) $row->ManualSuspended || $dues !== [];
            if ($suspended === (bool) $row->Applied) {
                continue;
            }
            Sql::table('ServiceStates')->where('Name', $service)->update(['Applied' => $suspended, 'AppliedAt' => Time::stamp(), 'UpdatedAt' => Time::stamp()]);
            BillingAudit::write($actor, $suspended ? 'ServiceSuspended' : 'ServiceReactivated', 'Service', null,
                ['service' => $service, 'manual' => (bool) $row->ManualSuspended, 'dues' => $dues]);
            $transitions[] = ['service' => $service, 'to' => $suspended ? 'suspended' : 'available', 'manual' => (bool) $row->ManualSuspended, 'dueIds' => $dues];
        }

        return $transitions;
    }

    /** Manual control: reversible, confirmed by the caller and journaled. */
    public function setManual(string $service, bool $suspend, string $actor, ?string $note): void
    {
        if (! self::valid($service)) {
            throw new ApiException(404, 'Service introuvable.');
        }
        $row = Sql::table('ServiceStates')->where('Name', $service)->lockForUpdate()->first();
        if ((bool) $row->ManualSuspended === $suspend) {
            throw new ApiException(409, $suspend ? 'Ce service est déjà suspendu manuellement.' : 'Ce service n’est pas suspendu manuellement.');
        }
        Sql::table('ServiceStates')->where('Name', $service)->update($suspend
            ? ['ManualSuspended' => true, 'ManualNote' => $note, 'ManualSince' => Time::stamp(), 'ManualByUserId' => $actor, 'UpdatedAt' => Time::stamp()]
            : ['ManualSuspended' => false, 'ManualNote' => null, 'ManualSince' => null, 'ManualByUserId' => null, 'UpdatedAt' => Time::stamp()]);
        BillingAudit::write($actor, $suspend ? 'ServiceManuallySuspended' : 'ServiceManuallyResumed', 'Service', null, ['service' => $service, 'note' => $note]);
    }

    /** Creates or removes the flag file the Apache rules of the public site look for. Returns null when no site root is configured. */
    public static function syncSiteFlag(): ?bool
    {
        $root = (string) config('gym.site_root');
        if ($root === '') {
            return null;
        }
        $path = rtrim($root, '/').'/'.self::FLAG;
        $wanted = self::isSuspended('site');
        try {
            if ($wanted && ! is_file($path)) {
                if (file_put_contents($path, json_encode(['service' => 'site', 'since' => Time::iso(Time::now())]), LOCK_EX) === false) {
                    throw new \RuntimeException('write failed');
                }
            } elseif (! $wanted && is_file($path) && ! unlink($path)) {
                throw new \RuntimeException('delete failed');
            }
        } catch (\Throwable $e) {
            Log::error('Site suspension flag could not be updated', ['path' => $path, 'wanted' => $wanted]);
            BillingAudit::write(null, 'SiteFlagFailed', 'Service', null, ['wanted' => $wanted]);

            return false;
        }

        return true;
    }

    public static function siteFlagPresent(): ?bool
    {
        $root = (string) config('gym.site_root');

        return $root === '' ? null : is_file(rtrim($root, '/').'/'.self::FLAG);
    }
}
