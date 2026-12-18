<?php

namespace App\Services;

use App\Support\Db;
use App\Support\Time;

final class Audit
{
    public static function write(string $actor, string $action, string $type, string $entity, ?string $member = null, ?string $reservation = null, string $details = ''): void
    {
        Db::insert('SpinAudits', [
            'ActorUserId' => $actor, 'Action' => $action, 'EntityType' => $type, 'EntityId' => $entity,
            'MemberId' => $member, 'ReservationId' => $reservation, 'Details' => $details, 'CreatedAt' => Time::stamp(),
        ]);
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
