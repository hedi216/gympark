<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="dark">
<meta name="supported-color-schemes" content="dark">
<title>Vos accès Gym Park</title>
</head>
<body style="margin:0;padding:0;background-color:#090b0c;">
<div style="display:none;max-height:0;overflow:hidden;">Votre compte Gym Park est prêt : voici vos identifiants temporaires.</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#090b0c" style="background-color:#090b0c;">
  <tr>
    <td align="center" style="padding:32px 12px;">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#101514" style="max-width:560px;background-color:#101514;border:1px solid #2c3430;border-radius:20px;font-family:Arial,Helvetica,sans-serif;">
        <tr>
          <td align="center" style="padding:32px 32px 8px;">
            <img src="{{ $url }}/brand/gym-park-logo-dark.png" width="104" alt="GYM PARK" style="display:block;width:104px;height:auto;border:0;border-radius:6px;color:#a9cf03;font-size:22px;font-weight:bold;">
          </td>
        </tr>
        <tr>
          <td style="padding:24px 32px 0;">
            <p style="margin:0 0 8px;font-size:12px;letter-spacing:2px;text-transform:uppercase;color:#a9cf03;font-weight:bold;">Bienvenue au club</p>
            <h1 style="margin:0 0 16px;font-size:24px;line-height:1.3;color:#f4f6f1;">Vos accès Gym Park</h1>
            <p style="margin:0;font-size:15px;line-height:1.6;color:#c3cbc5;">Bonjour {{ $firstName }},<br>Votre compte Gym Park est prêt.</p>
          </td>
        </tr>
        <tr>
          <td style="padding:24px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#182014" style="background-color:#182014;border:1px solid #46571a;border-radius:14px;">
              <tr>
                <td style="padding:20px 22px;">
                  <p style="margin:0 0 14px;font-size:12px;letter-spacing:2px;text-transform:uppercase;color:#8f998f;">Connexion temporaire</p>
                  <p style="margin:0 0 4px;font-size:13px;color:#a9b3ac;">Nom d’utilisateur</p>
                  <p style="margin:0 0 14px;font-size:17px;font-weight:bold;color:#ffffff;word-break:break-all;">{{ $username }}</p>
                  <p style="margin:0 0 4px;font-size:13px;color:#a9b3ac;">Mot de passe temporaire</p>
                  <p style="margin:0;font-family:'Courier New',Courier,monospace;font-size:18px;font-weight:bold;color:#badd1b;word-break:break-all;">{{ $password }}</p>
                </td>
              </tr>
            </table>
          </td>
        </tr>
        <tr>
          <td style="padding:22px 32px 0;font-size:14px;line-height:1.6;color:#c3cbc5;">
            @if ($expires !== '')
            <p style="margin:0 0 8px;">Ce mot de passe temporaire est valable jusqu’au <strong style="color:#f4f6f1;">{{ $expires }}</strong> (heure de Tunis).</p>
            @endif
            <p style="margin:0;">Vous devez le remplacer par un mot de passe personnel lors de votre première connexion.</p>
          </td>
        </tr>
        <tr>
          <td style="padding:24px 32px 8px;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0">
              <tr>
                <td bgcolor="#a9cf03" style="background-color:#a9cf03;border-radius:10px;">
                  <a href="{{ $url }}/connexion" style="display:inline-block;padding:15px 28px;font-size:15px;font-weight:bold;color:#090b0c;text-decoration:none;">Se connecter à Gym Park</a>
                </td>
              </tr>
            </table>
          </td>
        </tr>
        <tr>
          <td style="padding:12px 32px 28px;font-size:12px;line-height:1.6;color:#8f998f;">
            Si le bouton ne fonctionne pas, ouvrez ce lien :<br>
            <a href="{{ $url }}/connexion" style="color:#a9cf03;word-break:break-all;">{{ $url }}/connexion</a>
          </td>
        </tr>
        <tr>
          <td align="center" style="padding:20px 32px;border-top:1px solid #2c3430;font-size:12px;line-height:1.7;color:#7d877f;">
            <span style="letter-spacing:2px;font-weight:bold;color:#a9b3ac;">{{ mb_strtoupper($club['name']) }} · {{ mb_strtoupper($club['city']) }}</span><br>
            {{ $club['addressLine'] }} · {{ $club['phone'] }}
          </td>
        </tr>
      </table>
    </td>
  </tr>
</table>
</body>
</html>
