using System;
using Microsoft.EntityFrameworkCore.Migrations;

#nullable disable

namespace GymPlatform.Infrastructure.Migrations.Postgres
{
    /// <inheritdoc />
    public partial class SpinningReservations : Migration
    {
        /// <inheritdoc />
        protected override void Up(MigrationBuilder migrationBuilder)
        {
            migrationBuilder.CreateTable(
                name: "SpinBikes",
                columns: table => new
                {
                    Id = table.Column<Guid>(type: "uuid", nullable: false),
                    CreatedAt = table.Column<DateTime>(type: "timestamp with time zone", nullable: false),
                    UpdatedAt = table.Column<DateTime>(type: "timestamp with time zone", nullable: true)
                },
                constraints: table =>
                {
                    table.PrimaryKey("PK_SpinBikes", x => x.Id);
                });

            migrationBuilder.CreateTable(
                name: "SpinLayouts",
                columns: table => new
                {
                    Id = table.Column<Guid>(type: "uuid", nullable: false),
                    CreatedByUserId = table.Column<Guid>(type: "uuid", nullable: false),
                    CreatedAt = table.Column<DateTime>(type: "timestamp with time zone", nullable: false),
                    UpdatedAt = table.Column<DateTime>(type: "timestamp with time zone", nullable: true)
                },
                constraints: table =>
                {
                    table.PrimaryKey("PK_SpinLayouts", x => x.Id);
                    table.ForeignKey(
                        name: "FK_SpinLayouts_UserAccounts_CreatedByUserId",
                        column: x => x.CreatedByUserId,
                        principalTable: "UserAccounts",
                        principalColumn: "Id",
                        onDelete: ReferentialAction.Restrict);
                });

            migrationBuilder.CreateTable(
                name: "SpinMemberCounters",
                columns: table => new
                {
                    MemberId = table.Column<Guid>(type: "uuid", nullable: false),
                    TotalAbsences = table.Column<int>(type: "integer", nullable: false),
                    SanctionAbsences = table.Column<int>(type: "integer", nullable: false)
                },
                constraints: table =>
                {
                    table.PrimaryKey("PK_SpinMemberCounters", x => x.MemberId);
                    table.CheckConstraint("CK_SpinCounters", "\"TotalAbsences\" >= 0 AND \"SanctionAbsences\" >= 0 AND \"SanctionAbsences\" <= \"TotalAbsences\"");
                    table.ForeignKey(
                        name: "FK_SpinMemberCounters_Members_MemberId",
                        column: x => x.MemberId,
                        principalTable: "Members",
                        principalColumn: "Id",
                        onDelete: ReferentialAction.Restrict);
                });

            migrationBuilder.CreateTable(
                name: "SpinPolicies",
                columns: table => new
                {
                    Id = table.Column<int>(type: "integer", nullable: false),
                    CancellationEnabled = table.Column<bool>(type: "boolean", nullable: false),
                    CancellationDeadlineHours = table.Column<int>(type: "integer", nullable: false)
                },
                constraints: table =>
                {
                    table.PrimaryKey("PK_SpinPolicies", x => x.Id);
                    table.CheckConstraint("CK_SpinPolicy", "\"Id\" = 1 AND \"CancellationDeadlineHours\" >= 0");
                });

            migrationBuilder.CreateTable(
                name: "SpinLayoutBikes",
                columns: table => new
                {
                    LayoutId = table.Column<Guid>(type: "uuid", nullable: false),
                    BikeId = table.Column<Guid>(type: "uuid", nullable: false),
                    Row = table.Column<int>(type: "integer", nullable: false),
                    Column = table.Column<int>(type: "integer", nullable: false),
                    Number = table.Column<int>(type: "integer", nullable: false)
                },
                constraints: table =>
                {
                    table.PrimaryKey("PK_SpinLayoutBikes", x => new { x.LayoutId, x.BikeId });
                    table.CheckConstraint("CK_SpinPosition", "\"Row\" >= 0 AND \"Column\" >= 0 AND \"Number\" > 0");
                    table.ForeignKey(
                        name: "FK_SpinLayoutBikes_SpinBikes_BikeId",
                        column: x => x.BikeId,
                        principalTable: "SpinBikes",
                        principalColumn: "Id",
                        onDelete: ReferentialAction.Restrict);
                    table.ForeignKey(
                        name: "FK_SpinLayoutBikes_SpinLayouts_LayoutId",
                        column: x => x.LayoutId,
                        principalTable: "SpinLayouts",
                        principalColumn: "Id",
                        onDelete: ReferentialAction.Restrict);
                });

            migrationBuilder.CreateTable(
                name: "SpinSessions",
                columns: table => new
                {
                    Id = table.Column<Guid>(type: "uuid", nullable: false),
                    LayoutId = table.Column<Guid>(type: "uuid", nullable: false),
                    StartsAt = table.Column<DateTime>(type: "timestamp with time zone", nullable: false),
                    EndsAt = table.Column<DateTime>(type: "timestamp with time zone", nullable: false),
                    CreatedByUserId = table.Column<Guid>(type: "uuid", nullable: false),
                    CreatedAt = table.Column<DateTime>(type: "timestamp with time zone", nullable: false),
                    UpdatedAt = table.Column<DateTime>(type: "timestamp with time zone", nullable: true)
                },
                constraints: table =>
                {
                    table.PrimaryKey("PK_SpinSessions", x => x.Id);
                    table.UniqueConstraint("AK_SpinSessions_Id_LayoutId", x => new { x.Id, x.LayoutId });
                    table.CheckConstraint("CK_SpinSession_Time", "\"EndsAt\" > \"StartsAt\"");
                    table.ForeignKey(
                        name: "FK_SpinSessions_SpinLayouts_LayoutId",
                        column: x => x.LayoutId,
                        principalTable: "SpinLayouts",
                        principalColumn: "Id",
                        onDelete: ReferentialAction.Restrict);
                    table.ForeignKey(
                        name: "FK_SpinSessions_UserAccounts_CreatedByUserId",
                        column: x => x.CreatedByUserId,
                        principalTable: "UserAccounts",
                        principalColumn: "Id",
                        onDelete: ReferentialAction.Restrict);
                });

            migrationBuilder.CreateTable(
                name: "SpinReservations",
                columns: table => new
                {
                    Id = table.Column<Guid>(type: "uuid", nullable: false),
                    SessionId = table.Column<Guid>(type: "uuid", nullable: false),
                    MemberId = table.Column<Guid>(type: "uuid", nullable: false),
                    LayoutId = table.Column<Guid>(type: "uuid", nullable: false),
                    BikeId = table.Column<Guid>(type: "uuid", nullable: false),
                    BikeNumber = table.Column<int>(type: "integer", nullable: false),
                    Status = table.Column<string>(type: "character varying(16)", maxLength: 16, nullable: false),
                    CancelledAt = table.Column<DateTime>(type: "timestamp with time zone", nullable: true),
                    AttendanceByUserId = table.Column<Guid>(type: "uuid", nullable: true),
                    AttendanceAt = table.Column<DateTime>(type: "timestamp with time zone", nullable: true),
                    CreatedAt = table.Column<DateTime>(type: "timestamp with time zone", nullable: false),
                    UpdatedAt = table.Column<DateTime>(type: "timestamp with time zone", nullable: true)
                },
                constraints: table =>
                {
                    table.PrimaryKey("PK_SpinReservations", x => x.Id);
                    table.CheckConstraint("CK_SpinReservation_Status", "\"Status\" IN ('Confirmed', 'Cancelled', 'Present', 'Absent') AND \"BikeNumber\" > 0");
                    table.ForeignKey(
                        name: "FK_SpinReservations_Members_MemberId",
                        column: x => x.MemberId,
                        principalTable: "Members",
                        principalColumn: "Id",
                        onDelete: ReferentialAction.Restrict);
                    table.ForeignKey(
                        name: "FK_SpinReservations_SpinLayoutBikes_LayoutId_BikeId",
                        columns: x => new { x.LayoutId, x.BikeId },
                        principalTable: "SpinLayoutBikes",
                        principalColumns: new[] { "LayoutId", "BikeId" },
                        onDelete: ReferentialAction.Restrict);
                    table.ForeignKey(
                        name: "FK_SpinReservations_SpinSessions_SessionId_LayoutId",
                        columns: x => new { x.SessionId, x.LayoutId },
                        principalTable: "SpinSessions",
                        principalColumns: new[] { "Id", "LayoutId" },
                        onDelete: ReferentialAction.Restrict);
                    table.ForeignKey(
                        name: "FK_SpinReservations_UserAccounts_AttendanceByUserId",
                        column: x => x.AttendanceByUserId,
                        principalTable: "UserAccounts",
                        principalColumn: "Id",
                        onDelete: ReferentialAction.Restrict);
                });

            migrationBuilder.CreateTable(
                name: "SpinAudits",
                columns: table => new
                {
                    Id = table.Column<Guid>(type: "uuid", nullable: false),
                    Action = table.Column<string>(type: "text", nullable: false),
                    ActorUserId = table.Column<Guid>(type: "uuid", nullable: false),
                    MemberId = table.Column<Guid>(type: "uuid", nullable: true),
                    ReservationId = table.Column<Guid>(type: "uuid", nullable: true),
                    Details = table.Column<string>(type: "text", nullable: false),
                    CreatedAt = table.Column<DateTime>(type: "timestamp with time zone", nullable: false),
                    UpdatedAt = table.Column<DateTime>(type: "timestamp with time zone", nullable: true)
                },
                constraints: table =>
                {
                    table.PrimaryKey("PK_SpinAudits", x => x.Id);
                    table.ForeignKey(
                        name: "FK_SpinAudits_Members_MemberId",
                        column: x => x.MemberId,
                        principalTable: "Members",
                        principalColumn: "Id",
                        onDelete: ReferentialAction.Restrict);
                    table.ForeignKey(
                        name: "FK_SpinAudits_SpinReservations_ReservationId",
                        column: x => x.ReservationId,
                        principalTable: "SpinReservations",
                        principalColumn: "Id",
                        onDelete: ReferentialAction.Restrict);
                    table.ForeignKey(
                        name: "FK_SpinAudits_UserAccounts_ActorUserId",
                        column: x => x.ActorUserId,
                        principalTable: "UserAccounts",
                        principalColumn: "Id",
                        onDelete: ReferentialAction.Restrict);
                });

            migrationBuilder.InsertData(
                table: "SpinPolicies",
                columns: new[] { "Id", "CancellationDeadlineHours", "CancellationEnabled" },
                values: new object[] { 1, 1, true });

            migrationBuilder.CreateIndex(
                name: "IX_SpinAudits_ActorUserId",
                table: "SpinAudits",
                column: "ActorUserId");

            migrationBuilder.CreateIndex(
                name: "IX_SpinAudits_MemberId_CreatedAt",
                table: "SpinAudits",
                columns: new[] { "MemberId", "CreatedAt" });

            migrationBuilder.CreateIndex(
                name: "IX_SpinAudits_ReservationId",
                table: "SpinAudits",
                column: "ReservationId");

            migrationBuilder.CreateIndex(
                name: "IX_SpinLayoutBikes_BikeId",
                table: "SpinLayoutBikes",
                column: "BikeId");

            migrationBuilder.CreateIndex(
                name: "IX_SpinLayoutBikes_LayoutId_Number",
                table: "SpinLayoutBikes",
                columns: new[] { "LayoutId", "Number" },
                unique: true);

            migrationBuilder.CreateIndex(
                name: "IX_SpinLayoutBikes_LayoutId_Row_Column",
                table: "SpinLayoutBikes",
                columns: new[] { "LayoutId", "Row", "Column" },
                unique: true);

            migrationBuilder.CreateIndex(
                name: "IX_SpinLayouts_CreatedByUserId",
                table: "SpinLayouts",
                column: "CreatedByUserId");

            migrationBuilder.CreateIndex(
                name: "IX_SpinReservations_AttendanceByUserId",
                table: "SpinReservations",
                column: "AttendanceByUserId");

            migrationBuilder.CreateIndex(
                name: "IX_SpinReservations_LayoutId_BikeId",
                table: "SpinReservations",
                columns: new[] { "LayoutId", "BikeId" });

            migrationBuilder.CreateIndex(
                name: "IX_SpinReservations_MemberId",
                table: "SpinReservations",
                column: "MemberId");

            migrationBuilder.CreateIndex(
                name: "IX_SpinReservations_SessionId_BikeId",
                table: "SpinReservations",
                columns: new[] { "SessionId", "BikeId" },
                unique: true,
                filter: "\"Status\" <> 'Cancelled'");

            migrationBuilder.CreateIndex(
                name: "IX_SpinReservations_SessionId_LayoutId",
                table: "SpinReservations",
                columns: new[] { "SessionId", "LayoutId" });

            migrationBuilder.CreateIndex(
                name: "IX_SpinReservations_SessionId_MemberId",
                table: "SpinReservations",
                columns: new[] { "SessionId", "MemberId" },
                unique: true,
                filter: "\"Status\" <> 'Cancelled'");

            migrationBuilder.CreateIndex(
                name: "IX_SpinSessions_CreatedByUserId",
                table: "SpinSessions",
                column: "CreatedByUserId");

            migrationBuilder.CreateIndex(
                name: "IX_SpinSessions_LayoutId",
                table: "SpinSessions",
                column: "LayoutId");

            migrationBuilder.CreateIndex(
                name: "IX_SpinSessions_StartsAt",
                table: "SpinSessions",
                column: "StartsAt");
        }

        /// <inheritdoc />
        protected override void Down(MigrationBuilder migrationBuilder)
        {
            migrationBuilder.DropTable(
                name: "SpinAudits");

            migrationBuilder.DropTable(
                name: "SpinMemberCounters");

            migrationBuilder.DropTable(
                name: "SpinPolicies");

            migrationBuilder.DropTable(
                name: "SpinReservations");

            migrationBuilder.DropTable(
                name: "SpinLayoutBikes");

            migrationBuilder.DropTable(
                name: "SpinSessions");

            migrationBuilder.DropTable(
                name: "SpinBikes");

            migrationBuilder.DropTable(
                name: "SpinLayouts");
        }
    }
}
