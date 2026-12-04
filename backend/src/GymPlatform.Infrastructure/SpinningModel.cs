using GymPlatform.Domain.Entities;
using Microsoft.EntityFrameworkCore;
namespace GymPlatform.Infrastructure;

internal static class SpinningModel
{
    public static void Configure(ModelBuilder b)
    {
        b.Entity<SpinBike>().ToTable("SpinBikes");
        var layout = b.Entity<SpinLayout>();
        layout.ToTable("SpinLayouts");
        layout.HasOne<UserAccount>().WithMany().HasForeignKey(x => x.CreatedByUserId).OnDelete(DeleteBehavior.Restrict);
        var position = b.Entity<SpinLayoutBike>();
        position.ToTable("SpinLayoutBikes", t => t.HasCheckConstraint("CK_SpinPosition", "\"Row\" >= 0 AND \"Column\" >= 0 AND \"Number\" > 0"));
        position.HasKey(x => new { x.LayoutId, x.BikeId });
        position.HasOne(x => x.Layout).WithMany(x => x.Bikes).HasForeignKey(x => x.LayoutId).OnDelete(DeleteBehavior.Restrict);
        position.HasOne(x => x.Bike).WithMany().HasForeignKey(x => x.BikeId).OnDelete(DeleteBehavior.Restrict);
        position.HasIndex(x => new { x.LayoutId, x.Row, x.Column }).IsUnique();
        position.HasIndex(x => new { x.LayoutId, x.Number }).IsUnique();
        var session = b.Entity<SpinSession>();
        session.ToTable("SpinSessions", t => t.HasCheckConstraint("CK_SpinSession_Time", "\"EndsAt\" > \"StartsAt\""));
        session.HasOne(x => x.Layout).WithMany().HasForeignKey(x => x.LayoutId).OnDelete(DeleteBehavior.Restrict);
        session.HasOne<UserAccount>().WithMany().HasForeignKey(x => x.CreatedByUserId).OnDelete(DeleteBehavior.Restrict);
        session.HasAlternateKey(x => new { x.Id, x.LayoutId });
        session.HasIndex(x => x.StartsAt);
        var reservation = b.Entity<SpinReservation>();
        reservation.ToTable("SpinReservations", t => t.HasCheckConstraint("CK_SpinReservation_Status", "\"Status\" IN ('Confirmed', 'Cancelled', 'Present', 'Absent') AND \"BikeNumber\" > 0"));
        reservation.Property(x => x.Status).HasMaxLength(16);
        reservation.HasOne(x => x.Session).WithMany().HasForeignKey(x => new { x.SessionId, x.LayoutId }).HasPrincipalKey(x => new { x.Id, x.LayoutId }).OnDelete(DeleteBehavior.Restrict);
        reservation.HasOne(x => x.Position).WithMany().HasForeignKey(x => new { x.LayoutId, x.BikeId }).OnDelete(DeleteBehavior.Restrict);
        reservation.HasOne(x => x.Member).WithMany().HasForeignKey(x => x.MemberId).OnDelete(DeleteBehavior.Restrict);
        reservation.HasOne<UserAccount>().WithMany().HasForeignKey(x => x.AttendanceByUserId).OnDelete(DeleteBehavior.Restrict);
        reservation.HasIndex(x => new { x.SessionId, x.BikeId }).IsUnique().HasFilter("\"Status\" <> 'Cancelled'");
        reservation.HasIndex(x => new { x.SessionId, x.MemberId }).IsUnique().HasFilter("\"Status\" <> 'Cancelled'");
        var counter = b.Entity<SpinMemberCounter>();
        counter.ToTable("SpinMemberCounters", t => t.HasCheckConstraint("CK_SpinCounters", "\"TotalAbsences\" >= 0 AND \"SanctionAbsences\" >= 0 AND \"SanctionAbsences\" <= \"TotalAbsences\""));
        counter.HasKey(x => x.MemberId);
        counter.HasOne(x => x.Member).WithOne().HasForeignKey<SpinMemberCounter>(x => x.MemberId).OnDelete(DeleteBehavior.Restrict);
        var policy = b.Entity<SpinPolicy>();
        policy.ToTable("SpinPolicies", t => t.HasCheckConstraint("CK_SpinPolicy", "\"Id\" = 1 AND \"CancellationDeadlineHours\" >= 0 AND \"SanctionThreshold\" > 0"));
        policy.Property(x => x.Id).ValueGeneratedNever();
        policy.HasData(new SpinPolicy());
        var audit = b.Entity<SpinAudit>();
        audit.ToTable("SpinAudits");
        audit.HasOne<UserAccount>().WithMany().HasForeignKey(x => x.ActorUserId).OnDelete(DeleteBehavior.Restrict);
        audit.HasOne<Member>().WithMany().HasForeignKey(x => x.MemberId).OnDelete(DeleteBehavior.Restrict);
        audit.HasOne<SpinReservation>().WithMany().HasForeignKey(x => x.ReservationId).OnDelete(DeleteBehavior.Restrict);
        audit.HasIndex(x => new { x.MemberId, x.CreatedAt });
    }
}
