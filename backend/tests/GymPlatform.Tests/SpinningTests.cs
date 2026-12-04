using System.Net;
using System.Net.Http.Json;
using System.Text.Json;
using Microsoft.AspNetCore.Hosting;
using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.DependencyInjection.Extensions;
using Npgsql;
using Xunit;

public sealed class SpinClock : TimeProvider
{
    private DateTimeOffset now = DateTimeOffset.FromUnixTimeMilliseconds(DateTimeOffset.UtcNow.ToUnixTimeMilliseconds());
    public override DateTimeOffset GetUtcNow() => now;
    public void Set(DateTimeOffset value) => now = value;
}
public class SpinTestApp : TestApp
{
    public SpinClock Clock { get; } = new();
    protected override void ConfigureWebHost(IWebHostBuilder builder)
    {
        base.ConfigureWebHost(builder);
        builder.ConfigureServices(services => {
            services.RemoveAll<TimeProvider>();
            services.AddSingleton<TimeProvider>(Clock);
        });
    }
}

// Real HTTP authentication, migrations and PostgreSQL constraints; no in-memory database.
public class SpinningTests : IAsyncLifetime
{
    readonly SpinTestApp app = new();
    public Task InitializeAsync() => app.InitializeAsync();
    public Task DisposeAsync() => ((IAsyncLifetime)app).DisposeAsync();
    const string ChangedPassword = "GymPark-Spinning-Test-48!";
    static Guid Id(JsonElement value) => value.GetProperty("id").GetGuid();
    static Guid Bike(JsonElement layout, int index = 0) => layout.GetProperty("bikes")[index].GetProperty("bikeId").GetGuid();
    static async Task<JsonElement> Json(HttpResponseMessage response)
    {
        Assert.True(response.IsSuccessStatusCode, $"HTTP {(int)response.StatusCode}: {await response.Content.ReadAsStringAsync()}");
        return await response.Content.ReadFromJsonAsync<JsonElement>();
    }
    static async Task Success(HttpResponseMessage response) => Assert.True(response.IsSuccessStatusCode, $"HTTP {(int)response.StatusCode}: {await response.Content.ReadAsStringAsync()}");
    static Task<HttpResponseMessage> Post(HttpClient client, string path, object? data = null) => client.PostAsJsonAsync("/api/" + path, data ?? new {});
    static async Task<JsonElement> Get(HttpClient client, string path) => await Json(await client.GetAsync("/api/" + path));
    async Task<HttpClient> Login(string email, string password)
    {
        var client = app.Client();
        var user = await Json(await Post(client, "auth/login", new { email, password }));
        if (user.GetProperty("mustChangePassword").GetBoolean())
            await Success(await Post(client, "auth/change-password", new { currentPassword = password, newPassword = ChangedPassword, confirmPassword = ChangedPassword }));
        return client;
    }
    async Task<HttpClient> Admin()
    {
        // Each xUnit test gets a new test class instance, but shares the isolated database.
        var client = app.Client();
        var response = await Post(client, "auth/login", new { email = "admin@test.local", password = ChangedPassword });
        if (!response.IsSuccessStatusCode) {
            client.Dispose();
            return await Login("admin@test.local", app.Password);
        }
        return client;
    }
    async Task<(HttpClient Client, Guid MemberId)> Member(HttpClient staff)
    {
        var email = $"spin-{Guid.NewGuid():N}@test.local";
        var created = await Json(await Post(staff, "members", new { email }));
        return (await Login(email, created.GetProperty("temporaryPassword").GetString()!), created.GetProperty("account").GetProperty("memberId").GetGuid());
    }
    async Task<HttpClient> Employee(HttpClient admin)
    {
        var email = $"employee-{Guid.NewGuid():N}@test.local";
        var created = await Json(await Post(admin, "employees", new { email }));
        return await Login(email, created.GetProperty("temporaryPassword").GetString()!);
    }
    static object[] Irregular() => [new {row=0,column=0},new {row=0,column=2},new {row=1,column=0},new {row=1,column=1},new {row=1,column=4}];
    async Task<JsonElement> Layout(HttpClient staff) => await Json(await Post(staff, "spinning/layouts", new { bikes = Irregular() }));
    async Task<JsonElement> Session(HttpClient staff, JsonElement layout, int day = 2) => await Json(await Post(staff, "spinning/sessions", new { layoutId = Id(layout), startsAt = app.Clock.GetUtcNow().AddDays(day), endsAt = app.Clock.GetUtcNow().AddDays(day).AddHours(1) }));
    Task<HttpResponseMessage> Book(HttpClient member, JsonElement session, Guid bikeId) => Post(member, $"spinning/sessions/{Id(session)}/reservations", new { bikeId });
    async Task Policy(HttpClient admin, bool enabled, int hours) => await Success(await admin.PutAsJsonAsync("/api/spinning/policy", new { cancellationEnabled = enabled, cancellationDeadlineHours = hours }));

