using GymPlatform.Api.Auth;
using GymPlatform.Api.Contracts;
using GymPlatform.Api.Services;
using Microsoft.AspNetCore.Authorization;
using Microsoft.AspNetCore.Mvc;
namespace GymPlatform.Api.Controllers;

[ApiController, Route("api/spinning"), Authorize(Policy = Policies.Ready)]
public class SpinningController(SpinningService service) : ControllerBase
{
    [HttpGet("sessions")] public Task<List<SpinSessionDto>> Sessions() => service.Sessions();
    [HttpGet("sessions/{id:guid}")] public Task<SpinSessionDetail> Session(Guid id) => service.Session(id, User.IsInRole("MEMBER") ? User.OwnMemberId() : null);
    [HttpGet("me"), Authorize(Policy = Policies.Member)] public Task<SpinDashboardDto> Dashboard() => service.Dashboard(User.OwnMemberId());
    [HttpGet("reservations"), Authorize(Policy = Policies.Member)] public Task<List<SpinReservationDto>> Reservations() => service.Mine(User.OwnMemberId());
    [HttpPost("sessions/{id:guid}/reservations"), Authorize(Policy = Policies.Member)] public Task<SpinReservationDto> Book(Guid id, SpinBookInput input) => service.Book(id, input.BikeId, User.OwnMemberId());
    [HttpDelete("reservations/{id:guid}"), Authorize(Policy = Policies.Member)] public async Task<IActionResult> Cancel(Guid id) { await service.Cancel(id, User.OwnMemberId()); return NoContent(); }
    [HttpGet("layouts"), Authorize(Policy = Policies.Staff)] public Task<List<SpinLayoutDto>> Layouts() => service.Layouts();
    [HttpPost("layouts"), Authorize(Policy = Policies.Staff)] public Task<SpinLayoutDto> Layout(SpinLayoutInput input) => service.CreateLayout(input, User.UserId());
    [HttpPost("sessions"), Authorize(Policy = Policies.Staff)] public Task<SpinSessionDto> CreateSession(SpinSessionInput input) => service.CreateSession(input, User.UserId());
    [HttpGet("sessions/{id:guid}/reservations"), Authorize(Policy = Policies.Staff)] public Task<object> Participants(Guid id) => service.Participants(id);
    [HttpPost("reservations/{id:guid}/attendance"), Authorize(Policy = Policies.Staff)] public async Task<IActionResult> Attendance(Guid id, SpinAttendanceInput input) { await service.Attendance(id, input.Status, User.UserId()); return NoContent(); }
    [HttpPost("members/{id:guid}/reset-sanction"), Authorize(Policy = Policies.Staff)] public async Task<IActionResult> Reset(Guid id) { await service.Reset(id, User.UserId()); return NoContent(); }
    [HttpGet("members/{id:guid}/audit"), Authorize(Policy = Policies.Staff)] public Task<object> Audit(Guid id) => service.AuditHistory(id);
    [HttpGet("policy"), Authorize(Policy = Policies.Admin)] public Task<GymPlatform.Domain.Entities.SpinPolicy> Policy() => service.Policy();
    [HttpPut("policy"), Authorize(Policy = Policies.Admin)] public Task<GymPlatform.Domain.Entities.SpinPolicy> Policy(SpinPolicyInput input) => service.SetPolicy(input, User.UserId());
    [HttpGet("overview"), Authorize(Policy = Policies.Staff)] public Task<object> Overview() => service.Overview();
    [HttpGet("members/{id:guid}"), Authorize(Policy = Policies.Staff)] public Task<object> Member(Guid id) => service.MemberDetails(id);
    [HttpGet("manage/sessions"), Authorize(Policy = Policies.Staff)] public Task<List<SpinSessionDto>> Manage(DateOnly? from, DateOnly? to) => service.ManageSessions(from, to);
    [HttpPost("schedule/preview"), Authorize(Policy = Policies.Staff)] public Task<object> Preview(SpinScheduleInput input) => service.PreviewSchedule(input);
    [HttpPost("schedule"), Authorize(Policy = Policies.Staff)] public Task<object> Schedule(SpinScheduleInput input) => service.Schedule(input, User.UserId());
    [HttpPut("sessions/{id:guid}"), Authorize(Policy = Policies.Staff)] public async Task<IActionResult> Edit(Guid id, SpinSessionInput input) { await service.EditSession(id, input, User.UserId()); return NoContent(); }
    [HttpPost("sessions/{id:guid}/cancel"), Authorize(Policy = Policies.Staff)] public async Task<IActionResult> CancelSession(Guid id) { await service.CancelSession(id, User.UserId()); return NoContent(); }
    [HttpPost("sessions/{id:guid}/staff-reservations"), Authorize(Policy = Policies.Staff)] public Task<SpinReservationDto> StaffBook(Guid id, SpinStaffBookInput input) => service.Book(id, input.BikeId, input.MemberId, User.UserId());
    [HttpPost("sessions/{id:guid}/attendance"), Authorize(Policy = Policies.Staff)] public async Task<IActionResult> Batch(Guid id, SpinAttendanceBatch input) { await service.AttendanceBatch(id, input, User.UserId()); return NoContent(); }
    [HttpGet("audit"), Authorize(Policy = Policies.Admin)] public Task<object> GlobalAudit(int page = 1) => service.GlobalAudit(page);
}
