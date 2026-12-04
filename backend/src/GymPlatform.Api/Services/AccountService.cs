using System.Globalization;
using System.Text;
using System.Text.RegularExpressions;
using GymPlatform.Api.Auth;
using GymPlatform.Api.Contracts;
using GymPlatform.Domain;
using GymPlatform.Domain.Entities;
using GymPlatform.Infrastructure;
using Microsoft.AspNetCore.Identity;
using Microsoft.EntityFrameworkCore;

namespace GymPlatform.Api.Services;

public class AccountService(GymDbContext db, IPasswordHasher<UserAccount> hasher, IConfiguration configuration, TimeProvider clock)
{
    IQueryable<UserAccount> Accounts => db.UserAccounts.Include(a => a.Member).Include(a => a.StaffUser);
    DateTime Now => clock.GetUtcNow().UtcDateTime;
    static bool MatchesRole(UserAccount a, string role) => role == AccountRoles.Employee ? a.Role is AccountRoles.Employee or AccountRoles.Admin : a.Role == role;
    public static AccountDto Dto(UserAccount a) => new(a.Id, a.Email, a.Role, a.IsActive, a.MustChangePassword, a.MemberId, a.Member?.MemberNumber,
        a.Member?.FirstName ?? a.StaffUser?.FirstName ?? "", a.Member?.LastName ?? a.StaffUser?.LastName ?? "", a.Phone, a.CreatedAt, a.LastLoginAt, a.Username);
    public static string Slug(string value) => Regex.Replace(new string(value.Normalize(NormalizationForm.FormD).Where(c => CharUnicodeInfo.GetUnicodeCategory(c) != UnicodeCategory.NonSpacingMark).ToArray()).ToLowerInvariant(), "[^a-z0-9]+", ".").Trim('.');
    public async Task<string> Suggest(string? first, string? last)
    {
        var root = Slug($"{first}.{last}"); if (root.Length == 0) root = "gympark";
        root = root[..Math.Min(80, root.Length)];
        var value = root; var suffix = 1;
        while (await db.UserAccounts.AnyAsync(a => a.Username == value)) value = $"{root}.{++suffix}";
        return value;
    }
    public static void UpdateSearch(UserAccount a) => a.SearchText = Slug($"{a.Member?.FirstName ?? a.StaffUser?.FirstName} {a.Member?.LastName ?? a.StaffUser?.LastName} {a.Username} {a.Phone} {a.Email}");
    async Task<string> Username(string? username, string? first, string? last, Guid? except = null)
    {
        var value = string.IsNullOrWhiteSpace(username) ? await Suggest(first, last) : username.Trim().ToLowerInvariant();
        if (!Regex.IsMatch(value, "^[a-z0-9]+(?:[._-][a-z0-9]+)*$") || value.Length > 100) throw new ApiException(400, "Le username doit contenir des lettres sans accents, chiffres, points, tirets ou underscores.");
        if (await db.UserAccounts.AnyAsync(a => a.Username == value && a.Id != except)) throw new ApiException(409, "Ce username est déjà utilisé.");
        return value;
    }
    // Serialize all staff/account mutations; also protects two simultaneous last-admin changes.
    async Task LockAccounts() => await db.Database.ExecuteSqlRawAsync("SELECT pg_advisory_xact_lock(746392802)");
    void Audit(string action, UserAccount a, Guid? actor, string details = "")
    {
        if (actor.HasValue) db.Add(new SpinAudit { ActorUserId = actor.Value, Action = action, EntityType = "Account", EntityId = a.Id.ToString(), MemberId = a.MemberId, Details = details, CreatedAt = Now });
    }
    public async Task<PageDto<AccountDto>> List(string role, string? search, bool? active, int page = 1, int pageSize = 20, bool sanctioned = false)
    {
        page = Math.Max(page, 1); pageSize = Math.Clamp(pageSize, 1, 100);
        var query = Accounts.Where(a => role == AccountRoles.Employee ? a.Role != AccountRoles.Member : a.Role == role);
        if (active.HasValue) query = query.Where(a => a.IsActive == active.Value);
        if (sanctioned) {
            var policy = await db.Set<SpinPolicy>().SingleAsync();
            query = query.Where(a => policy.SanctionsEnabled && db.Set<SpinMemberCounter>().Any(c => c.MemberId == a.MemberId && c.SanctionAbsences >= policy.SanctionThreshold));
        }
        if (!string.IsNullOrWhiteSpace(search)) {
            var term = Slug(search);
            query = query.Where(a => a.SearchText.Contains(term));
        }
        var total = await query.CountAsync();
        var rows = await query.OrderByDescending(a => a.CreatedAt).ThenBy(a => a.Id).Skip((page - 1) * pageSize).Take(pageSize).ToListAsync();
        return new(rows.Select(Dto).ToList(), total, page, pageSize);
    }
    public async Task<UserAccount> Find(Guid id, string role)
    {
        var a = await Accounts.SingleOrDefaultAsync(a => a.Id == id);
        return a is not null && MatchesRole(a, role) ? a : throw new ApiException(404, "Compte introuvable.");
    }
    void SetPassword(UserAccount a, string password)
    {
        a.PasswordHash = hasher.HashPassword(a, password); a.MustChangePassword = true;
        a.TemporaryPasswordExpiresAt = Now.AddHours(Math.Clamp(configuration.GetValue<int?>("Auth:TemporaryPasswordHours") ?? 72, 1, 8760));
        a.SessionVersion++; a.LockedUntil = null; a.FailedLoginAttempts = 0;
    }
    public async Task<ProvisionedAccountDto> Create(CreateAccountRequest input, string role, Guid? creator)
    {
        await using var tx = db.Database.CurrentTransaction is null ? await db.Database.BeginTransactionAsync() : null;
        await LockAccounts();
        var normalized = AuthService.Normalize(input.Email);
        if (await db.UserAccounts.AnyAsync(a => a.NormalizedEmail == normalized)) throw new ApiException(409, "Cet email est déjà utilisé.");
        if (role == AccountRoles.Employee && input.IsAdmin) role = AccountRoles.Admin;
        var account = new UserAccount { Email = input.Email.Trim(), NormalizedEmail = normalized, Role = role, CreatedByUserId = creator,
            Username = await Username(input.Username, input.FirstName ?? input.Email.Split('@')[0], input.LastName), Phone = input.Phone?.Trim() ?? "", IsActive = input.IsActive };
        if (role == AccountRoles.Member) {
            var member = new Member { FirstName = input.FirstName?.Trim() ?? "", LastName = input.LastName?.Trim() ?? "", Phone = account.Phone, Email = account.Email, IsSuspended = !input.IsActive, MemberNumber = "GP-" + Guid.NewGuid().ToString("N").ToUpperInvariant(), ReferralCode = Guid.NewGuid().ToString("N") };
            account.Member = member; account.MemberId = member.Id;
        } else {
            var staff = new StaffUser { FirstName = input.FirstName?.Trim() ?? "", LastName = input.LastName?.Trim() ?? "", Email = account.Email, Active = input.IsActive, Role = role == AccountRoles.Admin ? StaffRole.SuperAdmin : StaffRole.Reception };
            account.StaffUser = staff; account.StaffUserId = staff.Id;
        }
        UpdateSearch(account);
        var temporary = AuthService.TemporaryPassword(); SetPassword(account, temporary);
        db.UserAccounts.Add(account); Audit("AccountCreated", account, creator, $"Role: {role}; Active: {input.IsActive}");
        await db.SaveChangesAsync(); if (tx is not null) await tx.CommitAsync(); return new(Dto(account), temporary);
    }
    async Task ProtectLastAdmin(UserAccount account, bool active, string role)
    {
        if (account.Role == AccountRoles.Admin && account.IsActive && (!active || role != AccountRoles.Admin) && !await db.UserAccounts.AnyAsync(a => a.Id != account.Id && a.Role == AccountRoles.Admin && a.IsActive))
            throw new ApiException(409, "Le dernier administrateur actif ne peut pas être désactivé ou rétrogradé.");
    }
    public async Task<AccountDto> Edit(Guid id, string role, EditProfileRequest input, Guid actor)
    {
        await using var tx = await db.Database.BeginTransactionAsync(); await LockAccounts();
        var a = await Find(id, role); var normalized = AuthService.Normalize(input.Email);
        if (await db.UserAccounts.AnyAsync(u => u.Id != id && u.NormalizedEmail == normalized)) throw new ApiException(409, "Cet email est déjà utilisé.");
        var newRole = role == AccountRoles.Member ? AccountRoles.Member : input.IsAdmin ? AccountRoles.Admin : AccountRoles.Employee;
        await ProtectLastAdmin(a, input.IsActive, newRole);
        Audit("AccountUpdated", a, actor, System.Text.Json.JsonSerializer.Serialize(new { before = Dto(a), after = input }));
        if (a.Role != newRole) Audit("RoleChanged", a, actor, $"{a.Role} → {newRole}");
        if (a.IsActive != input.IsActive) Audit(input.IsActive ? "AccountActivated" : "AccountDeactivated", a, actor);
        a.Username = await Username(input.Username ?? a.Username, input.FirstName, input.LastName, id);
        a.Email = input.Email.Trim(); a.NormalizedEmail = normalized; a.Phone = input.Phone?.Trim() ?? ""; a.Role = newRole; a.IsActive = input.IsActive;
        a.SessionVersion++; a.UpdatedAt = Now; a.UpdatedByUserId = actor;
        if (a.Member is { } m) { m.Email = a.Email; m.FirstName = input.FirstName?.Trim() ?? ""; m.LastName = input.LastName?.Trim() ?? ""; m.Phone = a.Phone; m.IsSuspended = !a.IsActive; }
        if (a.StaffUser is { } s) { s.Email = a.Email; s.FirstName = input.FirstName?.Trim() ?? ""; s.LastName = input.LastName?.Trim() ?? ""; s.Active = a.IsActive; s.Role = newRole == AccountRoles.Admin ? StaffRole.SuperAdmin : StaffRole.Reception; }
        UpdateSearch(a); await db.SaveChangesAsync(); await tx.CommitAsync(); return Dto(a);
    }
    public async Task<AccountDto> SetActive(Guid id, string role, bool active, Guid actor)
    {
        await using var tx = await db.Database.BeginTransactionAsync(); await LockAccounts(); var a = await Find(id, role);
        await ProtectLastAdmin(a, active, a.Role);
        a.IsActive = active; a.SessionVersion++; a.UpdatedAt = Now; a.UpdatedByUserId = actor;
        if (a.Member is { } m) m.IsSuspended = !active;
        if (a.StaffUser is { } s) s.Active = active;
        Audit(active ? "AccountActivated" : "AccountDeactivated", a, actor);
        UpdateSearch(a); await db.SaveChangesAsync(); await tx.CommitAsync(); return Dto(a);
    }
    public async Task<ProvisionedAccountDto> Reset(Guid id, string role, Guid actor)
    {
        await using var tx = await db.Database.BeginTransactionAsync(); await LockAccounts();
        var a = await Find(id, role); var temporary = AuthService.TemporaryPassword(); SetPassword(a, temporary);
        a.UpdatedAt = Now; a.UpdatedByUserId = actor; Audit("PasswordReset", a, actor);
        await db.SaveChangesAsync(); await tx.CommitAsync(); return new(Dto(a), temporary);
    }
}