    [Fact]
    public async Task Layouts_permissions_concurrency_and_identity_are_enforced()
    {
        using var admin = await Admin(); using var staff = await Employee(admin);
        var (one, memberId) = await Member(staff); using var member = one;
        var (two, _) = await Member(staff); using var other = two;
        using var anonymous = app.Client();
        foreach (var path in new[] { "spinning/me", "spinning/reservations", "spinning/sessions", "spinning/layouts" })
            Assert.Equal(HttpStatusCode.Unauthorized, (await anonymous.GetAsync("/api/" + path)).StatusCode);
        Assert.Equal(HttpStatusCode.Forbidden, (await Post(member,"spinning/layouts",new { bikes=Irregular() })).StatusCode);
        Assert.Equal(HttpStatusCode.Forbidden, (await staff.PutAsJsonAsync("/api/spinning/policy",new { cancellationEnabled=true,cancellationDeadlineHours=0 })).StatusCode);
        Assert.Equal(HttpStatusCode.BadRequest, (await Post(staff,"spinning/layouts",new { bikes=new[]{new {row=0,column=0},new {row=0,column=0}} })).StatusCode);
        Assert.Equal(HttpStatusCode.BadRequest, (await Post(staff,"spinning/layouts",new { bikes=new[]{new {row=-1,column=0}} })).StatusCode);
        var layout = await Layout(staff); var bikes = layout.GetProperty("bikes").EnumerateArray().ToArray();
        Assert.Equal(new[]{1,2,3,4,5}, bikes.Select(x => x.GetProperty("number").GetInt32()));
        Assert.Equal(new[]{0,2,0,1,4}, bikes.Select(x => x.GetProperty("column").GetInt32()));
        var session = await Session(staff,layout,10);
        Assert.Equal(HttpStatusCode.Forbidden,(await Post(member,"spinning/sessions",new {layoutId=Id(layout), startsAt=app.Clock.GetUtcNow().AddDays(12),endsAt=app.Clock.GetUtcNow().AddDays(12).AddHours(1)})).StatusCode);
        var plan = await Get(member,$"spinning/sessions/{Id(session)}");
        Assert.False(plan.GetProperty("coach").GetProperty("reservable").GetBoolean());
        Assert.Equal(5,plan.GetProperty("totalPlaces").GetInt32());
        Assert.Equal(5,plan.GetProperty("availablePlaces").GetInt32());
        var coach = await Book(member,session,Guid.Empty); Assert.False(coach.IsSuccessStatusCode);
        var race = await Task.WhenAll(Book(member,session,Bike(layout)),Book(other,session,Bike(layout)));
        Assert.Single(race,r=>r.IsSuccessStatusCode); Assert.Single(race,r=>r.StatusCode==HttpStatusCode.Conflict);
        var winner = race[0].IsSuccessStatusCode ? member : other;
        var loser = race[0].IsSuccessStatusCode ? other : member;
        Assert.Equal(HttpStatusCode.Conflict,(await Book(winner,session,Bike(layout,1))).StatusCode);
        await Json(await Book(loser,session,Bike(layout,1)));
        var privatePlan=await Get(member,$"spinning/sessions/{Id(session)}");
        Assert.DoesNotContain("memberId",privatePlan.ToString()); Assert.DoesNotContain("email",privatePlan.ToString());
        Assert.Equal(3,privatePlan.GetProperty("availablePlaces").GetInt32());
        Assert.Equal(1,privatePlan.GetProperty("bikes").EnumerateArray().Count(x=>x.GetProperty("state").GetString()=="mine"));
        Assert.Equal(HttpStatusCode.Forbidden,(await member.GetAsync($"/api/spinning/sessions/{Id(session)}/reservations")).StatusCode);
        Assert.Equal(2,(await Get(staff,$"spinning/sessions/{Id(session)}/reservations")).GetArrayLength());
        var mine=await Get(member,"spinning/reservations"); Assert.Single(mine.EnumerateArray());
        var foreign=await Get(other,"spinning/reservations");
        Assert.Equal(HttpStatusCode.NotFound,(await member.DeleteAsync($"/api/spinning/reservations/{Id(foreign[0])}")).StatusCode);
        var second=await Session(staff,layout,11);
        var sameMemberRace=await Task.WhenAll(Book(member,second,Bike(layout,2)),Book(member,second,Bike(layout,3)));
        Assert.Single(sameMemberRace,r=>r.IsSuccessStatusCode); Assert.Single(sameMemberRace,r=>r.StatusCode==HttpStatusCode.Conflict);
        var dashboard=await Get(member,"spinning/me"); Assert.Equal(2,dashboard.GetProperty("upcomingCount").GetInt32());
        Assert.Equal(Id(session),dashboard.GetProperty("nextReservation").GetProperty("sessionId").GetGuid());
        Assert.Equal(HttpStatusCode.Conflict, (await Post(staff,"spinning/layouts",new { bikes=new[]{new {bikeId=Bike(layout,4),row=0,column=0}} })).StatusCode);
        var revision=await Json(await Post(staff,"spinning/layouts",new { bikes=bikes.Reverse().Select((b,i)=>new {bikeId=b.GetProperty("bikeId").GetGuid(),row=i,column=0}).ToArray() }));
        Assert.NotEqual(Id(layout),Id(revision)); Assert.Equal(Bike(layout,4),Bike(revision));
        Assert.Equal(new[]{1,2,3,4,5},revision.GetProperty("bikes").EnumerateArray().Select(b=>b.GetProperty("number").GetInt32()));
        var oldPlan=await Get(member,$"spinning/sessions/{Id(session)}");
        Assert.Equal(5,oldPlan.GetProperty("bikes").GetArrayLength());
        Assert.Equal(Bike(layout),oldPlan.GetProperty("bikes")[0].GetProperty("bikeId").GetGuid());
        Assert.Equal(mine[0].GetProperty("bikeId").GetGuid(),(await Get(member,"spinning/reservations")).EnumerateArray().Single(r=>Id(r)==Id(mine[0])).GetProperty("bikeId").GetGuid());
        var large=await Json(await Post(staff,"spinning/layouts",new { bikes=Enumerable.Range(0,65).Select(column=>new {bikeId=column<5?(Guid?)Bike(layout,column):null,row=0,column}).ToArray() }));
        Assert.Equal(65,large.GetProperty("bikes").GetArrayLength());
        Assert.Equal(HttpStatusCode.Gone,(await Post(member,$"me/class-reservations/{Guid.NewGuid()}")).StatusCode);
    }

