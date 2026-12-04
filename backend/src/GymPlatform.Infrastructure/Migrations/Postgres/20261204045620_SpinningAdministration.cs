using System;
using Microsoft.EntityFrameworkCore.Migrations;

#nullable disable

#pragma warning disable CA1814 // Prefer jagged arrays over multidimensional

namespace GymPlatform.Infrastructure.Migrations.Postgres
{
    /// <inheritdoc />
    public partial class SpinningAdministration : Migration
    {
        /// <inheritdoc />
        protected override void Up(MigrationBuilder migrationBuilder)
        {
            migrationBuilder.DropIndex(
                name: "IX_UserAccounts_Role",
                table: "UserAccounts");

            migrationBuilder.DropCheckConstraint(
                name: "CK_SpinPolicy",
                table: "SpinPolicies");

            migrationBuilder.AddColumn<string>(
                name: "Phone",
                table: "UserAccounts",
                type: "text",
                nullable: false,
                defaultValue: "");

            migrationBuilder.AddColumn<DateTime>(
                name: "TemporaryPasswordExpiresAt",
                table: "UserAccounts",
                type: "timestamp with time zone",
                nullable: true);

            migrationBuilder.AddColumn<string>(
                name: "Username",
                table: "UserAccounts",
                type: "character varying(100)",
                maxLength: 100,
                nullable: false,
                defaultValue: "");

            migrationBuilder.AddColumn<bool>(
                name: "Cancelled",
                table: "SpinSessions",
                type: "boolean",
                nullable: false,
                defaultValue: false);

            migrationBuilder.AddColumn<int>(
                name: "AbsenceEpoch",
                table: "SpinReservations",
                type: "integer",
                nullable: true);

            migrationBuilder.AddColumn<Guid>(
                name: "CurrentLayoutId",
                table: "SpinPolicies",
                type: "uuid",
                nullable: true);

            migrationBuilder.AddColumn<int>(
                name: "SanctionThreshold",
                table: "SpinPolicies",
                type: "integer",
                nullable: false,
                defaultValue: 0);

            migrationBuilder.AddColumn<bool>(
                name: "SanctionsEnabled",
                table: "SpinPolicies",
                type: "boolean",
                nullable: false,
                defaultValue: false);

            migrationBuilder.AddColumn<int>(
                name: "SanctionEpoch",
                table: "SpinMemberCounters",
                type: "integer",
                nullable: false,
                defaultValue: 0);

            migrationBuilder.AddColumn<string>(
                name: "EntityId",
                table: "SpinAudits",
                type: "text",
                nullable: false,
                defaultValue: "");

            migrationBuilder.AddColumn<string>(
                name: "EntityType",
                table: "SpinAudits",
                type: "text",
                nullable: false,
                defaultValue: "");

            migrationBuilder.CreateTable(
                name: "PublicPrices",
                columns: table => new
                {
                    Id = table.Column<string>(type: "text", nullable: false),
                    StandardPrice = table.Column<decimal>(type: "numeric(12,3)", precision: 12, scale: 3, nullable: false),
                    PromotionalPrice = table.Column<decimal>(type: "numeric(12,3)", precision: 12, scale: 3, nullable: false)
                },
                constraints: table =>
                {
                    table.PrimaryKey("PK_PublicPrices", x => x.Id);
                    table.CheckConstraint("CK_PublicPrice", "\"StandardPrice\" >= 0 AND \"PromotionalPrice\" >= 0");
                });

            migrationBuilder.CreateTable(
                name: "PublicPricingSettings",
                columns: table => new
                {
                    Id = table.Column<int>(type: "integer", nullable: false),
                    Visible = table.Column<bool>(type: "boolean", nullable: false),
                    PromotionEnabled = table.Column<bool>(type: "boolean", nullable: false),
                    PromotionTitle = table.Column<string>(type: "character varying(150)", maxLength: 150, nullable: false),
                    PromotionMode = table.Column<string>(type: "text", nullable: false),
                    Percentage = table.Column<decimal>(type: "numeric(5,2)", precision: 5, scale: 2, nullable: false)
                },
                constraints: table =>
                {
                    table.PrimaryKey("PK_PublicPricingSettings", x => x.Id);
                    table.CheckConstraint("CK_PublicPricing", "\"Id\" = 1 AND \"Percentage\" >= 0 AND \"Percentage\" <= 100 AND \"PromotionMode\" IN ('Percentage','Custom')");
                });

            migrationBuilder.InsertData(
                table: "PublicPrices",
                columns: new[] { "Id", "PromotionalPrice", "StandardPrice" },
                values: new object[,]
                {
                    { "court-2", 70m, 70m },
                    { "libre-1", 130m, 130m },
                    { "libre-12", 710m, 890m },
                    { "libre-3", 280m, 320m },
                    { "libre-6", 450m, 530m },
                    { "matin-1", 80m, 80m },
                    { "matin-3", 210m, 210m },
                    { "seances-20", 200m, 200m }
                });

            migrationBuilder.InsertData(
                table: "PublicPricingSettings",
                columns: new[] { "Id", "Percentage", "PromotionEnabled", "PromotionMode", "PromotionTitle", "Visible" },
                values: new object[] { 1, 20m, false, "Custom", "Votre prochaine étape, à prix spécial.", true });

            migrationBuilder.UpdateData(
                table: "SpinPolicies",
                keyColumn: "Id",
                keyValue: 1,
                columns: new[] { "CurrentLayoutId", "SanctionThreshold", "SanctionsEnabled" },
                values: new object[] { null, 2, true });

            migrationBuilder.CreateIndex(
                name: "IX_UserAccounts_Role",
                table: "UserAccounts",
                column: "Role");

            // Preserve existing identities while assigning deterministic, unique usernames.
            migrationBuilder.Sql("""
                UPDATE "UserAccounts" SET "Username" = left(trim(both '.' from regexp_replace(lower(split_part("Email", '@', 1)), '[^a-z0-9]+', '.', 'g')), 60) || '.' || replace("Id"::text, '-', '');
                UPDATE "UserAccounts" a SET "Phone" = m."Phone" FROM "Members" m WHERE a."MemberId" = m."Id";
                UPDATE "UserAccounts" SET "TemporaryPasswordExpiresAt" = CURRENT_TIMESTAMP + interval '72 hours' WHERE "MustChangePassword";
                UPDATE "SpinPolicies" SET "CurrentLayoutId" = (SELECT "Id" FROM "SpinLayouts" ORDER BY "CreatedAt" DESC, "Id" DESC LIMIT 1);
                UPDATE "SpinReservations" r SET "AbsenceEpoch" = CASE WHEN EXISTS (SELECT 1 FROM "SpinAudits" a WHERE a."MemberId" = r."MemberId" AND a."Action" = 'SanctionReset' AND a."CreatedAt" >= r."AttendanceAt") THEN -1 ELSE 0 END WHERE r."Status" = 'Absent';
                UPDATE "SpinAudits" SET "EntityType" = CASE WHEN "ReservationId" IS NOT NULL THEN 'Reservation' WHEN "MemberId" IS NOT NULL THEN 'Member' ELSE 'Spinning' END, "EntityId" = COALESCE("ReservationId"::text, "MemberId"::text, "Details");
                """);

            migrationBuilder.CreateIndex(
                name: "IX_UserAccounts_Username",
                table: "UserAccounts",
                column: "Username",
                unique: true);

            migrationBuilder.AddCheckConstraint(
                name: "CK_SpinPolicy",
                table: "SpinPolicies",
                sql: "\"Id\" = 1 AND \"CancellationDeadlineHours\" >= 0 AND \"SanctionThreshold\" > 0");
        }

