<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The database itself must refuse inconsistent rows, on every supported server version. */
class SchemaIntegrityTest extends TestCase
{
    private const ID = '11111111-1111-1111-1111-111111111111';

    /** Inserts a row with neutral values, foreign keys aside (they are covered by their own test). */
    private function insert(string $table, array $values): void
    {
        $columns = DB::select('SELECT COLUMN_NAME AS name, DATA_TYPE AS type, EXTRA AS extra FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = ?', [$table, 'NO']);
        $row = [];
        foreach ($columns as $column) {
            if (str_contains(strtoupper($column->extra), 'VIRTUAL')) {
                continue;
            }
            $row[$column->name] = match ($column->type) {
                'int', 'bigint', 'tinyint', 'decimal' => 1,
                'datetime' => '2026-01-01 10:00:00',
                'date' => '2026-01-01',
                'time' => '10:00:00',
                'json', 'longtext' => '[]',
                default => 'x',
            };
        }
        Schema::withoutForeignKeyConstraints(fn () => DB::table($table)->insert($values + $row));
    }

    private function assertRefused(callable $write, string $what): void
    {
        try {
            $write();
        } catch (QueryException $e) {
            $this->assertContains((string) $e->errorInfo[0], ['23000', 'HY000'], "$what: ".$e->getMessage());

            return;
        }
        $this->fail("The database accepted: $what");
    }

    public function test_json_columns_only_accept_json_documents(): void
    {
        foreach (['MembershipPlans' => 'Benefits', 'Rewards' => 'AllowedLevels', 'Challenges' => 'EligibleLevels', 'Promotions' => 'EligiblePlanIds'] as $table => $column) {
            try {
                $this->insert($table, ['Id' => self::ID, $column => 'not json']);
                $this->fail("$table.$column accepted text that is not JSON.");
            } catch (QueryException) {
                $this->assertSame(0, DB::table($table)->where('Id', self::ID)->count());
            }
            $this->insert($table, ['Id' => self::ID, $column => '["a"]']);
            $this->assertSame(1, DB::table($table)->where('Id', self::ID)->count());
        }
    }

    public function test_check_constraints_are_enforced(): void
    {
        $this->assertRefused(fn () => DB::table('UserAccounts')->update(['Role' => 'MEMBER']), 'account role without matching profile');
        $this->assertRefused(fn () => DB::table('SpinPolicies')->update(['SanctionThreshold' => 0]), 'zero sanction threshold');
        $this->assertRefused(fn () => DB::table('PublicPricingSettings')->update(['Percentage' => 101]), 'percentage above 100');
        $this->assertRefused(fn () => DB::table('PublicPrices')->update(['StandardPrice' => -1]), 'negative price');
        $this->assertRefused(fn () => $this->insert('ClassSessions', ['Id' => self::ID, 'Capacity' => 1, 'BookedCount' => 2]), 'overbooked class');
        $this->assertRefused(fn () => $this->insert('SpinLayoutBikes', ['Row' => -1]), 'negative position');
        $this->assertRefused(fn () => $this->insert('SpinSessions', ['Id' => self::ID, 'StartsAt' => '2026-01-01 11:00:00', 'EndsAt' => '2026-01-01 10:00:00']), 'session ending before it starts');
        $this->assertRefused(fn () => $this->insert('SpinReservations', ['Id' => self::ID, 'Status' => 'Unknown']), 'unknown reservation status');
        $this->assertRefused(fn () => $this->insert('SpinMemberCounters', ['TotalAbsences' => 1, 'SanctionAbsences' => 2]), 'more sanctioned than total absences');
    }

    public function test_only_one_active_reservation_per_bike_and_member_and_references_must_exist(): void
    {
        $booking = fn (string $id, string $member, string $bike, string $status = 'Confirmed') => $this->insert('SpinReservations',
            ['Id' => $id, 'SessionId' => self::ID, 'MemberId' => $member, 'BikeId' => $bike, 'Status' => $status]);
        $booking('a', 'member-1', 'bike-1', 'Cancelled');
        $booking('b', 'member-1', 'bike-1');
        $this->assertRefused(fn () => $booking('c', 'member-2', 'bike-1'), 'same bike twice');
        $this->assertRefused(fn () => $booking('d', 'member-1', 'bike-2'), 'two bikes for one member');
        $this->assertRefused(fn () => DB::table('SpinReservations')->where('Id', 'a')->update(['Status' => 'Confirmed']), 'reviving a cancelled booking of a taken bike');
        $this->assertRefused(fn () => DB::table('AuthSessions')->insert(['Id' => self::ID, 'CreatedAt' => '2026-01-01 00:00:00', 'UserAccountId' => 'missing', 'ExpiresAt' => '2026-01-01 00:00:00']), 'session of an unknown account');
    }
}