    [Fact]
    public async Task Cancellation_obeys_persisted_admin_policy_and_inclusive_deadline()
    {
        using var admin=await Admin(); var (client,_)=await Member(admin); using var member=client;
        var layout=await Layout(admin); var session=await Session(admin,layout);
        var reservation=await Json(await Book(member,session,Bike(layout)));
        await Policy(admin,false,1);
        Assert.False((await Get(member,"spinning/reservations"))[0].GetProperty("canCancel").GetBoolean());
        Assert.Equal(HttpStatusCode.Conflict,(await member.DeleteAsync($"/api/spinning/reservations/{Id(reservation)}")).StatusCode);
        await Policy(admin,true,1);
        var starts=session.GetProperty("startsAt").GetDateTimeOffset();
        app.Clock.Set(starts.AddHours(-1));
        Assert.True((await Get(member,"spinning/reservations"))[0].GetProperty("canCancel").GetBoolean());
        await Success(await member.DeleteAsync($"/api/spinning/reservations/{Id(reservation)}"));
        Assert.Equal(5,(await Get(member,$"spinning/sessions/{Id(session)}")).GetProperty("availablePlaces").GetInt32());
        var again=await Json(await Book(member,session,Bike(layout)));
        app.Clock.Set(starts.AddHours(-1).AddTicks(1));
        Assert.False((await Get(member,"spinning/reservations")).EnumerateArray().Single(r=>Id(r)==Id(again)).GetProperty("canCancel").GetBoolean());
        Assert.Equal(HttpStatusCode.Conflict,(await member.DeleteAsync($"/api/spinning/reservations/{Id(again)}")).StatusCode);
        Assert.Equal(0,(await Get(member,"spinning/me")).GetProperty("totalAbsences").GetInt32());
        Assert.Equal(HttpStatusCode.BadRequest,(await admin.PutAsJsonAsync("/api/spinning/policy",new {cancellationEnabled=true,cancellationDeadlineHours=-1})).StatusCode);
        Assert.Equal(HttpStatusCode.BadRequest,(await admin.PutAsJsonAsync("/api/spinning/policy",new {cancellationEnabled=true,cancellationDeadlineHours=1.5})).StatusCode);
        app.Clock.Set(starts.AddHours(2));
        Assert.False((await Book(member,session,Bike(layout,1))).IsSuccessStatusCode);
        Assert.DoesNotContain((await Get(member,"spinning/sessions")).EnumerateArray(),s=>Id(s)==Id(session));
        // Completing a class never implicitly marks a member absent.
        Assert.Equal(0,(await Get(member,"spinning/me")).GetProperty("totalAbsences").GetInt32());
        // A zero-hour deadline includes the exact start instant, but not a later instant.
        var zeroSession=await Session(admin,layout,2);
        var zeroBooking=await Json(await Book(member,zeroSession,Bike(layout)));
        await Policy(admin,true,0);
        app.Clock.Set(zeroSession.GetProperty("startsAt").GetDateTimeOffset());
        await Success(await member.DeleteAsync($"/api/spinning/reservations/{Id(zeroBooking)}"));
        app.Clock.Set(zeroSession.GetProperty("endsAt").GetDateTimeOffset().AddMinutes(1));
        Assert.Equal(HttpStatusCode.Conflict,(await Post(admin,$"spinning/reservations/{Id(zeroBooking)}/attendance",new {status="Absent"})).StatusCode);
        Assert.Equal(0,(await Get(member,"spinning/me")).GetProperty("totalAbsences").GetInt32());
    }

