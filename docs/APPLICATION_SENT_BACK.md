# Sending back an application

A citizen who sees that an open application's photo or video is unusable can
send it back. The applicant then uploads that part again and publishes their
application again.

Sending back:

- clears the applicant's `avatar_link` (photo) or `liveness_link` (video) in
  the `citizen` table;
- records it in `application_rejections`, which the applicant's status reads;
- posts a public notice in forum thread 27, as before;
- emails the applicant, when their account has a real mailbox. Accounts named
  `<address>@martianrepublic.org` were made by the app and have none.

An applicant drops off the citizens' endorse to-do (`GET /api/civic/todo`)
while their photo is empty, or while their video was sent back and not
recorded again.

The website (`POST /api/rejection`) and the app (`POST /api/applications/reject`)
go through the same code, `App\Services\ApplicationRejections`, and share one
rate limit per citizen: 3 a minute, 20 a day.

## Rules

- Only a signed-in citizen whose account is active can send back an application.
  A citizen is someone with a mined `CT` record or `profile.citizen = 1`.
- Only an open application: the applicant has `profile.has_application = 1`, a
  `citizen` row, and is not a citizen.
- Never one's own application.
- A part that was sent back and not uploaded again is not sent back a second
  time: the answer is `already_sent_back`, and nothing is recorded, posted or
  mailed.

## API (bearer token, as for the rest of the mobile API)

### `POST /api/applications/reject`

```json
{ "applicant": "<the applicant's civic address>", "reason": "photo" }
```

`reason` is `photo` or `video`.

| Status | Body | When |
|---|---|---|
| 200 | `{ "status": "sent_back", "part": "photo" }` | Sent back. |
| 200 | `{ "status": "already_sent_back", "part": "photo" }` | That part was sent back already and not uploaded again. |
| 401 | | Not signed in. |
| 403 | `{ "error": "Only citizens can send back an application." }` | The signed-in account is not an active citizen. |
| 403 | `{ "error": "You cannot send back your own application." }` | |
| 403 | `{ "error": "Only an open application can be sent back." }` | The address is unknown or retired, or its owner has no open application or is a citizen. |
| 422 | `{ "error": "..." }` | `reason` is not `photo` or `video`, or `applicant` is not a Marscoin address. |
| 429 | | Over the rate limit. |

The applicant is found by their civic address: `civic_wallet.public_addr`, or
else `citizen.public_address`. A retired address stands for no one.

### `GET /api/application/status`

The signed-in user's own application: the newest time it was sent back that
they have not answered yet, or `null`.

```json
{ "sent_back": { "field": "photo", "reason": "Photo is missing or not a real person", "at": "2026-11-30T12:00:00Z" } }
```

```json
{ "sent_back": null }
```

- `field` is `photo` or `video`.
- `reason` is the text to show the applicant: "Photo is missing or not a real
  person" or "Video is missing or incomplete".
- `at` is when it was sent back, ISO 8601 in UTC.

It is answered once the applicant uploads that part again, that is once the
field is no longer empty. If both parts were sent back, the newest one still
unanswered is returned. A citizen always gets `null`. Rate limited to 30 a
minute per account.

Both answers carry `Cache-Control: private, no-store`.

## Deploying

Run the migration right after pulling: the to-do reads the new table.

```
php artisan migrate --force --path=database/migrations/2026_11_30_000008_create_application_rejections_table.php
php artisan config:cache && php artisan route:cache && php artisan view:clear
```

Rejections made before this table existed are not in it, so those applicants
see no status. Their photo or video is empty, and the app's application screen
asks for it.
