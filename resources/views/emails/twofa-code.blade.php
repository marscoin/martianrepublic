<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Your code to add an authenticator</title>
</head>
<body style="margin: 0; padding: 0; background-color: #06060c; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" style="background-color: #06060c; padding: 40px 0;">
<tr><td align="center">
<table width="600" cellpadding="0" cellspacing="0" style="max-width: 600px; background-color: #12121e; border-radius: 12px; border: 1px solid rgba(255,255,255,0.06); overflow: hidden;">

<tr><td style="background: linear-gradient(135deg, #1a1a2a 0%, #12121e 100%); padding: 40px 40px 30px; text-align: center;">
    <img src="https://martianrepublic.org/assets/landing/img/logomarscoinwallet.png" alt="Martian Republic" width="48" style="margin-bottom: 16px;">
    <h1 style="margin: 0; font-size: 20px; color: #00e4ff; letter-spacing: 2px;">ADD AN AUTHENTICATOR</h1>
</td></tr>

<tr><td style="padding: 32px 40px;">
    <p style="color: #e4e4e7; font-size: 16px; line-height: 1.6; margin: 0 0 24px;">
        Someone signed in to your Martian Republic account and is adding an authenticator app for two-factor sign-in. Enter this code on the page to continue:
    </p>
    <p style="margin: 0 0 24px; text-align: center; font-family: Menlo, Consolas, monospace; font-size: 32px; letter-spacing: 8px; color: #00e4ff;">{{ $code }}</p>
    <p style="color: #8a8998; font-size: 14px; line-height: 1.6; margin: 0 0 16px;">
        The code works for {{ $minutes }} minutes, in the browser that asked for it.
    </p>
    <p style="color: #e4e4e7; font-size: 14px; line-height: 1.6; margin: 0;">
        If this was not you, someone knows your password. Do not share this code; change your password at martianrepublic.org.
    </p>
</td></tr>

</table>
</td></tr>
</table>
</body>
</html>