    [Fact]
    public async Task Absences_are_atomic_audited_idempotent_and_only_staff_can_reset_sanctions()
    {
        using var admin=await Admin(); using var staff=await Employee(admin);
        var (client,memberId)=await Member(staff); using var member=client;
        var layout=await Layout(staff);
        var sessions=new List<JsonElement>(); var reservations=new List<JsonElement>();
        for(var i=1;i<=5;i++) { var session=await Session(staff,layout,i);sessions.Add(session);reservations.Add(await Json(await Book(member,session,Bike(layout)))); }
        var first=Id(reservations[0]);
        Assert.Equal(HttpStatusCode.Forbidden,(await Post(member,$"spinning/reservations/{first}/attendance",new {status="Absent"})).StatusCode);
        Assert.Equal(HttpStatusCode.Forbidden,(await Post(member,$"spinning/members/{memberId}/reset-sanction")).StatusCode);
        Assert.False((await Post(staff,$"spinning/reservations/{first}/attendance",new {status="Absent"})).IsSuccessStatusCode);
        app.Clock.Set(sessions[0].GetProperty("endsAt").GetDateTimeOffset().AddMinutes(1));
        var duplicateRace=await Task.WhenAll(Post(staff,$"spinning/reservations/{first}/attendance",new {status="Absent"}),Post(admin,$"spinning/reservations/{first}/attendance",new {status="Absent"}));
        Assert.Contains(duplicateRace,r=>r.IsSuccessStatusCode);
        var dashboard=await Get(member,"spinning/me");
        Assert.Equal(1,dashboard.GetProperty("totalAbsences").GetInt32());Assert.Equal(1,dashboard.GetProperty("sanctionAbsences").GetInt32());Assert.True(dashboard.GetProperty("bookingAllowed").GetBoolean());
        app.Clock.Set(sessions[1].GetProperty("endsAt").GetDateTimeOffset().AddMinutes(1));
        await Success(await Post(staff,$"spinning/reservations/{Id(reservations[1])}/attendance",new {status="Absent"}));
        dashboard=await Get(member,"spinning/me");Assert.Equal(2,dashboard.GetProperty("totalAbsences").GetInt32());Assert.Equal(2,dashboard.GetProperty("sanctionAbsences").GetInt32());Assert.False(dashboard.GetProperty("bookingAllowed").GetBoolean());
        var newSession=await Session(staff,layout,10);
        Assert.Equal(HttpStatusCode.Forbidden,(await Book(member,newSession,Bike(layout,1))).StatusCode);
        Assert.Equal(3,(await Get(member,"spinning/reservations")).EnumerateArray().Count(r=>r.GetProperty("status").GetString()=="Confirmed"));
        await Success(await Post(staff,$"spinning/members/{memberId}/reset-sanction"));
        dashboard=await Get(member,"spinning/me");Assert.Equal(2,dashboard.GetProperty("totalAbsences").GetInt32());Assert.Equal(0,dashboard.GetProperty("sanctionAbsences").GetInt32());Assert.True(dashboard.GetProperty("bookingAllowed").GetBoolean());
        await Json(await Book(member,newSession,Bike(layout,1)));
        // Replaying an already recorded absence after reset must not re-sanction.
        await Post(staff,$"spinning/reservations/{first}/attendance",new {status="Absent"});
        Assert.Equal(0,(await Get(member,"spinning/me")).GetProperty("sanctionAbsences").GetInt32());
        app.Clock.Set(sessions[2].GetProperty("endsAt").GetDateTimeOffset().AddMinutes(1));
        await Success(await Post(staff,$"spinning/reservations/{Id(reservations[2])}/attendance",new {status="Present"}));
        await Success(await Post(staff,$"spinning/reservations/{Id(reservations[2])}/attendance",new {status="Absent"}));
        await Success(await Post(staff,$"spinning/reservations/{Id(reservations[2])}/attendance",new {status="Present"}));
        app.Clock.Set(sessions[3].GetProperty("endsAt").GetDateTimeOffset().AddMinutes(1));
        await Success(await Post(staff,$"spinning/reservations/{Id(reservations[3])}/attendance",new {status="Absent"}));
        dashboard=await Get(member,"spinning/me");Assert.Equal(3,dashboard.GetProperty("totalAbsences").GetInt32());Assert.Equal(1,dashboard.GetProperty("sanctionAbsences").GetInt32());
        Assert.Equal(HttpStatusCode.Forbidden,(await member.GetAsync($"/api/spinning/members/{memberId}/audit")).StatusCode);
        var audit=await Get(staff,$"spinning/members/{memberId}/audit");
        Assert.Equal(3,audit.EnumerateArray().Count(a=>a.GetProperty("action").GetString()=="Absent"));
        Assert.Single(audit.EnumerateArray(),a=>a.GetProperty("action").GetString()=="SanctionReset");
        Assert.All(audit.EnumerateArray(),a=> {
            Assert.NotEqual(Guid.Empty,a.GetProperty("actorUserId").GetGuid());
            Assert.Equal(memberId,a.GetProperty("memberId").GetGuid());
            Assert.NotEqual(default,a.GetProperty("createdAt").GetDateTime());
            if(a.GetProperty("action").GetString() is "Absent" or "Present") Assert.NotEqual(Guid.Empty,a.GetProperty("reservationId").GetGuid());
        });
        await using var connection=new NpgsqlConnection(app.Connection); await connection.OpenAsync();
        await using var command=new NpgsqlCommand("SELECT COUNT(*) FROM \"SpinAudits\" WHERE \"MemberId\"=@member",connection);command.Parameters.AddWithValue("member",memberId);
        Assert.True(Convert.ToInt32(await command.ExecuteScalarAsync())>=5);
    }
}
