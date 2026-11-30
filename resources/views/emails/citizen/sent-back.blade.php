<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Your application was sent back</title>
</head>
<body style="margin: 0; padding: 0; background-color: #06060c; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" style="background-color: #06060c; padding: 40px 0;">
<tr><td align="center">
<table width="600" cellpadding="0" cellspacing="0" style="max-width: 600px; background-color: #12121e; border-radius: 12px; border: 1px solid rgba(255,255,255,0.06); overflow: hidden;">

<tr><td style="background: linear-gradient(135deg, #1a1a2a 0%, #12121e 100%); padding: 40px 40px 30px; text-align: center;">
    <img src="https://martianrepublic.org/assets/landing/img/logomarscoinwallet.png" alt="Martian Republic" width="48" style="margin-bottom: 16px;">
    <h1 style="margin: 0; font-size: 20px; color: #00e4ff; letter-spacing: 2px;">YOUR APPLICATION WAS SENT BACK</h1>
</td></tr>

<tr><td style="padding: 32px 40px;">
    <p style="color: #e4e4e7; font-size: 16px; line-height: 1.6; margin: 0 0 24px;">
        Thank you for applying to the Martian Republic. A citizen looked at your application and sent it back, so you can fix one part of it.
    </p>

    <table width="100%" cellpadding="0" cellspacing="0" style="background-color: #1a1a2a; border-radius: 8px; border: 1px solid rgba(255,255,255,0.06); margin-bottom: 24px;">
    <tr><td style="padding: 20px;">
        <p style="margin: 0 0 4px; color: #8a8998; font-size: 12px; text-transform: uppercase; letter-spacing: 1px;">Reason</p>
        <p style="margin: 0; color: #e4e4e7; font-size: 15px;">{{ $reason }}</p>
    </td></tr>
    </table>

    <p style="color: #e4e4e7; font-size: 15px; line-height: 1.6; margin: 0 0 16px;">
        @if ($part === 'photo')
            Please take a new photo that clearly shows your face, then publish your application again.
        @else
            Please record your video again, all the way to the end, then publish your application again.
        @endif
        You can do this in the Martian Republic app, or after signing in at <a href="https://martianrepublic.org" style="color: #00e4ff;">martianrepublic.org</a>.
    </p>
    <p style="color: #e4e4e7; font-size: 15px; line-height: 1.6; margin: 0;">
        Nothing else in your application has changed. Questions? Write to <a href="mailto:hello@marscoinfoundation.org" style="color: #00e4ff;">hello@marscoinfoundation.org</a>.
    </p>
</td></tr>

<tr><td style="padding: 24px 40px; border-top: 1px solid rgba(255,255,255,0.06); text-align: center;">
    <p style="margin: 0; color: #8a8998; font-size: 12px;">The Martian Republic</p>
</td></tr>

</table>
</td></tr>
</table>
</body>
</html>
