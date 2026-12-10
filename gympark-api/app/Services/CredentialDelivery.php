<?php

namespace App\Services;

use App\Support\ApiException;
use App\Support\Password;
use App\Support\Str;
use App\Support\Time;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\ExceptionInterface as MailerException;

class CredentialDelivery
{
    public function __construct(private AccountService $accounts) {}

    public function send(string $id, string $role, string $temporaryPassword, string $actor): array
    {
        $account = $this->accounts->find($id, $role);
        if (! $account->MustChangePassword
            || ($account->TemporaryPasswordExpiresAt !== null && Time::parse($account->TemporaryPasswordExpiresAt) <= Time::now())
            || ! Password::verify($account->PasswordHash, $temporaryPassword)) {
            throw new ApiException(409, 'Ces identifiants temporaires ne sont plus valides. Réinitialisez le mot de passe si nécessaire.');
        }
        $url = (string) config('gym.public_url');
        if (Str::blank(config('mail.mailers.smtp.host')) || Str::blank(config('mail.from.address')) || ! preg_match('#^https?://[^/\s]+#i', $url)) {
            throw new ApiException(503, 'L’envoi e-mail n’est pas configuré. Utilisez Copier ou WhatsApp, ou renseignez la configuration SMTP et les URL de connexion.');
        }
        $expires = $account->TemporaryPasswordExpiresAt === null ? '' : Time::parse($account->TemporaryPasswordExpiresAt)->format('Y-m-d H:i:s\Z');
        $body = "Bonjour $account->FirstName,\n\nVotre compte Gym Park est prêt.\nNom d’utilisateur : $account->Username\nMot de passe temporaire : $temporaryPassword\n\nVous devez modifier votre mot de passe lors de votre première connexion.\nAccès : ".rtrim($url, '/')."/connexion\nValable jusqu’au : $expires";
        try {
            Mail::raw($body, fn ($message) => $message->to($account->Email)->subject('Vos accès Gym Park'));
        } catch (MailerException $e) {
            report($e);
            throw new ApiException(502, 'Le serveur SMTP n’a pas accepté l’e-mail. Vérifiez sa configuration et réessayez.');
        }
        Audit::write($actor, 'CredentialsEmailAccepted', 'Account', $id, $account->MemberId, null, 'Message accepté par le serveur SMTP.');

        return ['message' => 'E-mail accepté par le serveur SMTP. La réception dans la boîte du destinataire n’est pas garantie.'];
    }
}
