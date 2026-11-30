# Rules for every change to the Martian Republic

These apply to every contributor and every AI session working in this repository, whatever the task.

## The chain is the source of truth
- Civic identity, applications, endorsements, proposals, votes, logbook entries, signed posts and identity moves are Marscoin transactions with OP_RETURN records.
- The tracker (`scripts/track_blockchain.py`, the `blockanalyzer` service) reads them from the chain and writes them to the database. The database is a record of what happened on the chain.
- Website and API code must not create or change these records from client input. That covers feed rows, citizen and civic addresses, citizenship, and mined or confirmed flags.
- At most, record a pending intent that the tracker confirms once it sees the transaction.
- Never accept a txid from a client as proof. Only the tracker's view of the chain counts.

## Authorization
- Scope every record loaded by an id, address or reference to the signed-in user, for example `->where('user_id', Auth::id())`. That includes ids taken from the request, the session or a profile field the client can influence.
- A JSON object posted by the browser is not data you can use. Read the id from it, then load the record yourself, scoped to the user.
- Never send one user's encrypted seed, key, email or session data to another user. Avoid sending seeds to the browser at all.
- A signature from an address that has moved or been retired proves nothing.
- Every endpoint that takes an id gets a feature test showing that another user's id is refused.
- Rate-limit endpoints that read sensitive data or write anything. Uploads must check the owner, the type and the path, and must never be executable.

## Signing in on the website
- A signed-in web session reaches the wallet, the web `/api/*` routes, Congress, the forum and inventory only after it passed the second step in that session: an authenticator code, or a sign-in with the app's QR code (a signature by the civic key, which counts as the second step). See `App\Services\TwoFactorSession`.
- Put new signed-in web routes in a group with `['auth', 'twofa']`. Never decide access from `profile.openchallenge`: it is one flag for the whole account, shared by every browser.

## When you touch a controller
Check every action in it against these rules, not only the lines you change. Report anything you find, even when it is outside your task.

## Deploying
- Production is `/var/www/martianrepublic.org`, on `main`.
- Deploy with `git pull --ff-only origin main`.
- Run new migrations only by path: `php artisan migrate --force --path=database/migrations/<file>.php`.
- Then `php artisan config:cache && php artisan route:cache && php artisan view:clear`.
- Restart `blockanalyzer.service` when the tracker changed.
- Keep commit messages plain.
