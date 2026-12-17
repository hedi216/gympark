<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Super Admin module (provider billing and service control). Additive only: no existing table is touched.
 * Amounts are DECIMAL(12,3) in TND; instants are UTC DATETIME(6); due and suspension dates are calendar DATEs
 * read in the Africa/Tunis time zone. Compatible with MariaDB 10.3 (CHECK constraints, no generated columns).
 */
return new class extends Migration
{
    public function up(): void
    {
        // The provider account has neither a member nor a staff profile: widen the role/profile rule (nothing else changes).
        DB::statement('ALTER TABLE `UserAccounts` DROP CONSTRAINT `CK_UserAccounts_RoleProfile`');
        DB::statement("ALTER TABLE `UserAccounts` ADD CONSTRAINT `CK_UserAccounts_RoleProfile` CHECK ((`Role` = 'MEMBER' AND `MemberId` IS NOT NULL AND `StaffUserId` IS NULL) OR (`Role` IN ('ADMIN', 'EMPLOYEE') AND `StaffUserId` IS NOT NULL AND `MemberId` IS NULL) OR (`Role` = 'SUPER_ADMIN' AND `MemberId` IS NULL AND `StaffUserId` IS NULL))");

        $this->table('BillingDues', function (Blueprint $t) {
            $t->string('Title', 200);
            $t->decimal('Amount', 12, 3);
            $t->date('DueDate');
            $t->date('SuspensionDate')->nullable();
            $t->boolean('IsPaid')->default(false);
            $t->dateTime('PaidAt', 6)->nullable();
            $t->boolean('ShowBanner')->default(true);
            $t->boolean('RemindersEnabled')->default(true);
            $t->boolean('IsRecurring')->default(false);
            $t->boolean('SuspendApp')->default(false);
            $t->boolean('SuspendSite')->default(false);
            $t->dateTime('ArchivedAt', 6)->nullable();
            // The yearly due generated from a paid recurring one: unique, so a due can never be renewed twice.
            $t->string('PreviousDueId', 36)->nullable()->unique();
            $t->string('CreatedByUserId', 36)->nullable();
            $t->string('UpdatedByUserId', 36)->nullable();
            $t->index(['IsPaid', 'ArchivedAt', 'DueDate'], 'IX_BillingDues_Open');
            $t->foreign('PreviousDueId')->references('Id')->on('BillingDues')->restrictOnDelete();
            $t->foreign('CreatedByUserId')->references('Id')->on('UserAccounts')->restrictOnDelete();
            $t->foreign('UpdatedByUserId')->references('Id')->on('UserAccounts')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE `BillingDues` ADD CONSTRAINT `CK_BillingDues_Amount` CHECK (`Amount` > 0)');
        DB::statement('ALTER TABLE `BillingDues` ADD CONSTRAINT `CK_BillingDues_Suspension` CHECK (`SuspensionDate` IS NULL OR `SuspensionDate` >= `DueDate`)');
        DB::statement('ALTER TABLE `BillingDues` ADD CONSTRAINT `CK_BillingDues_Paid` CHECK (`IsPaid` = 0 OR `PaidAt` IS NOT NULL)');

        // One row per service. "Applied" is the last state announced by reconcile(); enforcement itself is computed live.
        Schema::create('ServiceStates', function (Blueprint $t) {
            $t->string('Name', 16)->primary();
            $t->boolean('ManualSuspended')->default(false);
            $t->string('ManualNote', 200)->nullable();
            $t->dateTime('ManualSince', 6)->nullable();
            $t->string('ManualByUserId', 36)->nullable();
            $t->boolean('Applied')->default(false);
            $t->dateTime('AppliedAt', 6)->nullable();
            $t->dateTime('UpdatedAt', 6)->nullable();
            $t->foreign('ManualByUserId')->references('Id')->on('UserAccounts')->restrictOnDelete();
        });
        DB::table('ServiceStates')->insert([['Name' => 'app'], ['Name' => 'site']]);

        $this->table('BillingRecipients', function (Blueprint $t) {
            $t->string('Email', 254);
            $t->string('NormalizedEmail', 254)->unique();
            $t->boolean('IsActive')->default(true);
            $t->string('CreatedByUserId', 36)->nullable();
            $t->foreign('CreatedByUserId')->references('Id')->on('UserAccounts')->restrictOnDelete();
        });

        $this->table('BillingNotifications', function (Blueprint $t) {
            $t->string('DueId', 36)->nullable()->index();
            $t->string('Kind', 40);
            $t->string('Recipient', 254);
            $t->date('ScheduledFor');
            $t->string('Status', 12)->default('Pending');
            $t->unsignedSmallInteger('Attempts')->default(0);
            $t->dateTime('NextAttemptAt', 6)->nullable();
            $t->dateTime('SentAt', 6)->nullable();
            $t->string('LastError', 300)->nullable();
            // sha1 of due, kind, day and recipient: a repeated Cron run can never queue the same message twice.
            $t->char('DedupeKey', 40)->unique();
            $t->text('Payload')->nullable();
            $t->index(['Status', 'NextAttemptAt'], 'IX_BillingNotifications_Queue');
            $t->index('CreatedAt', 'IX_BillingNotifications_Created');
            $t->foreign('DueId')->references('Id')->on('BillingDues')->restrictOnDelete();
        });

        $this->table('BillingAudits', function (Blueprint $t) {
            $t->string('ActorUserId', 36)->nullable();
            $t->string('Action', 60);
            $t->string('EntityType', 30);
            $t->string('EntityId', 36)->nullable();
            $t->text('Details');
            $t->index('CreatedAt', 'IX_BillingAudits_Created');
            $t->foreign('ActorUserId')->references('Id')->on('UserAccounts')->restrictOnDelete();
        });

        DB::table('AppLocks')->insert(['Name' => 'billing']);
    }

    public function down(): void
    {
        // Deliberately not reversible: dropping these tables would erase the financial history. Restore a backup instead.
    }

    private function table(string $name, Closure $columns): void
    {
        Schema::create($name, function (Blueprint $t) use ($columns) {
            $t->string('Id', 36)->primary();
            $t->dateTime('CreatedAt', 6);
            $t->dateTime('UpdatedAt', 6)->nullable();
            $columns($t);
        });
    }
};
