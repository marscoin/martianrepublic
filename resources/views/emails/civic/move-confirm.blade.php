<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Confirm the move of your civic identity</title>
</head>
<body style="margin: 0; padding: 0; background-color: #06060c; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" style="background-color: #06060c; padding: 40px 0;">
<tr><td align="center">
<table width="600" cellpadding="0" cellspacing="0" style="max-width: 600px; background-color: #12121e; border-radius: 12px; border: 1px solid rgba(255,255,255,0.06); overflow: hidden;">

<tr><td style="background: linear-gradient(135deg, #1a1a2a 0%, #12121e 100%); padding: 40px 40px 30px; text-align: center;">
    <img src="https://martianrepublic.org/assets/landing/img/logomarscoinwallet.png" alt="Martian Republic" width="48" style="margin-bottom: 16px;">
    <h1 style="margin: 0; font-size: 20px; color: #00e4ff; letter-spacing: 2px;">CONFIRM YOUR CIVIC MOVE</h1>
</td></tr>

<tr><td style="padding: 32px 40px;">
    <p style="color: #e4e4e7; font-size: 16px; line-height: 1.6; margin: 0 0 24px;">
        Someone, hopefully you, asked in the Martian Republic app to move the civic identity of your account to a new address.
    </p>

    <table width="100%" cellpadding="0" cellspacing="0" style="background-color: #1a1a2a; border-radius: 8px; border: 1px solid rgba(255,255,255,0.06); margin-bottom: 24px;">
    <tr><td style="padding: 20px;">
        <p style="margin: 0 0 4px; color: #8a8998; font-size: 12px; text-transform: uppercase; letter-spacing: 1px;">From the current address</p>
        <p style="margin: 0 0 14px; color: #e4e4e7; font-size: 14px; font-family: Menlo, Consolas, monospace; word-break: break-all;">{{ $move->old_address }}</p>
        <p style="margin: 0 0 4px; color: #8a8998; font-size: 12px; text-transform: uppercase; letter-spacing: 1px;">To the new address</p>
        <p style="margin: 0 0 14px; color: #00e4ff; font-size: 14px; font-family: Menlo, Consolas, monospace; word-break: break-all;">{{ $move->new_address }}</p>
        <p style="margin: 0; color: #8a8998; font-size: 13px;">
            Requested {{ $move->created_at->utc()->format('j M Y, H:i') }} UTC
        </p>
        @if ($move->requested_user_agent)
        <p style="margin: 4px 0 0; color: #8a8998; font-size: 13px; word-break: break-word;">
            Device: {{ \Illuminate\Support\Str::limit($move->requested_user_agent, 80) }}
        </p>
        @endif
    </td></tr>
    </table>

    <p style="color: #e4e4e7; font-size: 15px; line-height: 1.6; margin: 0 0 8px;">
        <strong>If this was you:</strong> open the link below, check that the new address is the one your app shows, and press <em>Confirm move</em>.
    </p>
    <p style="color: #e4e4e7; font-size: 15px; line-height: 1.6; margin: 0 0 24px;">
        <strong>If this was not you:</strong> do not confirm. Open the link and press <em>This wasn't me</em>, then write to <a href="mailto:hello@marscoinfoundation.org" style="color: #00e4ff;">hello@marscoinfoundation.org</a>.
    </p>

    <table width="100%" cellpadding="0" cellspacing="0">
    <tr><td align="center" style="padding: 8px 0 24px;">
        <a href="{{ $url }}" style="display: inline-block; background-color: #c84125; color: #ffffff; text-decoration: none; padding: 16px 40px; border-radius: 8px; font-size: 15px; font-weight: 700; letter-spacing: 1px;">
            REVIEW THE MOVE
        </a>
    </td></tr>
    </table>

    <p style="color: #8a8998; font-size: 13px; line-height: 1.6; margin: 0 0 12px;">
        Opening the link changes nothing by itself. It works for {{ $hours }} hours. Moving your civic identity does not move any coins.
    </p>
    <p style="color: #8a8998; font-size: 12px; line-height: 1.6; margin: 0; word-break: break-all;">
        If the button does not work, copy this into your browser: {{ $url }}
    </p>
</td></tr>

<tr><td style="padding: 24px 40px; border-top: 1px solid rgba(255,255,255,0.06); text-align: center;">
    <p style="margin: 0; color: #8a8998; font-size: 12px;">The Martian Republic</p>
    <p style="margin: 8px 0 0; color: #555; font-size: 11px;">
        You received this email because a civic identity move was requested for your account on martianrepublic.org.
    </p>
</td></tr>

</table>
</td></tr>
</table>
</body>
</html>
