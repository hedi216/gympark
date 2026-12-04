using GymPlatform.Api.Contracts;
using GymPlatform.Domain.Entities;
using GymPlatform.Infrastructure;
using Microsoft.EntityFrameworkCore;

namespace GymPlatform.Api.Services;

public partial class SpinningService(GymDbContext db, BookingEligibility eligibility, TimeProvider clock)
{
    DateTime Now => clock.GetUtcNow().UtcDateTime;
    IQueryable<SpinReservation> Reservations => db.Set<SpinReservation>().Include(x => x.Session);
    async Task LockRoom() => await db.Set<SpinPolicy>().Where(x => x.Id == 1).ExecuteUpdateAsync(u => u.SetProperty(x => x.CancellationEnabled, x => x.CancellationEnabled));
    async Task LockMember(Guid memberId)
    {
        // A real parent row exists even before the first counter/reservation; no upsert race.
        if (await db.Members.Where(x => x.Id == memberId).ExecuteUpdateAsync(u => u.SetProperty(x => x.FirstName, x => x.FirstName)) == 0)
            throw new ApiException(404, "Adhérent introuvable.");
    }
    async Task<SpinMemberCounter> Counter(Guid memberId)
    {
        var counter = db.Set<SpinMemberCounter>().Local.FirstOrDefault(x => x.MemberId == memberId) ?? await db.Set<SpinMemberCounter>().SingleOrDefaultAsync(x => x.MemberId == memberId);
        if (counter is null) { counter = new() { MemberId = memberId }; db.Add(counter); }
        return counter;
    }
    void Audit(string action, Guid actor, Guid? member = null, Guid? reservation = null, string details = "") =>
        db.Add(new SpinAudit { Action = action, EntityType = reservation.HasValue ? "Reservation" : member.HasValue ? "Member" : action.Contains("Policy") ? "Policy" : action.Contains("Layout") ? "Layout" : "Session", EntityId = (reservation ?? member)?.ToString() ?? details.Split(';')[0], ActorUserId = actor, MemberId = member, ReservationId = reservation, Details = details, CreatedAt = Now });
    public Task<SpinPolicy> Policy() => db.Set<SpinPolicy>().AsNoTracking().SingleAsync(x => x.Id == 1);
    public async Task<SpinPolicy> SetPolicy(SpinPolicyInput input, Guid actor)
    {
        if (input.CancellationDeadlineHours < 0 || input.SanctionThreshold < 1) throw new ApiException(400, "Le délai doit être un entier positif ou nul.");
        await using var tx = await db.Database.BeginTransactionAsync();
        await db.Set<SpinPolicy>().Where(x => x.Id == 1).ExecuteUpdateAsync(u => u.SetProperty(x => x.CancellationEnabled, input.CancellationEnabled).SetProperty(x => x.CancellationDeadlineHours, input.CancellationDeadlineHours).SetProperty(x => x.SanctionsEnabled, input.SanctionsEnabled).SetProperty(x => x.SanctionThreshold, input.SanctionThreshold));
        Audit("PolicyChanged", actor, details: System.Text.Json.JsonSerializer.Serialize(input));
        await db.SaveChangesAsync(); await tx.CommitAsync(); return await Policy();
    }
    static List<SpinBikeDto> Positions(SpinLayout layout) => layout.Bikes.OrderBy(x => x.Row).ThenBy(x => x.Column)
        .Select(x => new SpinBikeDto(x.BikeId, x.Number, x.Row, x.Column, "available")).ToList();
    public async Task<List<SpinLayoutDto>> Layouts() => (await db.Set<SpinLayout>().AsNoTracking().Include(x => x.Bikes).OrderByDescending(x => x.Id == db.Set<SpinPolicy>().Select(p => p.CurrentLayoutId).First()).ThenByDescending(x => x.CreatedAt).ToListAsync())
        .Select(x => new SpinLayoutDto(x.Id, new(), Positions(x))).ToList();
    public async Task<SpinLayoutDto> CreateLayout(SpinLayoutInput input, Guid actor)
    {
        if (input.Bikes is null || input.Bikes.Count == 0 || input.Bikes.Any(x => x.Row < 0 || x.Column < 0) || input.Bikes.Select(x => (x.Row, x.Column)).Distinct().Count() != input.Bikes.Count)
            throw new ApiException(400, "Le plan doit contenir des positions distinctes et positives ou nulles.");
        await using var tx = await db.Database.BeginTransactionAsync(); await LockRoom();
        var policy = await db.Set<SpinPolicy>().SingleAsync();
        if (input.BaseLayoutId.HasValue && policy.CurrentLayoutId != input.BaseLayoutId) throw new ApiException(409, "Le plan a changé. Rechargez avant d’enregistrer.");
        var ids = input.Bikes.Where(x => x.BikeId.HasValue).Select(x => x.BikeId!.Value).ToList();
        if (ids.Distinct().Count() != ids.Count || await db.Set<SpinBike>().CountAsync(x => ids.Contains(x.Id)) != ids.Count)
            throw new ApiException(400, "Identifiant de vélo inconnu ou utilisé plusieurs fois.");
        if (await db.Set<SpinReservation>().AnyAsync(r => r.Status == "Confirmed" && r.Session.StartsAt > Now && !ids.Contains(r.BikeId)))
            throw new ApiException(409, "Un vélo retiré possède des réservations futures. Conservez-le dans le nouveau plan.");
        var layout = new SpinLayout { CreatedByUserId = actor, CreatedAt = Now };
        var number = 0;
        foreach (var item in input.Bikes.OrderBy(x => x.Row).ThenBy(x => x.Column))
        {
            var bikeId = item.BikeId;
            if (!bikeId.HasValue) { var bike = new SpinBike { CreatedAt = Now }; db.Add(bike); bikeId = bike.Id; }
            layout.Bikes.Add(new() { LayoutId = layout.Id, BikeId = bikeId.Value, Row = item.Row, Column = item.Column, Number = ++number });
        }
        policy.CurrentLayoutId = layout.Id;
        db.Add(layout); Audit("LayoutCreated", actor, details: layout.Id.ToString());
        await db.SaveChangesAsync(); await tx.CommitAsync(); return new(layout.Id, new(), Positions(layout));
    }
    public async Task<SpinSessionDto> CreateSession(SpinSessionInput input, Guid actor)
    {
        var start = input.StartsAt.UtcDateTime; var end = input.EndsAt.UtcDateTime;
        if (start <= Now || end <= start) throw new ApiException(400, "Choisissez une séance future et une heure de fin après le début.");
        await using var tx = await db.Database.BeginTransactionAsync();
        // Serialize scheduling to reject physical bike overlaps even for concurrent requests.
        await db.Set<SpinPolicy>().Where(x => x.Id == 1).ExecuteUpdateAsync(u => u.SetProperty(x => x.CancellationEnabled, x => x.CancellationEnabled));
        var bikes = await db.Set<SpinLayoutBike>().Where(x => x.LayoutId == input.LayoutId).Select(x => x.BikeId).ToListAsync();
        if (bikes.Count == 0) throw new ApiException(404, "Plan de salle introuvable ou vide.");
        if (await db.Set<SpinSession>().AnyAsync(x => !x.Cancelled && x.StartsAt < end && x.EndsAt > start))
            throw new ApiException(409, "Ces vélos sont déjà affectés à une séance sur ce créneau.");
        var session = new SpinSession { LayoutId = input.LayoutId, StartsAt = start, EndsAt = end, CreatedByUserId = actor, CreatedAt = Now };
        db.Add(session); Audit("SessionCreated", actor, details: session.Id.ToString());
        await db.SaveChangesAsync(); await tx.CommitAsync();
        return new(session.Id, start, end, input.LayoutId, bikes.Count, bikes.Count);
    }
    public async Task<List<SpinSessionDto>> Sessions()
    {
        var now = Now;
        return await db.Set<SpinSession>().AsNoTracking().Where(x => x.StartsAt > now && !x.Cancelled).OrderBy(x => x.StartsAt)
            .Select(x => new SpinSessionDto(x.Id, x.StartsAt, x.EndsAt, x.LayoutId, x.Layout.Bikes.Count,
                x.Layout.Bikes.Count - db.Set<SpinReservation>().Count(r => r.SessionId == x.Id && r.Status != "Cancelled"), x.Cancelled)).ToListAsync();
    }
    public async Task<SpinSessionDetail> Session(Guid id, Guid? memberId)
    {
        var session = await db.Set<SpinSession>().AsNoTracking().Include(x => x.Layout).ThenInclude(x => x.Bikes).SingleOrDefaultAsync(x => x.Id == id)
            ?? throw new ApiException(404, "Séance introuvable.");
        var bookings = await db.Set<SpinReservation>().AsNoTracking().Where(x => x.SessionId == id && x.Status != "Cancelled").Select(x => new { x.BikeId, x.MemberId }).ToListAsync();
        var bikes = Positions(session.Layout).Select(x => x with { State = bookings.Any(b => b.BikeId == x.BikeId && b.MemberId == memberId) ? "mine" : bookings.Any(b => b.BikeId == x.BikeId) ? "occupied" : "available" }).ToList();
        return new(session.Id, session.StartsAt, session.EndsAt, session.LayoutId, bikes.Count, bikes.Count - bookings.Count, new(), bikes);
    }
    string? CancellationReason(SpinReservation r, SpinPolicy policy)
    {
        if (r.Session.Cancelled) return "Cette séance a été annulée par le club.";
        if (r.Status != "Confirmed") return "Cette réservation n’est plus annulable.";
        if (Now > r.Session.StartsAt) return "Cette séance a déjà commencé.";
        if (!policy.CancellationEnabled) return "Les annulations sont désactivées par le club.";
        // Compare elapsed time, avoiding DateTime underflow for large allowed integer settings.
        if ((r.Session.StartsAt - Now).TotalHours < policy.CancellationDeadlineHours)
            return $"Annulation possible au plus tard {policy.CancellationDeadlineHours} h avant la séance.";
        return null;
    }
    SpinReservationDto Dto(SpinReservation r, SpinPolicy policy)
    {
        var reason = CancellationReason(r, policy);
        return new(r.Id, r.SessionId, r.BikeId, r.BikeNumber, r.Session.StartsAt, r.Session.EndsAt, r.Status, reason is null, reason);
    }
    public async Task<List<SpinReservationDto>> Mine(Guid memberId)
    {
        var policy = await Policy();
        return (await Reservations.AsNoTracking().Where(x => x.MemberId == memberId).OrderBy(x => x.Session.StartsAt).ThenBy(x => x.CreatedAt).ToListAsync()).Select(x => Dto(x, policy)).ToList();
    }
    public async Task<SpinDashboardDto> Dashboard(Guid memberId)
    {
        var counter = await db.Set<SpinMemberCounter>().AsNoTracking().SingleOrDefaultAsync(x => x.MemberId == memberId);
        var future = (await Mine(memberId)).Where(x => x.Status == "Confirmed" && x.StartsAt > Now).ToList();
        var policy = await Policy();
        return new(counter?.TotalAbsences ?? 0, counter?.SanctionAbsences ?? 0, !policy.SanctionsEnabled || (counter?.SanctionAbsences ?? 0) < policy.SanctionThreshold, future.Count, future.FirstOrDefault(), policy.SanctionsEnabled, policy.SanctionThreshold);
    }
    public async Task<SpinReservationDto> Book(Guid sessionId, Guid bikeId, Guid memberId, Guid? actor = null)
    {
        await using var tx = await db.Database.BeginTransactionAsync();
        await LockRoom(); await LockMember(memberId);
        await eligibility.Check(memberId);
        var counter = await Counter(memberId);
        var policy = await Policy();
        if (policy.SanctionsEnabled && counter.SanctionAbsences >= policy.SanctionThreshold) throw new ApiException(403, "Réservation bloquée par la politique de sanction. Contactez l’équipe pour une réinitialisation.", "spinning_blocked");
        if (await db.Set<SpinSession>().Where(x => x.Id == sessionId && x.StartsAt > Now && !x.Cancelled).ExecuteUpdateAsync(u => u.SetProperty(x => x.StartsAt, x => x.StartsAt)) == 0)
            throw new ApiException(409, "Cette séance est passée ou indisponible.");
        var session = await db.Set<SpinSession>().SingleAsync(x => x.Id == sessionId);
        if (session.StartsAt <= Now) throw new ApiException(409, "Cette séance a déjà commencé.");
        var position = await db.Set<SpinLayoutBike>().SingleOrDefaultAsync(x => x.LayoutId == session.LayoutId && x.BikeId == bikeId)
            ?? throw new ApiException(409, "Ce vélo n’est pas réservable dans cette salle.");
        if (await db.Set<SpinReservation>().AnyAsync(x => x.SessionId == sessionId && x.Status != "Cancelled" && (x.MemberId == memberId || x.BikeId == bikeId)))
            throw new ApiException(409, "Ce vélo vient d’être réservé, ou vous avez déjà réservé cette séance. Le plan a été actualisé.", "bike_unavailable");
        var reservation = new SpinReservation { SessionId = sessionId, LayoutId = session.LayoutId, BikeId = bikeId, BikeNumber = position.Number, MemberId = memberId, CreatedAt = Now, Session = session };
        db.Add(reservation);
        if (actor.HasValue) Audit("StaffReservationCreated", actor.Value, memberId, reservation.Id, $"Session: {sessionId}; Bike: {bikeId}");
        await db.SaveChangesAsync(); await tx.CommitAsync(); return Dto(reservation, await Policy());
    }
    public async Task Cancel(Guid id, Guid memberId)
    {
        await using var tx = await db.Database.BeginTransactionAsync();
        await LockRoom(); await LockMember(memberId);
        var booking = await Reservations.SingleOrDefaultAsync(x => x.Id == id && x.MemberId == memberId) ?? throw new ApiException(404, "Réservation introuvable.");
        var reason = CancellationReason(booking, await Policy());
        if (reason is not null) throw new ApiException(409, reason);
        booking.Status = "Cancelled"; booking.CancelledAt = Now; booking.UpdatedAt = Now;
        await db.SaveChangesAsync(); await tx.CommitAsync();
    }
    public async Task Attendance(Guid id, string status, Guid actor)
    {
        await using var tx = await db.Database.BeginTransactionAsync(); await LockRoom();
        await ApplyAttendance(id, status, actor); await db.SaveChangesAsync(); await tx.CommitAsync();
    }
    async Task ApplyAttendance(Guid id, string status, Guid actor)
    {
        if (status is not ("Present" or "Absent")) throw new ApiException(400, "Statut de présence invalide.");
        var memberId = await db.Set<SpinReservation>().AsNoTracking().Where(x => x.Id == id).Select(x => (Guid?)x.MemberId).SingleOrDefaultAsync() ?? throw new ApiException(404, "Réservation introuvable.");
        await LockMember(memberId);
        var booking = await Reservations.SingleAsync(x => x.Id == id);
        if (booking.Status == status) return;
        if (booking.Status == "Cancelled" || booking.Session.Cancelled) throw new ApiException(409, "Cette réservation est annulée.");
        if (booking.Session.EndsAt > Now) throw new ApiException(409, "La séance doit être terminée avant de déclarer la présence.");
        var old = booking.Status; var counter = await Counter(memberId);
        if (old == "Absent") {
            counter.TotalAbsences = Math.Max(0, counter.TotalAbsences - 1);
            if (booking.AbsenceEpoch == counter.SanctionEpoch) counter.SanctionAbsences = Math.Max(0, counter.SanctionAbsences - 1);
            booking.AbsenceEpoch = null;
        }
        if (status == "Absent") { counter.TotalAbsences++; counter.SanctionAbsences++; booking.AbsenceEpoch = counter.SanctionEpoch; }
        booking.Status = status; booking.AttendanceAt = Now; booking.AttendanceByUserId = actor; booking.UpdatedAt = Now;
        Audit(old == "Confirmed" ? status : "AttendanceCorrected", actor, memberId, id, $"{old} → {status}");
    }
    public async Task AttendanceBatch(Guid sessionId, SpinAttendanceBatch input, Guid actor)
    {
        if (input.Entries.Select(x => x.ReservationId).Distinct().Count() != input.Entries.Count) throw new ApiException(400, "Réservation en double.");
        await using var tx = await db.Database.BeginTransactionAsync(); await LockRoom();
        var ids = input.Entries.Select(x => x.ReservationId).ToList();
        if (await db.Set<SpinReservation>().CountAsync(x => x.SessionId == sessionId && ids.Contains(x.Id)) != ids.Count) throw new ApiException(400, "Réservation hors de cette séance.");
        foreach (var item in input.Entries.OrderBy(x => x.ReservationId)) await ApplyAttendance(item.ReservationId, item.Status, actor);
        await db.SaveChangesAsync(); await tx.CommitAsync();
    }
    public async Task Reset(Guid memberId, Guid actor)
    {
        await using var tx = await db.Database.BeginTransactionAsync();
        await LockRoom(); await LockMember(memberId); var counter = await Counter(memberId);
        Audit("SanctionReset", actor, memberId, details: $"Previous sanction count: {counter.SanctionAbsences}");
        counter.SanctionAbsences = 0; counter.SanctionEpoch++; await db.SaveChangesAsync(); await tx.CommitAsync();
    }
    public async Task<object> Participants(Guid sessionId)
    {
        var policy = await Policy();
        return (await Reservations.AsNoTracking().Include(x => x.Member).Where(x => x.SessionId == sessionId).OrderBy(x => x.BikeNumber).ToListAsync()).Select(x => new { x.MemberId, FirstName = x.Member.FirstName, LastName = x.Member.LastName, Reservation = Dto(x, policy) }).ToList();
    }
    public async Task<object> AuditHistory(Guid memberId) => await db.Set<SpinAudit>().AsNoTracking().Where(x => x.MemberId == memberId).OrderByDescending(x => x.CreatedAt).ToListAsync();
}
