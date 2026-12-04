using System.Net;
using System.Net.Mail;
using GymPlatform.Api.Contracts;
using GymPlatform.Domain.Entities;
using GymPlatform.Infrastructure;
using Microsoft.AspNetCore.Identity;
namespace GymPlatform.Api.Services;

public class CredentialDelivery(AccountService accounts, GymDbContext db, IPasswordHasher<UserAccount> hasher, IConfiguration config, TimeProvider clock)
{
    public async Task<object> Send(Guid id, string role, CredentialEmailInput input, Guid actor)
    {
        var account = await accounts.Find(id, role);
        if (!account.MustChangePassword || account.TemporaryPasswordExpiresAt <= clock.GetUtcNow().UtcDateTime || hasher.VerifyHashedPassword(account, account.PasswordHash, input.TemporaryPassword) == PasswordVerificationResult.Failed)
            throw new ApiException(409, "Ces identifiants temporaires ne sont plus valides. Réinitialisez le mot de passe si nécessaire.");
        var host = config["Smtp:Host"]; var from = config["Smtp:From"];
        var url = config["Frontend:PublicUrl"];
        if (string.IsNullOrWhiteSpace(host) || string.IsNullOrWhiteSpace(from) || !Uri.TryCreate(url, UriKind.Absolute, out var uri) || uri.Scheme is not ("http" or "https"))
            throw new ApiException(503, "L’envoi e-mail n’est pas configuré. Utilisez Copier ou WhatsApp, ou renseignez la configuration SMTP et les URL de connexion.");
        var name = account.Member?.FirstName ?? account.StaffUser?.FirstName ?? "";
        using var message = new MailMessage(from, account.Email) { Subject = "Vos accès Gym Park", IsBodyHtml = false,
            Body = $"Bonjour {name},\n\nVotre compte Gym Park est prêt.\nNom d’utilisateur : {account.Username}\nMot de passe temporaire : {input.TemporaryPassword}\n\nVous devez modifier votre mot de passe lors de votre première connexion.\nAccès : {url!.TrimEnd('/')}/connexion\nValable jusqu’au : {account.TemporaryPasswordExpiresAt:u}" };
        using var smtp = new SmtpClient(host, config.GetValue<int?>("Smtp:Port") ?? 587) { EnableSsl = config.GetValue<bool?>("Smtp:EnableSsl") ?? true, Timeout = 15000 };
        if (!string.IsNullOrWhiteSpace(config["Smtp:Username"])) smtp.Credentials = new NetworkCredential(config["Smtp:Username"], config["Smtp:Password"]);
        try { await smtp.SendMailAsync(message); }
        catch (SmtpException) { throw new ApiException(502, "Le serveur SMTP n’a pas accepté l’e-mail. Vérifiez sa configuration et réessayez."); }
        db.Add(new SpinAudit { ActorUserId = actor, Action = "CredentialsEmailAccepted", EntityType = "Account", EntityId = id.ToString(), MemberId = account.MemberId, CreatedAt = clock.GetUtcNow().UtcDateTime, Details = "Message accepté par le serveur SMTP." });
        await db.SaveChangesAsync();
        return new { message = "E-mail accepté par le serveur SMTP. La réception dans la boîte du destinataire n’est pas garantie." };
    }
}
