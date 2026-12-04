using GymPlatform.Api.Contracts;
using GymPlatform.Domain.Entities;
using Microsoft.EntityFrameworkCore;
namespace GymPlatform.Api.Services;

public partial class SpinningService
{
    public async Task<object> Overview()
    {
        var policy = await Policy(); var next = (await Sessions()).FirstOrDefault();
        return new {
            activeMembers = await db.UserAccounts.CountAsync(a => a.Role == AccountRoles.Member && a.IsActive),
            inactiveMembers = await db.UserAccounts.CountAsync(a => a.Role == AccountRoles.Member && !a.IsActive),
            sanctionedMembers = policy.SanctionsEnabled ? await db.Set<SpinMemberCounter>().CountAsync(x => x.SanctionAbsences >= policy.SanctionThreshold) : 0,
            nextSession = next
        };
    }
    public async Task<object> MemberDetails(Guid id)
    {
        if (!await db.Members.AnyAsync(x => x.Id == id)) throw new ApiException(404, "Adhérent introuvable.");
        return new { overview = await Dashboard(id), completedCourses = await db.Set<SpinReservation>().CountAsync(x => x.MemberId == id && x.Status == "Present"), reservations = await Mine(id) };
    }
    public Task<List<SpinSessionDto>> ManageSessions(DateOnly? from, DateOnly? to)
    {
        var start = (from ?? DateOnly.FromDateTime(Now).AddDays(-30)).ToDateTime(TimeOnly.MinValue, DateTimeKind.Utc);
        var end = (to ?? DateOnly.FromDateTime(Now).AddYears(1)).ToDateTime(TimeOnly.MaxValue, DateTimeKind.Utc);
        return db.Set<SpinSession>().AsNoTracking().Where(x => x.StartsAt >= start && x.StartsAt <= end).OrderBy(x => x.StartsAt)
            .Select(x => new SpinSessionDto(x.Id, x.StartsAt, x.EndsAt, x.LayoutId, x.Layout.Bikes.Count, x.Layout.Bikes.Count - db.Set<SpinReservation>().Count(r => r.SessionId == x.Id && r.Status != "Cancelled"), x.Cancelled)).ToListAsync();
    }
    static readonly TimeZoneInfo Tunis = TimeZoneInfo.FindSystemTimeZoneById("Africa/Tunis");
    List<(DateTime Start, DateTime End)> Occurrences(SpinScheduleInput input)
    {
        if (input.EndDate < input.StartDate || input.EndTime <= input.StartTime || input.Weekdays is null || input.Weekdays.Count == 0 || input.Weekdays.Any(x => x < 0 || x > 6)) throw new ApiException(400, "Dates, horaires ou jours de la semaine invalides.");
        var list = new List<(DateTime, DateTime)>();
        for (var date = input.StartDate; ; date = date.AddDays(1)) {
            if (input.Weekdays.Contains((int)date.DayOfWeek)) {
                var start = TimeZoneInfo.ConvertTimeToUtc(date.ToDateTime(input.StartTime), Tunis);
                var end = TimeZoneInfo.ConvertTimeToUtc(date.ToDateTime(input.EndTime), Tunis);
                if (start <= Now) throw new ApiException(400, "Toutes les séances doivent être futures.");
                list.Add((start, end));
            }
            if (date == input.EndDate) break;
        }
        if (list.Count == 0) throw new ApiException(400, "Aucune séance ne correspond aux jours sélectionnés.");
        return list;
    }
    async Task CheckSchedule(Guid layoutId, List<(DateTime Start, DateTime End)> dates, Guid? except = null)
    {
        if (!await db.Set<SpinLayoutBike>().AnyAsync(x => x.LayoutId == layoutId)) throw new ApiException(400, "Enregistrez d’abord un plan de salle.");
        var start = dates.Min(x => x.Start); var end = dates.Max(x => x.End);
        var sessions = await db.Set<SpinSession>().AsNoTracking().Where(x => x.Id != except && !x.Cancelled && x.StartsAt < end && x.EndsAt > start).ToListAsync();
        if (dates.Any(d => sessions.Any(s => s.StartsAt < d.End && s.EndsAt > d.Start))) throw new ApiException(409, "Une séance occupe déjà la salle sur un créneau demandé. Aucune séance n’a été créée.");
    }
    public async Task<object> PreviewSchedule(SpinScheduleInput input)
    {
        var dates = Occurrences(input); await CheckSchedule(input.LayoutId, dates);
        return new { count = dates.Count, capacity = await db.Set<SpinLayoutBike>().CountAsync(x => x.LayoutId == input.LayoutId) };
    }
    public async Task<object> Schedule(SpinScheduleInput input, Guid actor)
    {
        var dates = Occurrences(input);
        await using var tx = await db.Database.BeginTransactionAsync(); await LockRoom(); await CheckSchedule(input.LayoutId, dates);
        foreach (var date in dates) {
            var session = new SpinSession { LayoutId = input.LayoutId, StartsAt = date.Start, EndsAt = date.End, CreatedAt = Now, CreatedByUserId = actor };
            db.Add(session); Audit("SessionCreated", actor, details: $"{session.Id}; {date.Start:O}–{date.End:O}");
        }
        await db.SaveChangesAsync(); await tx.CommitAsync(); return new { count = dates.Count };
    }
    public async Task EditSession(Guid id, SpinSessionInput input, Guid actor)
    {
        await using var tx = await db.Database.BeginTransactionAsync(); await LockRoom();
        var session = await db.Set<SpinSession>().SingleOrDefaultAsync(x => x.Id == id) ?? throw new ApiException(404, "Séance introuvable.");
        if (session.Cancelled || session.StartsAt <= Now || input.StartsAt.UtcDateTime <= Now || input.EndsAt <= input.StartsAt) throw new ApiException(409, "Seule une séance future, non annulée, peut être modifiée.");
        if (input.LayoutId != session.LayoutId) throw new ApiException(409, "Le plan d’une séance reste figé pour protéger les vélos réservés.");
        await CheckSchedule(session.LayoutId, [(input.StartsAt.UtcDateTime, input.EndsAt.UtcDateTime)], id);
        Audit("SessionUpdated", actor, details: $"{id}; {session.StartsAt:O}–{session.EndsAt:O} → {input.StartsAt:O}–{input.EndsAt:O}");
        session.StartsAt = input.StartsAt.UtcDateTime; session.EndsAt = input.EndsAt.UtcDateTime; session.UpdatedAt = Now;
        await db.SaveChangesAsync(); await tx.CommitAsync();
    }
    public async Task CancelSession(Guid id, Guid actor)
    {
        await using var tx = await db.Database.BeginTransactionAsync(); await LockRoom();
        var session = await db.Set<SpinSession>().SingleOrDefaultAsync(x => x.Id == id) ?? throw new ApiException(404, "Séance introuvable.");
        if (session.Cancelled) { await tx.CommitAsync(); return; }
        if (session.EndsAt <= Now) throw new ApiException(409, "Une séance terminée ne peut plus être annulée; utilisez la correction des présences.");
        session.Cancelled = true; session.UpdatedAt = Now;
        await db.Set<SpinReservation>().Where(x => x.SessionId == id && x.Status == "Confirmed").ExecuteUpdateAsync(u => u.SetProperty(x => x.Status, "Cancelled").SetProperty(x => x.CancelledAt, Now).SetProperty(x => x.UpdatedAt, Now));
        Audit("SessionCancelled", actor, details: id.ToString()); await db.SaveChangesAsync(); await tx.CommitAsync();
    }
    public async Task<object> GlobalAudit(int page = 1)
    {
        page = Math.Max(1, page);
        var query = db.Set<SpinAudit>().AsNoTracking();
        var rows = await query.OrderByDescending(x => x.CreatedAt).ThenBy(x => x.Id).Skip((page - 1) * 50).Take(50)
            .Join(db.UserAccounts, a => a.ActorUserId, u => u.Id, (a, u) => new { a.Id, a.Action, a.EntityType, a.EntityId, a.MemberId, a.ReservationId, a.Details, a.CreatedAt, actor = u.Username }).ToListAsync();
        return new { items = rows, total = await query.CountAsync(), page, pageSize = 50 };
    }
}
