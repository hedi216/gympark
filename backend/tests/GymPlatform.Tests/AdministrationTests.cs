using System.Net;
using System.Net.Http.Json;
using System.Text.Json;
using GymPlatform.Domain.Entities;
using GymPlatform.Infrastructure;
using Microsoft.EntityFrameworkCore;
using Microsoft.Extensions.DependencyInjection;
using Xunit;

public class AdministrationTests : IAsyncLifetime
{
    readonly SpinTestApp app = new();
    const string Password = "GymPark-PhaseTwo-2026!";
    public Task InitializeAsync() => app.InitializeAsync();
    public Task DisposeAsync() => ((IAsyncLifetime)app).DisposeAsync();
    static Guid Id(JsonElement j) => j.GetProperty("id").GetGuid();
    static Task<HttpResponseMessage> Post(HttpClient c, string path, object? data = null) => c.PostAsJsonAsync("/api/" + path, data ?? new {});
    static async Task<JsonElement> Json(HttpResponseMessage r) { Assert.True(r.IsSuccessStatusCode, $"{r.StatusCode}: {await r.Content.ReadAsStringAsync()}"); return await r.Content.ReadFromJsonAsync<JsonElement>(); }
    static async Task Ok(HttpResponseMessage r) => Assert.True(r.IsSuccessStatusCode, $"{r.StatusCode}: {await r.Content.ReadAsStringAsync()}");
    static async Task<JsonElement> Get(HttpClient c, string path) => await Json(await c.GetAsync("/api/" + path));
    async Task<HttpClient> Login(string username, string password, bool change = true)
    {
        var c = app.Client(); var user = await Json(await Post(c,"auth/login",new {email=username,password}));
        if (change && user.GetProperty("mustChangePassword").GetBoolean()) await Ok(await Post(c,"auth/change-password",new {currentPassword=password,newPassword=Password,confirmPassword=Password}));
        return c;
    }
    async Task<(HttpClient Client, JsonElement Account, string Temporary)> Create(HttpClient admin, string kind, string username, bool isAdmin=false)
    {
        var result=await Json(await Post(admin,kind,new {email=$"{username}@test.local",firstName="Hédi",lastName="Ben Ali",username,phone="20123456",isActive=true,isAdmin}));
        var temporary=result.GetProperty("temporaryPassword").GetString()!;
        return (await Login(username,temporary),result.GetProperty("account"),temporary);
    }
    [Fact]
    public async Task Accounts_usernames_roles_expiry_and_last_admin_are_enforced()
    {
        using var admin=await Login("admin@test.local",app.Password);var (staff,employee,_)=await Create(admin,"employees","employe");using var staffScope=staff;
        var (member,account,temporary)=await Create(staff,"members","hedi.ben.ali");using var memberScope=member;
        Assert.Equal("hedi.ben.ali",account.GetProperty("username").GetString());
        Assert.Equal(HttpStatusCode.Forbidden,(await Post(staff,"employees",new {email="no@test.local"})).StatusCode);
        foreach(var path in new[]{"employees","spinning/policy","spinning/audit","settings/pricing"})Assert.Equal(HttpStatusCode.Forbidden,(await staff.GetAsync("/api/"+path)).StatusCode);
        Assert.Equal(HttpStatusCode.Conflict,(await Post(staff,"members",new {email="new@test.local",username="HEDI.BEN.ALI"})).StatusCode);
        var suggestion=await Get(staff,"members/suggest-username?firstName=H%C3%A9di&lastName=Ben%20Ali");Assert.Equal("hedi.ben.ali.2",suggestion.GetProperty("username").GetString());
        foreach(var search in new[]{"Hédi","ben","hedi.ben.ali","20123456","hedi.ben.ali@test.local"}) Assert.Equal(1,(await Get(staff,"members?search="+Uri.EscapeDataString(search))).GetProperty("total").GetInt32());
        Assert.Equal(HttpStatusCode.Forbidden,(await Post(member,$"members/{Id(account)}/reset-password")).StatusCode);
        var reset=await Json(await Post(staff,$"members/{Id(account)}/reset-password"));
        Assert.Equal(HttpStatusCode.Unauthorized,(await member.GetAsync("/api/auth/me")).StatusCode);
        var resetPassword=reset.GetProperty("temporaryPassword").GetString()!;
        using var restricted=await Login("hedi.ben.ali",resetPassword,false);
        Assert.Equal(HttpStatusCode.Forbidden,(await restricted.GetAsync("/api/spinning/me")).StatusCode);
        Assert.Equal(HttpStatusCode.ServiceUnavailable,(await Post(staff,$"members/{Id(account)}/send-credentials",new {temporaryPassword=resetPassword})).StatusCode);
        await Ok(await Post(staff,$"members/{Id(account)}/deactivate"));
        Assert.Equal(HttpStatusCode.Unauthorized,(await restricted.GetAsync("/api/auth/me")).StatusCode);
        await Ok(await Post(staff,$"members/{Id(account)}/reactivate"));
        app.Clock.Set(app.Clock.GetUtcNow().AddHours(73));
        using var expired=app.Client();Assert.Equal(HttpStatusCode.Unauthorized,(await Post(expired,"auth/login",new {email="hedi.ben.ali",password=resetPassword})).StatusCode);
        var (admin2,second,_) = await Create(admin,"employees","admin.second",true); using var admin2Scope=admin2;
        Assert.Equal("ADMIN",second.GetProperty("role").GetString());
        var original=await Get(admin,"auth/me");
        var race=await Task.WhenAll(Post(admin,$"employees/{Id(original)}/deactivate"),Post(admin2,$"employees/{Id(second)}/deactivate"));
        Assert.Single(race,r=>r.IsSuccessStatusCode);Assert.Single(race,r=>r.StatusCode==HttpStatusCode.Conflict);
        using var scope=app.Services.CreateScope();var db=scope.ServiceProvider.GetRequiredService<GymDbContext>();
        Assert.Equal(1,await db.UserAccounts.CountAsync(a=>a.Role=="ADMIN"&&a.IsActive));
        var active=await db.UserAccounts.SingleAsync(a=>a.Role=="ADMIN"&&a.IsActive);var survivor=active.Id==Id(original)?admin:admin2;
        var denied=await survivor.PutAsJsonAsync($"/api/employees/{active.Id}",new {email=active.Email,username=active.Username,isActive=true,isAdmin=false});Assert.Equal(HttpStatusCode.Conflict,denied.StatusCode);
        var audit=await Get(survivor,"spinning/audit");Assert.DoesNotContain(resetPassword,audit.ToString());Assert.DoesNotContain(temporary,audit.ToString());
        Assert.Contains(audit.GetProperty("items").EnumerateArray(),a=>a.GetProperty("action").GetString()=="PasswordReset");
    }
    [Fact]
    public async Task Scheduling_layout_protection_corrections_policy_and_staff_booking_work_together()
    {
        using var admin=await Login("admin@test.local",app.Password);var(staff,_,_)=await Create(admin,"employees","coach");using var s=staff;var(member,account,_)=await Create(staff,"members","cycliste");using var m=member;
        var memberId=account.GetProperty("memberId").GetGuid();
        var layout=await Json(await Post(staff,"spinning/layouts",new {bikes=new[]{new{row=0,column=0},new{row=1,column=0},new{row=1,column=1}}}));
        var bike=layout.GetProperty("bikes")[0].GetProperty("bikeId").GetGuid();
        var first=DateOnly.FromDateTime(app.Clock.GetUtcNow().UtcDateTime).AddDays(2);var weekdays=Enumerable.Range(0,7).ToArray();
        var input=new{layoutId=Id(layout),startDate=first,endDate=first.AddDays(3),weekdays,startTime="18:00:00",endTime="19:00:00"};
        Assert.Equal(4,(await Json(await Post(staff,"spinning/schedule/preview",input))).GetProperty("count").GetInt32());
        var race=await Task.WhenAll(Post(staff,"spinning/schedule",input),Post(admin,"spinning/schedule",input));Assert.Single(race,x=>x.IsSuccessStatusCode);Assert.Single(race,x=>x.StatusCode==HttpStatusCode.Conflict);
        var sessions=(await Get(staff,"spinning/manage/sessions")).EnumerateArray().ToArray();Assert.Equal(4,sessions.Length);Assert.Equal(17,sessions[0].GetProperty("startsAt").GetDateTime().Hour);
        var bookings=new List<JsonElement>();foreach(var session in sessions)bookings.Add(await Json(await Post(staff,$"spinning/sessions/{Id(session)}/staff-reservations",new{memberId,bikeId=bike})));
        Assert.Equal(HttpStatusCode.Conflict,(await Post(member,$"spinning/sessions/{Id(sessions[0])}/reservations",new{bikeId=bike})).StatusCode);
        Assert.Equal(HttpStatusCode.Conflict,(await Post(staff,"spinning/layouts",new{baseLayoutId=Id(layout),bikes=new[]{new{row=0,column=0}}})).StatusCode);
        var revised=await Json(await Post(staff,"spinning/layouts",new{baseLayoutId=Id(layout),bikes=new object[]{new{bikeId=bike,row=0,column=1},new{row=1,column=0}}}));Assert.Equal(2,revised.GetProperty("bikes").GetArrayLength());
        Assert.Equal(3,(await Get(member,$"spinning/sessions/{Id(sessions[0])}")).GetProperty("bikes").GetArrayLength());
        Assert.Equal(HttpStatusCode.Conflict,(await Post(staff,"spinning/layouts",new{baseLayoutId=Id(layout),bikes=new[]{new{bikeId=bike,row=0,column=0}}})).StatusCode);
        await Ok(await staff.PutAsJsonAsync($"/api/spinning/sessions/{Id(sessions[3])}",new{layoutId=Id(layout),startsAt=sessions[3].GetProperty("startsAt").GetDateTimeOffset().AddHours(2),endsAt=sessions[3].GetProperty("endsAt").GetDateTimeOffset().AddHours(2)}));
        await Ok(await Post(staff,$"spinning/sessions/{Id(sessions[3])}/cancel"));Assert.Equal("Cancelled",(await Get(member,"spinning/reservations"))[3].GetProperty("status").GetString());
        app.Clock.Set(sessions[1].GetProperty("endsAt").GetDateTimeOffset().AddMinutes(1));
        foreach(var b in bookings.Take(2))await Ok(await Post(staff,$"spinning/reservations/{Id(b)}/attendance",new{status="Absent"}));
        Assert.False((await Get(member,"spinning/me")).GetProperty("bookingAllowed").GetBoolean());
        var extra=await Json(await Post(staff,"spinning/sessions",new{layoutId=Id(revised),startsAt=app.Clock.GetUtcNow().AddDays(10),endsAt=app.Clock.GetUtcNow().AddDays(10).AddHours(1)}));
        Assert.Equal(HttpStatusCode.Forbidden,(await Post(staff,$"spinning/sessions/{Id(extra)}/staff-reservations",new{memberId,bikeId=bike})).StatusCode);
        await Ok(await admin.PutAsJsonAsync("/api/spinning/policy",new{cancellationEnabled=true,cancellationDeadlineHours=1,sanctionsEnabled=true,sanctionThreshold=5}));Assert.True((await Get(member,"spinning/me")).GetProperty("bookingAllowed").GetBoolean());
        await Ok(await admin.PutAsJsonAsync("/api/spinning/policy",new{cancellationEnabled=true,cancellationDeadlineHours=1,sanctionsEnabled=false,sanctionThreshold=1}));Assert.True((await Get(member,"spinning/me")).GetProperty("bookingAllowed").GetBoolean());
        await Json(await Post(staff,$"spinning/sessions/{Id(extra)}/staff-reservations",new{memberId,bikeId=bike}));
        await Ok(await admin.PutAsJsonAsync("/api/spinning/policy",new{cancellationEnabled=true,cancellationDeadlineHours=1,sanctionsEnabled=true,sanctionThreshold=1}));Assert.False((await Get(member,"spinning/me")).GetProperty("bookingAllowed").GetBoolean());
        await Ok(await Post(staff,$"members/{Id(account)}/deactivate"));await Ok(await Post(staff,$"spinning/members/{memberId}/reset-sanction"));
        Assert.Equal(HttpStatusCode.Forbidden,(await Post(staff,$"spinning/sessions/{Id(extra)}/staff-reservations",new{memberId,bikeId=bike})).StatusCode);
        await Ok(await Post(staff,$"members/{Id(account)}/reactivate"));
        using var relog=await Login("cycliste",Password);
        app.Clock.Set(sessions[2].GetProperty("endsAt").GetDateTimeOffset().AddMinutes(1));
        await Ok(await Post(staff,$"spinning/sessions/{Id(sessions[2])}/attendance",new{entries=new[]{new{reservationId=Id(bookings[2]),status="Absent"}}}));
        await Ok(await Post(staff,$"spinning/reservations/{Id(bookings[0])}/attendance",new{status="Present"}));
        var dash=await Get(relog,"spinning/me");Assert.Equal(2,dash.GetProperty("totalAbsences").GetInt32());Assert.Equal(1,dash.GetProperty("sanctionAbsences").GetInt32());
        await Ok(await Post(staff,$"spinning/reservations/{Id(bookings[2])}/attendance",new{status="Present"}));
        await Ok(await Post(staff,$"spinning/reservations/{Id(bookings[2])}/attendance",new{status="Present"}));
        dash=await Get(relog,"spinning/me");Assert.Equal(1,dash.GetProperty("totalAbsences").GetInt32());Assert.Equal(0,dash.GetProperty("sanctionAbsences").GetInt32());Assert.True(dash.GetProperty("bookingAllowed").GetBoolean());
        Assert.Equal(HttpStatusCode.BadRequest,(await admin.PutAsJsonAsync("/api/spinning/policy",new{cancellationEnabled=true,cancellationDeadlineHours=0,sanctionThreshold=0})).StatusCode);
        Assert.Equal(2,(await Get(staff,$"spinning/members/{memberId}")).GetProperty("completedCourses").GetInt32());
    }
    [Fact]
    public async Task Public_prices_visibility_and_both_promotions_are_persisted_and_private_settings_protected()
    {
        using var admin=await Login("admin@test.local",app.Password);var(staff,_,_)=await Create(admin,"employees","pricing.staff");using var s=staff;using var anonymous=app.Client();
        var original=await Get(admin,"settings/pricing");Assert.Equal(8,original.GetProperty("prices").GetArrayLength());
        var prices=original.GetProperty("prices").EnumerateArray().Select(p=>new{id=p.GetProperty("id").GetString(),standardPrice=p.GetProperty("id").GetString()=="libre-1"?100.125m:p.GetProperty("standardPrice").GetDecimal(),promotionalPrice=50.001m}).ToArray();
        object Input(bool visible,bool enabled,string mode="Percentage",decimal percentage=20)=>new{visible,promotionEnabled=enabled,promotionTitle="Offre du club",promotionMode=mode,percentage,prices};
        Assert.Equal(HttpStatusCode.Forbidden,(await staff.PutAsJsonAsync("/api/settings/pricing",Input(true,true))).StatusCode);
        await Json(await admin.PutAsJsonAsync("/api/settings/pricing",Input(true,true)));
        var pub=await Get(anonymous,"public/pricing");var price=pub.GetProperty("prices").EnumerateArray().Single(p=>p.GetProperty("id").GetString()=="libre-1");Assert.Equal(80.100m,price.GetProperty("price").GetDecimal());Assert.Equal(100.125m,price.GetProperty("standardPrice").GetDecimal());Assert.DoesNotContain("member",pub.ToString(),StringComparison.OrdinalIgnoreCase);
        await Json(await admin.PutAsJsonAsync("/api/settings/pricing",Input(false,true)));Assert.Empty((await Get(anonymous,"public/pricing")).GetProperty("prices").EnumerateArray());
        Assert.Equal(8,(await Get(admin,"settings/pricing")).GetProperty("prices").GetArrayLength());
        await Json(await admin.PutAsJsonAsync("/api/settings/pricing",Input(true,true,"Custom")));Assert.All((await Get(anonymous,"public/pricing")).GetProperty("prices").EnumerateArray(),p=>Assert.Equal(50.001m,p.GetProperty("price").GetDecimal()));
        await Json(await admin.PutAsJsonAsync("/api/settings/pricing",Input(true,false)));Assert.All((await Get(anonymous,"public/pricing")).GetProperty("prices").EnumerateArray(),p=>Assert.Equal(p.GetProperty("standardPrice").GetDecimal(),p.GetProperty("price").GetDecimal()));
        Assert.Equal(HttpStatusCode.BadRequest,(await admin.PutAsJsonAsync("/api/settings/pricing",Input(true,true,"Percentage",101))).StatusCode);
        Assert.Equal(HttpStatusCode.BadRequest,(await admin.PutAsJsonAsync("/api/settings/pricing",new{visible=true,promotionEnabled=false,promotionTitle="Test",promotionMode="Custom",percentage=0,prices=new[]{new{id="invented",standardPrice=0,promotionalPrice=0}}})).StatusCode);
    }
}
