<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Faithful MySQL / MariaDB equivalent of the PostgreSQL model produced by the EF Core migrations.
 * Table and column names are identical. Instants are UTC DATETIME(6), UUIDs are VARCHAR(36),
 * enums keep their integer values and PostgreSQL arrays become JSON documents.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->table('Members', function (Blueprint $t) {
            $t->string('MemberNumber', 64)->unique();
            $t->string('FirstName', 255);
            $t->string('LastName', 255);
            $t->string('Email', 254)->unique();
            $t->string('Phone', 255);
            $t->text('PasswordHash');
            $t->date('DateOfBirth')->nullable();
            $t->text('PhotoUrl')->nullable();
            $t->string('ReferralCode', 64)->unique();
            $this->uuid($t, 'ReferredByMemberId')->nullable();
            $t->integer('Level');
            $t->boolean('IsSuspended');
            $t->string('PreferredLanguage', 16);
            $t->boolean('MarketingConsent');
            $t->boolean('HallOfFameVisible');
        });

        $this->table('StaffUsers', function (Blueprint $t) {
            $t->string('FirstName', 255);
            $t->string('LastName', 255);
            $t->string('Email', 254);
            $t->text('PasswordHash');
            $t->integer('Role');
            $t->boolean('Active');
        });

        $this->table('UserAccounts', function (Blueprint $t) {
            $t->string('Email', 254);
            $t->string('NormalizedEmail', 254)->unique();
            $t->text('PasswordHash');
            $t->string('Role', 16)->index();
            $t->boolean('MustChangePassword');
            $t->boolean('IsActive');
            $t->integer('SessionVersion');
            $t->integer('FailedLoginAttempts');
            $this->instant($t, 'LockedUntil')->nullable();
            $this->instant($t, 'LastLoginAt')->nullable();
            $this->uuid($t, 'MemberId')->nullable()->unique();
            $this->uuid($t, 'StaffUserId')->nullable()->unique();
            $this->uuid($t, 'CreatedByUserId')->nullable();
            $this->uuid($t, 'UpdatedByUserId')->nullable();
            $t->string('Phone', 255)->default('');
            $this->instant($t, 'TemporaryPasswordExpiresAt')->nullable();
            $t->string('Username', 100)->default('')->unique();
            $t->text('SearchText');
            $this->restrict($t, 'MemberId', 'Members');
            $this->restrict($t, 'StaffUserId', 'StaffUsers');
        });
        $this->userReferences('UserAccounts');

        $this->table('AuthSessions', function (Blueprint $t) {
            $this->uuid($t, 'UserAccountId');
            $t->integer('Version');
            $this->instant($t, 'ExpiresAt')->index();
            $this->instant($t, 'RevokedAt')->nullable();
            $this->restrict($t, 'UserAccountId', 'UserAccounts');
        });

        $this->table('Courses', function (Blueprint $t) {
            $t->string('Name', 150);
            $t->text('Description');
            $t->text('Category');
            $t->text('CoachName')->nullable();
            $t->integer('DefaultDurationMinutes');
            $t->integer('DefaultCapacity');
            $t->boolean('ReservationRequired');
            $t->boolean('WomenOnly');
            $t->boolean('Active');
            $t->boolean('PubliclyVisible');
            $t->text('ImageUrl')->nullable();
            $t->text('Notes')->nullable();
            $this->uuid($t, 'CreatedByUserId');
            $this->uuid($t, 'UpdatedByUserId')->nullable();
        });
        $this->userReferences('Courses');

        $this->table('ClassSeries', function (Blueprint $t) {
            $this->uuid($t, 'CourseId');
            $t->date('StartDate');
            $t->date('EndDate')->nullable();
            $t->date('AppliesFrom');
            $t->string('Recurrence', 16);
            $t->string('Weekdays', 32);
            $t->time('StartTime', 6);
            $t->integer('DurationMinutes');
            $t->integer('Capacity');
            $t->boolean('Active');
            $this->uuid($t, 'CreatedByUserId');
            $this->uuid($t, 'UpdatedByUserId')->nullable();
            $this->restrict($t, 'CourseId', 'Courses');
        });
        $this->userReferences('ClassSeries');

        $this->table('ClassSessions', function (Blueprint $t) {
            $this->uuid($t, 'CourseId');
            $this->uuid($t, 'SeriesId');
            $t->date('OccurrenceDate');
            $this->instant($t, 'StartsAt')->index();
            $this->instant($t, 'EndsAt');
            $t->integer('Capacity');
            $t->integer('BookedCount');
            $t->string('Status', 16);
            $t->text('CoachOverride')->nullable();
            $t->text('NotesOverride')->nullable();
            $t->boolean('IsOverride');
            $this->instant($t, 'CancelledAt')->nullable();
            $this->uuid($t, 'CreatedByUserId');
            $this->uuid($t, 'UpdatedByUserId')->nullable();
            $t->unique(['SeriesId', 'OccurrenceDate']);
            $this->restrict($t, 'CourseId', 'Courses');
            $this->restrict($t, 'SeriesId', 'ClassSeries');
        });
        $this->userReferences('ClassSessions');

        $this->table('ClassReservations', function (Blueprint $t) {
            $this->uuid($t, 'ClassSessionId');
            $this->uuid($t, 'MemberId')->index();
            $t->string('Status', 16);
            $this->instant($t, 'CancelledAt')->nullable();
            $this->uuid($t, 'CreatedByUserId');
            $this->uuid($t, 'UpdatedByUserId')->nullable();
            $t->text('Notes')->nullable();
            $t->unique(['ClassSessionId', 'MemberId']);
            $this->restrict($t, 'ClassSessionId', 'ClassSessions');
            $this->restrict($t, 'MemberId', 'Members');
        });
        $this->userReferences('ClassReservations');

        $this->table('MembershipPlans', function (Blueprint $t) {
            $t->string('Name', 255);
            $t->text('Description');
            $t->integer('DurationDays');
            $t->decimal('Price', 10, 3);
            $t->decimal('DiscountPrice', 10, 3)->nullable();
            $t->integer('PauseDaysAllowed');
            $t->integer('GuestPasses');
            $t->integer('LoyaltyPointsAwarded');
            $t->boolean('Recommended');
            $t->boolean('AvailableOnline');
            $t->boolean('Visible');
            $this->instant($t, 'AvailableFrom')->nullable();
            $this->instant($t, 'AvailableUntil')->nullable();
            $t->json('Benefits');
            $t->time('AccessEndTime', 6)->nullable();
            $t->string('AccessMode', 32)->default('');
            $t->time('AccessStartTime', 6)->nullable();
            $t->string('CatalogCode', 100)->nullable()->unique();
            $t->integer('DurationMonths')->nullable();
            $t->integer('SessionLimit')->nullable();
        });

        $this->table('Subscriptions', function (Blueprint $t) {
            $this->uuid($t, 'MemberId');
            $this->uuid($t, 'MembershipPlanId');
            $t->date('StartDate');
            $t->date('EndDate');
            $t->integer('Status');
            $t->decimal('AmountPaid', 10, 3);
            $t->integer('PointsEarned');
            $t->integer('PauseDaysUsed');
            $t->boolean('AutoRenew');
            $this->cascade($t, 'MemberId', 'Members');
            $this->cascade($t, 'MembershipPlanId', 'MembershipPlans');
        });

        $this->table('PauseRequests', function (Blueprint $t) {
            $this->uuid($t, 'SubscriptionId');
            $t->date('PauseStartDate');
            $t->date('ResumeDate');
            $t->integer('DaysRequested');
            $t->integer('Status');
            $t->text('StaffNote')->nullable();
            $this->cascade($t, 'SubscriptionId', 'Subscriptions');
        });

        $this->table('Payments', function (Blueprint $t) {
            $this->uuid($t, 'MemberId');
            $this->uuid($t, 'SubscriptionId')->nullable();
            $t->decimal('Amount', 10, 3);
            $t->string('Currency', 8);
            $t->string('Method', 80);
            $t->text('GatewayReference')->nullable();
            $t->integer('Status');
            $t->text('PromoCode')->nullable();
            $t->decimal('DiscountApplied', 10, 3);
            $t->text('InvoiceUrl')->nullable();
            $this->cascade($t, 'MemberId', 'Members');
            $t->foreign('SubscriptionId')->references('Id')->on('Subscriptions');
        });

        $this->table('CheckIns', function (Blueprint $t) {
            $this->uuid($t, 'MemberId');
            $this->instant($t, 'CheckedInAt');
            $t->text('CheckedInByStaffId')->nullable();
            $t->boolean('WasManualOverride');
            $this->cascade($t, 'MemberId', 'Members');
        });

        $this->table('AccessAttempts', function (Blueprint $t) {
            $this->uuid($t, 'MemberId')->nullable();
            $t->boolean('Granted');
            $t->text('DenialReason')->nullable();
            $this->instant($t, 'AttemptedAt');
        });

        $this->table('LoyaltyAccounts', function (Blueprint $t) {
            $this->uuid($t, 'MemberId')->unique();
            $t->integer('PointsBalance');
            $t->integer('LifetimePointsEarned');
            $this->cascade($t, 'MemberId', 'Members');
        });

        $this->table('PointTransactions', function (Blueprint $t) {
            $this->uuid($t, 'LoyaltyAccountId');
            $t->integer('Points');
            $t->text('Reason');
            $t->text('RelatedEntityType')->nullable();
            $this->uuid($t, 'RelatedEntityId')->nullable();
            $this->cascade($t, 'LoyaltyAccountId', 'LoyaltyAccounts');
        });

        $this->table('Rewards', function (Blueprint $t) {
            $t->text('Name');
            $t->text('Description');
            $t->text('ImageUrl')->nullable();
            $t->text('Category');
            $t->integer('PointsCost');
            $t->integer('Stock')->nullable();
            $t->json('AllowedLevels');
            $t->integer('RedemptionLimitPerMember')->nullable();
            $this->instant($t, 'AvailableFrom')->nullable();
            $this->instant($t, 'AvailableUntil')->nullable();
            $t->boolean('Active');
        });

        $this->table('RewardRedemptions', function (Blueprint $t) {
            $this->uuid($t, 'MemberId');
            $this->uuid($t, 'RewardId');
            $t->integer('PointsSpent');
            $t->text('VoucherCode');
            $t->boolean('Redeemed');
            $this->cascade($t, 'MemberId', 'Members');
            $this->cascade($t, 'RewardId', 'Rewards');
        });

        $this->table('Referrals', function (Blueprint $t) {
            $this->uuid($t, 'ReferrerMemberId');
            $this->uuid($t, 'ReferredMemberId')->nullable();
            $t->text('ReferredEmail')->nullable();
            $t->text('ReferredPhone')->nullable();
            $t->integer('Status');
            $t->integer('PointsAwarded');
            $this->instant($t, 'ValidatedAt')->nullable();
            $this->cascade($t, 'ReferrerMemberId', 'Members');
            $t->foreign('ReferredMemberId')->references('Id')->on('Members');
        });

        $this->table('Achievements', function (Blueprint $t) {
            $t->text('Name');
            $t->text('Description');
            $t->text('IconUrl')->nullable();
            $t->text('TriggerType');
            $t->integer('TriggerValue');
        });

        $this->table('MemberAchievements', function (Blueprint $t) {
            $this->uuid($t, 'MemberId');
            $this->uuid($t, 'AchievementId');
            $this->instant($t, 'UnlockedAt');
            $this->cascade($t, 'MemberId', 'Members');
            $this->cascade($t, 'AchievementId', 'Achievements');
        });

        $this->table('Challenges', function (Blueprint $t) {
            $t->text('Name');
            $t->text('Description');
            $t->date('StartDate');
            $t->date('EndDate');
            $t->text('GoalType');
            $t->integer('GoalAmount');
            $t->integer('RewardPoints');
            $t->json('EligibleLevels');
            $t->boolean('Visible');
        });

        $this->table('ChallengeProgressEntries', function (Blueprint $t) {
            $this->uuid($t, 'ChallengeId');
            $this->uuid($t, 'MemberId');
            $t->integer('CurrentValue');
            $t->integer('Status');
            $this->instant($t, 'CompletedAt')->nullable();
            $this->cascade($t, 'ChallengeId', 'Challenges');
            $this->cascade($t, 'MemberId', 'Members');
        });

        $this->table('Announcements', function (Blueprint $t) {
            $t->text('Title');
            $t->text('Message');
            $t->text('ImageUrl')->nullable();
            $t->text('Audience');
            $t->integer('Priority');
            $this->instant($t, 'PublishAt');
            $this->instant($t, 'ExpiresAt')->nullable();
        });

        $this->table('Promotions', function (Blueprint $t) {
            $t->text('Name');
            $t->text('Description');
            $t->text('DiscountType');
            $t->decimal('Value', 10, 3);
            $t->json('EligiblePlanIds');
            $t->text('PromoCode')->nullable();
            $this->instant($t, 'StartDate');
            $this->instant($t, 'EndDate');
            $t->integer('UsageLimit')->nullable();
            $t->integer('UsageCount');
            $t->boolean('PubliclyVisible');
            $t->boolean('Active');
        });

        $this->table('Notifications', function (Blueprint $t) {
            $this->uuid($t, 'MemberId');
            $t->integer('Category');
            $t->text('Title');
            $t->text('Message');
            $t->boolean('Read');
            $t->text('ActionUrl')->nullable();
            $this->cascade($t, 'MemberId', 'Members');
        });

        $this->table('SupportTickets', function (Blueprint $t) {
            $this->uuid($t, 'MemberId');
            $t->text('Subject');
            $t->text('Category');
            $t->integer('Status');
            $this->uuid($t, 'AssignedStaffId')->nullable();
            $this->cascade($t, 'MemberId', 'Members');
        });

        $this->table('SupportMessages', function (Blueprint $t) {
            $this->uuid($t, 'SupportTicketId');
            $t->text('AuthorName');
            $t->boolean('IsStaff');
            $t->text('Message');
            $t->boolean('InternalNote');
            $this->cascade($t, 'SupportTicketId', 'SupportTickets');
        });

        $this->table('GymSettings', function (Blueprint $t) {
            $t->text('Name');
            $t->text('AddressLine');
            $t->text('City');
            $t->text('PostalCode');
            $t->text('Country');
            $t->text('Phone');
            $t->text('WhatsAppNumber')->nullable();
            $t->text('LogoUrl')->nullable();
            $t->text('PrimaryColor');
            $t->text('AccentColor');
        });

        $this->table('OpeningHours', function (Blueprint $t) {
            $t->integer('DayOfWeek');
            $t->time('OpenTime', 6)->nullable();
            $t->time('CloseTime', 6)->nullable();
            $t->boolean('Closed');
        });

        $this->table('SpecialDates', function (Blueprint $t) {
            $t->date('Date');
            $t->text('Label');
            $t->time('OpenTime', 6)->nullable();
            $t->time('CloseTime', 6)->nullable();
            $t->boolean('Closed');
        });

        $this->table('SpinBikes', function (Blueprint $t) {});

        $this->table('SpinLayouts', function (Blueprint $t) {
            $this->uuid($t, 'CreatedByUserId');
            $this->restrict($t, 'CreatedByUserId', 'UserAccounts');
        });

        Schema::create('SpinLayoutBikes', function (Blueprint $t) {
            $this->uuid($t, 'LayoutId');
            $this->uuid($t, 'BikeId')->index();
            $t->integer('Row');
            $t->integer('Column');
            $t->integer('Number');
            $t->primary(['LayoutId', 'BikeId']);
            $t->unique(['LayoutId', 'Row', 'Column']);
            $t->unique(['LayoutId', 'Number']);
            $this->restrict($t, 'LayoutId', 'SpinLayouts');
            $this->restrict($t, 'BikeId', 'SpinBikes');
        });

        $this->table('SpinSessions', function (Blueprint $t) {
            $this->uuid($t, 'LayoutId');
            $this->instant($t, 'StartsAt')->index();
            $this->instant($t, 'EndsAt');
            $this->uuid($t, 'CreatedByUserId');
            $t->boolean('Cancelled')->default(false);
            $t->unique(['Id', 'LayoutId']);
            $this->restrict($t, 'LayoutId', 'SpinLayouts');
            $this->restrict($t, 'CreatedByUserId', 'UserAccounts');
        });

        $this->table('SpinReservations', function (Blueprint $t) {
            $this->uuid($t, 'SessionId');
            $this->uuid($t, 'MemberId')->index();
            $this->uuid($t, 'LayoutId');
            $this->uuid($t, 'BikeId');
            $t->integer('BikeNumber');
            $t->string('Status', 16);
            $this->instant($t, 'CancelledAt')->nullable();
            $this->uuid($t, 'AttendanceByUserId')->nullable();
            $this->instant($t, 'AttendanceAt')->nullable();
            $t->integer('AbsenceEpoch')->nullable();
            // MySQL has no partial index: these columns are NULL for cancelled rows, which a unique index ignores.
            $this->uuid($t, 'ActiveBikeId')->nullable()->virtualAs("(case when `Status` <> 'Cancelled' then `BikeId` end)");
            $this->uuid($t, 'ActiveMemberId')->nullable()->virtualAs("(case when `Status` <> 'Cancelled' then `MemberId` end)");
            $t->index(['SessionId', 'LayoutId']);
            $t->index(['LayoutId', 'BikeId']);
            $t->unique(['SessionId', 'ActiveBikeId']);
            $t->unique(['SessionId', 'ActiveMemberId']);
            $t->foreign(['SessionId', 'LayoutId'])->references(['Id', 'LayoutId'])->on('SpinSessions')->restrictOnDelete();
            $t->foreign(['LayoutId', 'BikeId'])->references(['LayoutId', 'BikeId'])->on('SpinLayoutBikes')->restrictOnDelete();
            $this->restrict($t, 'MemberId', 'Members');
            $this->restrict($t, 'AttendanceByUserId', 'UserAccounts');
        });

        Schema::create('SpinMemberCounters', function (Blueprint $t) {
            $this->uuid($t, 'MemberId')->primary();
            $t->integer('TotalAbsences');
            $t->integer('SanctionAbsences');
            $t->integer('SanctionEpoch')->default(0);
            $this->restrict($t, 'MemberId', 'Members');
        });

        Schema::create('SpinPolicies', function (Blueprint $t) {
            $t->integer('Id')->primary();
            $t->boolean('CancellationEnabled');
            $t->integer('CancellationDeadlineHours');
            $this->uuid($t, 'CurrentLayoutId')->nullable();
            $t->integer('SanctionThreshold')->default(0);
            $t->boolean('SanctionsEnabled')->default(false);
        });

        $this->table('SpinAudits', function (Blueprint $t) {
            $t->string('Action', 64);
            $this->uuid($t, 'ActorUserId')->index();
            $this->uuid($t, 'MemberId')->nullable();
            $this->uuid($t, 'ReservationId')->nullable()->index();
            $t->mediumText('Details');
            $t->string('EntityId', 255)->default('');
            $t->string('EntityType', 32)->default('');
            $t->index(['MemberId', 'CreatedAt']);
            $t->index('CreatedAt');
            $this->restrict($t, 'ActorUserId', 'UserAccounts');
            $this->restrict($t, 'MemberId', 'Members');
            $this->restrict($t, 'ReservationId', 'SpinReservations');
        });

        Schema::create('PublicPricingSettings', function (Blueprint $t) {
            $t->integer('Id')->primary();
            $t->boolean('Visible');
            $t->boolean('PromotionEnabled');
            $t->string('PromotionTitle', 150);
            $t->string('PromotionMode', 16);
            $t->decimal('Percentage', 5, 2);
        });

        Schema::create('PublicPrices', function (Blueprint $t) {
            $t->string('Id', 100)->primary();
            $t->decimal('StandardPrice', 12, 3);
            $t->decimal('PromotionalPrice', 12, 3);
        });

        // Replaces the PostgreSQL transaction-scoped advisory locks (SELECT ... FOR UPDATE on one row).
        Schema::create('AppLocks', function (Blueprint $t) {
            $t->string('Name', 32)->primary();
        });

        $this->check('UserAccounts', 'CK_UserAccounts_RoleProfile', "(`Role` = 'MEMBER' AND `MemberId` IS NOT NULL AND `StaffUserId` IS NULL) OR (`Role` IN ('ADMIN', 'EMPLOYEE') AND `StaffUserId` IS NOT NULL AND `MemberId` IS NULL)");
        $this->check('ClassSessions', 'CK_ClassSession_Capacity', '`Capacity` > 0 AND `BookedCount` >= 0 AND `BookedCount` <= `Capacity`');
        $this->check('SpinLayoutBikes', 'CK_SpinPosition', '`Row` >= 0 AND `Column` >= 0 AND `Number` > 0');
        $this->check('SpinSessions', 'CK_SpinSession_Time', '`EndsAt` > `StartsAt`');
        $this->check('SpinReservations', 'CK_SpinReservation_Status', "`Status` IN ('Confirmed', 'Cancelled', 'Present', 'Absent') AND `BikeNumber` > 0");
        $this->check('SpinMemberCounters', 'CK_SpinCounters', '`TotalAbsences` >= 0 AND `SanctionAbsences` >= 0 AND `SanctionAbsences` <= `TotalAbsences`');
        $this->check('SpinPolicies', 'CK_SpinPolicy', '`Id` = 1 AND `CancellationDeadlineHours` >= 0 AND `SanctionThreshold` > 0');
        $this->check('PublicPricingSettings', 'CK_PublicPricing', "`Id` = 1 AND `Percentage` >= 0 AND `Percentage` <= 100 AND `PromotionMode` IN ('Percentage','Custom')");
        $this->check('PublicPrices', 'CK_PublicPrice', '`StandardPrice` >= 0 AND `PromotionalPrice` >= 0');
        // MariaDB 10.4.3+ adds these by itself to JSON columns; older servers (10.3 on the target hosting) do not.
        foreach (['MembershipPlans' => 'Benefits', 'Rewards' => 'AllowedLevels', 'Challenges' => 'EligibleLevels', 'Promotions' => 'EligiblePlanIds'] as $table => $column) {
            $this->check($table, "CK_{$table}_{$column}_Json", "json_valid(`$column`)");
        }

        $this->referenceData();
    }

    public function down(): void
    {
        // Deliberately not reversible: dropping the schema would destroy club data. Restore a backup instead.
    }

    private function referenceData(): void
    {
        DB::table('SpinPolicies')->insert(['Id' => 1, 'CancellationEnabled' => true, 'CancellationDeadlineHours' => 1, 'CurrentLayoutId' => null, 'SanctionThreshold' => 2, 'SanctionsEnabled' => true]);
        DB::table('PublicPricingSettings')->insert(['Id' => 1, 'Visible' => true, 'PromotionEnabled' => false, 'PromotionTitle' => 'Votre prochaine étape, à prix spécial.', 'PromotionMode' => 'Custom', 'Percentage' => '20.00']);
        foreach ([
            ['matin-1', 80, 80], ['matin-3', 210, 210], ['libre-1', 130, 130], ['libre-3', 320, 280],
            ['libre-6', 530, 450], ['libre-12', 890, 710], ['seances-20', 200, 200], ['court-2', 70, 70],
        ] as [$id, $standard, $promotional]) {
            DB::table('PublicPrices')->insert(['Id' => $id, 'StandardPrice' => $standard, 'PromotionalPrice' => $promotional]);
        }
        DB::table('AppLocks')->insert([['Name' => 'bootstrap'], ['Name' => 'accounts'], ['Name' => 'subscriptions']]);
    }

    /** Common shape of the .NET BaseEntity. */
    private function table(string $name, Closure $columns): void
    {
        Schema::create($name, function (Blueprint $t) use ($columns) {
            $this->uuid($t, 'Id')->primary();
            $this->instant($t, 'CreatedAt');
            $this->instant($t, 'UpdatedAt')->nullable();
            $columns($t);
        });
    }

    private function uuid(Blueprint $t, string $name)
    {
        return $t->string($name, 36); // VARCHAR: MariaDB cannot index generated columns derived from CHAR.
    }

    private function instant(Blueprint $t, string $name)
    {
        return $t->dateTime($name, 6);
    }

    private function restrict(Blueprint $t, string $column, string $on): void
    {
        $t->foreign($column)->references('Id')->on($on)->restrictOnDelete();
    }

    private function cascade(Blueprint $t, string $column, string $on): void
    {
        $t->foreign($column)->references('Id')->on($on)->cascadeOnDelete();
    }

    private function userReferences(string $table): void
    {
        Schema::table($table, function (Blueprint $t) {
            $this->restrict($t, 'CreatedByUserId', 'UserAccounts');
            $this->restrict($t, 'UpdatedByUserId', 'UserAccounts');
        });
    }

    private function check(string $table, string $name, string $expression): void
    {
        DB::statement("ALTER TABLE `$table` ADD CONSTRAINT `$name` CHECK ($expression)");
    }
};
