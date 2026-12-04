using System.Net;
using System.Net.Http.Json;
using System.Net.Sockets;
using System.Text;
using System.Text.Json;
using Microsoft.AspNetCore.Hosting;
using Microsoft.Extensions.Configuration;
using Xunit;

public class MailTestApp(int port) : TestApp
{
    protected override void ConfigureWebHost(IWebHostBuilder builder)
    {
        base.ConfigureWebHost(builder);
        builder.ConfigureAppConfiguration((_, c) => c.AddInMemoryCollection(new Dictionary<string,string?> {
            ["Smtp:Host"]="127.0.0.1", ["Smtp:Port"]=port.ToString(), ["Smtp:From"]="club@test.local", ["Smtp:EnableSsl"]="false",
            ["Frontend:PublicUrl"]="http://localhost:5190", ["Frontend:AdminUrl"]="http://localhost:5192"
        }));
    }
}
public class CredentialEmailTests
{
    [Fact]
    public async Task Credentials_delivery_reports_real_smtp_acceptance_and_rejection_without_logging_secrets()
    {
        using var smtp = new LocalSmtp();
        await using var app = new MailTestApp(smtp.Port); await app.InitializeAsync();
        try {
            using var client=app.Client();
            var login=await client.PostAsJsonAsync("/api/auth/login",new{email="admin@test.local",password=app.Password});Assert.True(login.IsSuccessStatusCode);
            var password="GymPark-Mail-Test-2026!";
            Assert.True((await client.PostAsJsonAsync("/api/auth/change-password",new{currentPassword=app.Password,newPassword=password,confirmPassword=password})).IsSuccessStatusCode);
            var created=await (await client.PostAsJsonAsync("/api/members",new{email="recipient@test.local",firstName="Hédi",username="recipient"})).Content.ReadFromJsonAsync<JsonElement>();
            var accountId=created.GetProperty("account").GetProperty("id").GetGuid();var temporary=created.GetProperty("temporaryPassword").GetString();
            var sent=await client.PostAsJsonAsync($"/api/members/{accountId}/send-credentials",new{temporaryPassword=temporary});Assert.True(sent.IsSuccessStatusCode,await sent.Content.ReadAsStringAsync());
            Assert.Contains("serveur SMTP",await sent.Content.ReadAsStringAsync());Assert.Contains("recipient@test.local",smtp.Envelope);Assert.Contains("Subject:",smtp.Message);
            smtp.Reject=true;
            var rejected=await client.PostAsJsonAsync($"/api/members/{accountId}/send-credentials",new{temporaryPassword=temporary});Assert.Equal(HttpStatusCode.BadGateway,rejected.StatusCode);
            var audit=await client.GetStringAsync("/api/spinning/audit");Assert.DoesNotContain(temporary!,audit);Assert.Contains("CredentialsEmailAccepted",audit);
            var reset=await client.PostAsJsonAsync($"/api/members/{accountId}/reset-password",new{});Assert.True(reset.IsSuccessStatusCode);
            Assert.Equal(HttpStatusCode.Conflict,(await client.PostAsJsonAsync($"/api/members/{accountId}/send-credentials",new{temporaryPassword=temporary})).StatusCode);
        } finally { await ((IAsyncLifetime)app).DisposeAsync(); }
    }
    sealed class LocalSmtp : IDisposable
    {
        readonly TcpListener listener=new(IPAddress.Loopback,0);
        readonly CancellationTokenSource stop=new();
        readonly Task run;
        public int Port => ((IPEndPoint)listener.LocalEndpoint).Port;
        public volatile bool Reject;
        public string Envelope="",Message="";
        public LocalSmtp(){listener.Start();run=Run();}
        async Task Run()
        {
            try { while(!stop.IsCancellationRequested) {
                using var client=await listener.AcceptTcpClientAsync(stop.Token);using var stream=client.GetStream();using var reader=new StreamReader(stream);using var writer=new StreamWriter(stream,Encoding.ASCII){AutoFlush=true,NewLine="\r\n"};
                await writer.WriteLineAsync("220 localhost test SMTP");
                while(await reader.ReadLineAsync(stop.Token) is {} line) {
                    if(line.StartsWith("EHLO")||line.StartsWith("HELO"))await writer.WriteLineAsync("250 localhost");
                    else if(line.StartsWith("MAIL")||line.StartsWith("RCPT")){Envelope+=line+"\n";await writer.WriteLineAsync(Reject?"550 rejected for test":"250 OK");}
                    else if(line=="DATA") {await writer.WriteLineAsync("354 Send message");var body=new StringBuilder();while(await reader.ReadLineAsync(stop.Token) is {} part && part!=".")body.AppendLine(part);Message=body.ToString();await writer.WriteLineAsync("250 accepted");}
                    else if(line=="QUIT"){await writer.WriteLineAsync("221 bye");break;}
                    else await writer.WriteLineAsync("250 OK");
                }
            }} catch(OperationCanceledException) {} catch(ObjectDisposedException) {} catch(IOException) {}
        }
        public void Dispose(){stop.Cancel();listener.Stop();run.GetAwaiter().GetResult();stop.Dispose();}
    }
}
