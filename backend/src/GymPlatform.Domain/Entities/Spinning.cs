namespace GymPlatform.Domain.Entities;

// Physical identities survive layout renumbering. Published layouts are immutable snapshots.
public class SpinBike : BaseEntity { }
public class SpinLayout : BaseEntity
{
    public Guid CreatedByUserId { get; set; }
    public List<SpinLayoutBike> Bikes { get; set; } = [];
}
public class SpinLayoutBike
{
    public Guid LayoutId { get; set; }
    public SpinLayout Layout { get; set; } = null!;
    public Guid BikeId { get; set; }
    public SpinBike Bike { get; set; } = null!;
    public int Row { get; set; }
    public int Column { get; set; }
    public int Number { get; set; }
}
public class SpinSession : BaseEntity
{
    public bool Cancelled { get; set; }
    public Guid LayoutId { get; set; }
    public SpinLayout Layout { get; set; } = null!;
    public DateTime StartsAt { get; set; }
    public DateTime EndsAt { get; set; }
    public Guid CreatedByUserId { get; set; }
}
public class SpinReservation : BaseEntity
{
    public Guid SessionId { get; set; }
    public SpinSession Session { get; set; } = null!;
    public Guid MemberId { get; set; }
    public Member Member { get; set; } = null!;
    public Guid LayoutId { get; set; }
    public Guid BikeId { get; set; }
    public SpinLayoutBike Position { get; set; } = null!;
    public int BikeNumber { get; set; }
    public string Status { get; set; } = "Confirmed";
    public DateTime? CancelledAt { get; set; }
    public Guid? AttendanceByUserId { get; set; }
    public DateTime? AttendanceAt { get; set; }
    public int? AbsenceEpoch { get; set; }
}
public class SpinMemberCounter
{
    public Guid MemberId { get; set; }
    public Member Member { get; set; } = null!;
    public int SanctionEpoch { get; set; }
    public int TotalAbsences { get; set; }
    public int SanctionAbsences { get; set; }
}
public class SpinPolicy
{
    public int Id { get; set; } = 1;
    public Guid? CurrentLayoutId { get; set; }
    public bool SanctionsEnabled { get; set; } = true;
    public int SanctionThreshold { get; set; } = 2;
    public bool CancellationEnabled { get; set; } = true;
    public int CancellationDeadlineHours { get; set; } = 1;
}
public class SpinAudit : BaseEntity
{
    public string EntityType { get; set; } = "Spinning";
    public string EntityId { get; set; } = "";
    public string Action { get; set; } = "";
    public Guid ActorUserId { get; set; }
    public Guid? MemberId { get; set; }
    public Guid? ReservationId { get; set; }
    public string Details { get; set; } = "";
}
