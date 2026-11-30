# Signing in to the website with the app (QR code)

The login page shows a QR code. The Martian Republic app scans it, signs a
challenge with the citizen's civic key, and the browser that showed the code
is signed in. Code: `App\Livewire\QRLogin`, `App\Models\MSession`,
`App\Http\Controllers\AuthApiController`.

## The code

The QR code holds a URL:

```
https://martianrepublic.org/api/marsauth?sid=<sid>&c=<challenge>&t=<hex unix time>
```

- `sid` names the code. It is kept in the session of the browser that asked
  for it; only that browser can finish the sign-in, and it never appears in
  the page's URLs.
- The app can sign a code for 5 minutes after it was shown
  (`MSession::SIGN_WITHIN_SECONDS`). The page shows a new code after 4.
- A code is signed once, and used once: the browser must finish within 2
  minutes of the signature (`USE_WITHIN_SECONDS`), and finishing deletes it.
- A sign-in with the app counts as the second sign-in step (no
  authenticator code on top): see `App\Services\TwoFactorSession`.

## What the app shows before it signs: `GET /api/qrlogin/info`

So that a citizen does not approve a code someone else's browser is showing
them (a phishing page that relays the site's QR code), the app asks which
browser requested the code before it signs, and shows it.

```
GET https://martianrepublic.org/api/qrlogin/info?sid=<sid>
```

- No sign-in. Limited to 30 requests a minute per IP address.
- `sid` is the `sid` from the QR code's URL.

**200**, for a code that exists, has not expired and has not been signed:

```json
{
  "browser": "Chrome on Linux",
  "requested_at": "2026-11-30T12:00:00Z",
  "expires_at": "2026-11-30T12:05:00Z"
}
```

- `browser`: the kind of browser and system that asked for the code, from its
  user agent: one of Chrome, Firefox, Safari, Edge, Opera, Samsung Internet or
  "Unknown browser", then " on " and one of Windows, macOS, Linux, ChromeOS,
  Android or iOS when known (for example "Safari on iOS", "Unknown browser").
  Only this summary is stored.
- `requested_at`: when the browser asked for the code, UTC, ISO 8601 with `Z`.
- `expires_at`: until when the app can sign it, UTC, ISO 8601 with `Z`.

**404**, with `{"error": "No such sign-in code."}`, for a code that is unknown,
malformed, expired or already signed. The app should not offer to sign it.

**429** when rate limited.

The answer never contains the requesting IP address, location, account or
any part of the session.

## Signing: `POST /api/marsauth`

Query: `sid`, `c`, `t` from the QR code. Body: `addr` (the civic address),
`msg`, `sig` (a standard signed message by `addr`), where `msg` is exactly

```
Martian Republic login
domain: martianrepublic.org
sid: <sid>
challenge: <c>
issued: <t>
```

Answers: 200 signed; 400 `t` in the future; 404 unknown, expired or already
signed code; 406 wrong message or signature; 408 `t` older than 10 minutes;
409 signed at the same moment by someone else.
