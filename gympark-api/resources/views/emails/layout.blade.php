<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="dark">
<meta name="supported-color-schemes" content="dark">
<title>@yield('title')</title>
</head>
<body style="margin:0;padding:0;background-color:#090b0c;">
<div style="display:none;max-height:0;overflow:hidden;">@yield('preheader')</div>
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
            <p style="margin:0 0 8px;font-size:12px;letter-spacing:2px;text-transform:uppercase;color:{{ $accent ?? '#a9cf03' }};font-weight:bold;">@yield('eyebrow')</p>
            <h1 style="margin:0 0 16px;font-size:24px;line-height:1.3;color:#f4f6f1;">@yield('heading')</h1>
            <p style="margin:0;font-size:15px;line-height:1.6;color:#c3cbc5;">@yield('intro')</p>
          </td>
        </tr>
@yield('content')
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
