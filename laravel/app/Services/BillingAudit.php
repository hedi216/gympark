<?php

namespace App\Services;

use App\Support\Db;

/** Journal of the provider module. Never receives passwords, tokens or SMTP secrets: callers pass facts only. */
final class BillingAudit
{
    public static function write(?string $actor, string $action, string $type, ?string $entity, array|string $details = []): void
    {
        Db::insert('BillingAudits', [
            'ActorUserId' => $actor, 'Action' => $action, 'EntityType' => $type, 'EntityId' => $entity,
            'Details' => is_array($details) ? Audit::json($details) : $details,
        ]);
    }
}