        /// <inheritdoc />
        protected override void Down(MigrationBuilder migrationBuilder)
        {
            migrationBuilder.DropTable(
                name: "PublicPrices");

            migrationBuilder.DropTable(
                name: "PublicPricingSettings");

            migrationBuilder.DropIndex(
                name: "IX_UserAccounts_Role",
                table: "UserAccounts");

            migrationBuilder.DropIndex(
                name: "IX_UserAccounts_Username",
                table: "UserAccounts");

            migrationBuilder.DropCheckConstraint(
                name: "CK_SpinPolicy",
                table: "SpinPolicies");

            migrationBuilder.DropColumn(
                name: "Phone",
                table: "UserAccounts");

            migrationBuilder.DropColumn(
                name: "TemporaryPasswordExpiresAt",
                table: "UserAccounts");

            migrationBuilder.DropColumn(
                name: "Username",
                table: "UserAccounts");

            migrationBuilder.DropColumn(
                name: "Cancelled",
                table: "SpinSessions");

            migrationBuilder.DropColumn(
                name: "AbsenceEpoch",
                table: "SpinReservations");

            migrationBuilder.DropColumn(
                name: "CurrentLayoutId",
                table: "SpinPolicies");

            migrationBuilder.DropColumn(
                name: "SanctionThreshold",
                table: "SpinPolicies");

            migrationBuilder.DropColumn(
                name: "SanctionsEnabled",
                table: "SpinPolicies");

            migrationBuilder.DropColumn(
                name: "SanctionEpoch",
                table: "SpinMemberCounters");

            migrationBuilder.DropColumn(
                name: "EntityId",
                table: "SpinAudits");

            migrationBuilder.DropColumn(
                name: "EntityType",
                table: "SpinAudits");

            migrationBuilder.CreateIndex(
                name: "IX_UserAccounts_Role",
                table: "UserAccounts",
                column: "Role",
                unique: true,
                filter: "\"Role\" = 'ADMIN'");

            migrationBuilder.AddCheckConstraint(
                name: "CK_SpinPolicy",
                table: "SpinPolicies",
                sql: "\"Id\" = 1 AND \"CancellationDeadlineHours\" >= 0");
        }
    }
}
