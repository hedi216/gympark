<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB as Facade;

final class Db
{
    /** Retries deadlocks / serialization failures, which row locking can produce under concurrency. */
    public static function transaction(Closure $work): mixed
    {
        return Facade::transaction($work, 4);
    }

    /** Transaction-scoped named lock (released on commit or rollback). */
    public static function lock(string $name): void
    {
        Facade::table('AppLocks')->where('Name', $name)->lockForUpdate()->first();
    }

    /** Insert with the common entity columns; returns the complete row. */
    public static function insert(string $table, array $values): object
    {
        $row = $values + ['Id' => Guid::create(), 'CreatedAt' => Time::stamp(), 'UpdatedAt' => null];
        Facade::table($table)->insert($row);

        return (object) $row;
    }
}
