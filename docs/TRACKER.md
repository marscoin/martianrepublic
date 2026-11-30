# The chain tracker: operating notes

The tracker (`scripts/track_blockchain.py`, run as `blockanalyzer.service`) reads Marscoin blocks in order and records the Republic's chain records (applications, endorsements, proposals, votes, posts, logbook entries, identity moves) in the database. The chain is the source of truth; the database follows it. See `docs/SECURITY_RULES.md`.

It runs from `scripts/`: it reads `../.env` (settings already in its environment win) and logs to `./track_marscoin.log`, or to `TRACKER_LOG_FILE`.

## How a block is written

- **One transaction per block.** A block's records, its `feed_log` row and `tracker_state` are committed together. If anything fails (the node, the database connection), none of it is kept and the block is processed again. Each record has a savepoint: a record that cannot be processed (bad data, a row the database refuses) is undone on its own, logged as `skipped`, and the block's other records stand.
- **IPFS first.** The documents a block's records name are read before anything of the block is written, so the transaction never waits on IPFS while holding locks.
- **One tracker at a time.** The tracker holds the MySQL lock `martianrepublic.blockanalyzer` (`GET_LOCK`) for as long as its connection lives. A second tracker waits (and logs that it waits); a block processed by hand refuses to start while the service runs.
- **`feed_log` has one row per block** (unique key on `block`).

## Processing one block by hand

```
cd /var/www/martianrepublic.org/scripts
sudo systemctl stop blockanalyzer.service
python3 track_blockchain.py <height>
sudo systemctl start blockanalyzer.service
```

This processes that block's records again. It does not write `feed_log` or `tracker_state`, so the service's position is unchanged and no block is skipped. Records already recorded are recognised (by transaction id) and not counted twice. The block must have `TRACKER_CONFIRMATIONS` confirmations.

## Settings (`.env`)

All are optional; the defaults are shown.

| Setting | Default | Meaning |
|---|---|---|
| `TRACKER_CONFIRMATIONS` | 6 | A block is processed once it has this many confirmations. The website reads the same setting for the status page. |
| `TRACKER_SETTLE_BLOCKS` | 3 | How deep the block whose median time is past the end of a vote must be before the website decides the proposal (see below). |
| `IPFS_CONNECT_TIMEOUT` / `IPFS_READ_TIMEOUT` | 5 / 10 s | Timeouts for one IPFS read. |
| `IPFS_FETCH_SECONDS` | 15 s | Overall limit for one IPFS read. |
| `IPFS_MAX_BYTES` | 65536 | Largest record document read; a larger one is invalid. |
| `IPFS_FETCHES_PER_BLOCK` / `IPFS_SECONDS_PER_BLOCK` | 50 / 60 s | IPFS budget of one block. Records over it wait in `chain_record_queue`. |
| `IPFS_MOVE_FETCHES_PER_BLOCK` | 3 | Share of that budget for move requests (`MV_`), which anyone can send. |
| `IPFS_FETCHES_PER_SENDER` / `IPFS_SECONDS_PER_SENDER` | 5 / 10 s | Share of a block's (or a queue run's) budget for any one sending address. |
| `IPFS_QUEUE_FETCHES` / `IPFS_QUEUE_SECONDS` | 10 / 30 s | Budget for reading queued records, after each block and while waiting for one. |
| `IPFS_FAILED_SECONDS` | 900 | A CID that could not be read is not asked for again for this long. An invalid one is never asked for again (until a restart). |
| `IPFS_RETRY_SECONDS` / `IPFS_RETRY_ATTEMPTS` | 300 / 20 | First delay before a queued record is tried again (it doubles, up to 6 hours), and how many attempts before it is marked `failed` (about four days). |
| `TRACKER_LOG_FILE` | `./track_marscoin.log` | Where the tracker logs (rotated daily, 10 kept). It also logs to standard output (the journal). |

## How far the tracker has read: `tracker_state`

With every block it processes, the tracker writes one row, `tracker_state` (id 1): the block's height, hash, time and median time (UTC), and the median time of the block `TRACKER_SETTLE_BLOCKS` below it (`settled_median_time`).

Median times only rise along a chain, so every vote whose block's median time is before `settled_median_time` has been counted. The website (`App\Services\TrackerProgress`, used by `ProposalService::syncPhases`) decides a proposal only once `settled_median_time` is past its `voting_ends_at`. A closed proposal therefore stays in `voting` for a while after its end: a block's median time (of the last 11 blocks) trails the clock by about six blocks, the tracker waits for `TRACKER_CONFIRMATIONS`, and then `TRACKER_SETTLE_BLOCKS` more. With the defaults that is about 14 blocks, roughly half an hour, longer when blocks are slow. If the tracker stops, nothing is decided until it catches up: no result is ever computed from a partial count.

## When something cannot be read

- **The node fails** (an RPC error, a transaction or input that cannot be looked up): the whole block is abandoned and read again after a pause (5 seconds, doubling up to 5 minutes). Nothing of it is recorded in `feed_log`. The log shows `The node failed (...)`. The tracker needs `txindex=1` on the node.
- **An IPFS document cannot be read now** (timeout, gateway error) or the block's IPFS budget is spent: the record waits in `chain_record_queue` with status `pending` and is tried again later. Each run takes a few records of each sender in turn, records of accounts before move requests, so one sender's backlog cannot hold up the others. A move request read from the queue opens its approval window when it is recorded. It is processed as it would have been at its block, but against the registry as it is when it is read. After `IPFS_RETRY_ATTEMPTS` it is marked `failed` (logged at ERROR). To try a failed record again: `UPDATE chain_record_queue SET status = 'pending', attempts = 0, next_attempt_at = UTC_TIMESTAMP() WHERE txid = '<txid>';`
- **An IPFS document is invalid** (not a JSON object, larger than `IPFS_MAX_BYTES`, or not what its record says): the record is dropped with a log line. A document is content-addressed, so it cannot become valid later.
- **A record the database refuses, or that fails while it is processed:** it is undone on its own and logged at ERROR as `Record XX_ in <txid> (block N) skipped: ...`; the block's other records stand.
- A queued record whose block left the chain is marked `dropped`.

Useful queries:

```sql
SELECT status, reason, COUNT(*) FROM chain_record_queue GROUP BY status, reason;
SELECT txid, height, record, attempts, next_attempt_at, last_error FROM chain_record_queue WHERE status IN ('pending', 'failed') ORDER BY height;
```

## Recovering from a chain reorganization

The tracker reads a block only once it has `TRACKER_CONFIRMATIONS` confirmations, and checks that each block builds on the last block it processed (`previousblockhash` against `feed_log.hash`). When it does not, the node has switched to another branch below the tracker's position. The tracker then **stops processing blocks**, writes nothing, and logs at CRITICAL (repeated hourly while it stays stopped):

```
CHAIN REORGANIZATION at height H: the node's block H builds on <hash>, but the tracker processed <hash> at height H-1. The chains agree up to height F: feed_log rows from F+1 to H-1 name blocks that are no longer on the chain, ...
```

The status page then shows BlockAnalyzer as behind, and `status:watch` emails the operators. The tracker does not roll back by itself: records written from the lost blocks may have granted citizenship, counted votes or applied a move, and most of their transactions are usually mined again in the new branch.

To recover (F and H are the heights from the log line):

1. **Check the node.** `marscoin-cli getblockchaininfo` should show the expected chain and be in sync. Compare `marscoin-cli getblockhash F` and `getblockhash F+1` with `SELECT block, hash FROM feed_log WHERE block BETWEEN F AND H ORDER BY block, id;`. If the log says no common block was found within 1000 heights, stop: the node is likely on the wrong chain. Do not delete anything.
2. **List what was written from the lost blocks** (read only):
   ```sql
   SELECT id, tag, userid, address, txid, blockid FROM feed WHERE blockid > F ORDER BY blockid;
   SELECT id, proposal_id, vote, txid, block FROM votes WHERE block > F;
   SELECT id, txid, user_id, status, opened_height, applied_height FROM civic_move_requests WHERE opened_height > F OR applied_height > F;
   SELECT id, request_id, voter_user_id, txid, height FROM civic_move_votes WHERE height > F;
   SELECT id, txid, height, status FROM chain_record_queue WHERE height > F;
   ```
   So far (2026-11) none of the 24 blocks the tracker processed off the active chain carried a civic record; then all of these are empty and you can go to step 4.
3. **For each transaction listed**, run `marscoin-cli getrawtransaction <txid> 1`. If it is in a block of the active chain (`confirmations` > 0), its record stands: the tracker reads it again from its new block (feed rows are updated in place, and votes, move requests and move votes are recognised by txid). If it is not (unknown, or only in the mempool), its record no longer has a basis on the chain. Do not delete such rows on your own: write them down and review them with the owner, because undoing a citizenship (CT, `profile.citizen`), a counted vote or an applied move needs a decision.
4. **Let the tracker read the active chain from F+1:**
   ```sql
   DELETE FROM feed_log WHERE block > F;
   ```
   No restart is needed: the tracker checks again every 5 minutes and logs `Processing resumed ...`. It then reads F+1 onwards; queued records from lost blocks are marked `dropped`.

## Applications (GP) and the address binding planned for round 2

**Now.** An application record (`GP_<cid>`) counts only when sent from the account's current civic address, and its document must be an application: names are text (stored without HTML, cut to the citizen table's lengths), and a photo and a video are required, as links to `https://ipfs.marscoin.org/ipfs/<CID>` (a bare CID is read as one). Anything else is dropped. The document is not signed yet, so the tracker ties it to its sender as far as it can: it is not credited when it names an address (`data.civic` from the app, `address` from the website) other than the sender's, or when the same record (the same document, whichever way its CID is written) was used on the chain by another address first.

Accounts that share a photo or video can be listed with:

```sql
SELECT avatar_link, GROUP_CONCAT(userid) FROM citizen WHERE avatar_link LIKE 'https://ipfs.marscoin.org/ipfs/%' GROUP BY avatar_link HAVING COUNT(*) > 1;
SELECT liveness_link, GROUP_CONCAT(userid) FROM citizen WHERE liveness_link LIKE 'https://ipfs.marscoin.org/ipfs/%' GROUP BY liveness_link HAVING COUNT(*) > 1;
```

**Round 2: a signed application.** The applicant's civic key signs the record, binding it to that address.

- The document gains `"version": 2`, `"address"` (the civic address), `"t"` (Unix time) and `"sig"`: a Bitcoin-style message signature by `address` over
  `Martian Republic application: <address> at <t>: <sha256>`, where `<sha256>` is the hex SHA-256 of the canonical JSON (keys sorted, no spaces, UTF-8) of the application's fields (first name, last name, display name, bio, photo, video).
- The tracker verifies it with `message_signature.verify_message` (as for move requests) and requires `address` to be the sender. A version 2 record that fails is dropped.
- Version 1 records (unsigned) keep counting under today's rules, for applicants who published before. Once the app and the website have published version 2 for a while, unsigned records from accounts created after an announced date stop counting.
- Work needed: the app (`blue_modules/citizenship-publication.js`, `prepareCitizenshipPublication`: sign with the civic key before pinning), the website (`resources/views/citizen/join.blade.php`: the same, with the unlocked wallet key), and the tracker (`parse_application`, plus tests with real signatures, as `scripts/tests/test_civic_moves.py` makes them).
- Optional, same round: ask the liveness video to show the applicant's civic address, so that a video cannot be reused by another account.

## Read-only review commands

- `php artisan votes:review-issuances [--proposal=ID] [--all]` lists counted votes whose ballot issuance fails today's rule (at least three inputs, each the current civic address of a different citizen). It judges by today's registry, so a citizen who has moved since shows up as "not a current civic address": read each row before acting.
- `php artisan proposals:unmined [--all]` lists proposals the website recorded ahead of their block (`mined` NULL) whose transaction is in a block after all. Such a proposal neither opens for voting nor counts votes until `mined` is set. Processing its block by hand (above) confirms it when its author still signs with that civic address and is a citizen; otherwise review it and set `mined` to the block time shown.

## Running as its own user

`blockanalyzer.service` ran as root. `deploy/blockanalyzer.service` runs it as an unprivileged `blockanalyzer` user with a read-only view of the system. Nothing installs it; to switch (as root, at a quiet time):

1. **The user:** `useradd --system --no-create-home --shell /usr/sbin/nologin blockanalyzer`.
2. **Its node credentials.** The tracker can no longer read `/root/.marscoin`. Give it an RPC user of its own, limited to what it calls:
   - Generate an `rpcauth` line with the node's `share/rpcauth/rpcauth.py blockanalyzer` and add it to the node's `marscoin.conf`, with
     `rpcwhitelist=blockanalyzer:getblockcount,getblockhash,getblock,getblockheader,getrawtransaction`; restart the node.
   - Create `/etc/blockanalyzer/marscoin/marscoin.conf` (owner `root:blockanalyzer`, mode `0640`; the directory `0750`) with `rpcuser=blockanalyzer`, `rpcpassword=<the password rpcauth.py printed>`, `rpcconnect=127.0.0.1` and the node's `rpcport`.
   - Check: `sudo -u blockanalyzer marscoin-cli -datadir=/etc/blockanalyzer/marscoin getblockcount`.
3. **Its settings:** `/etc/blockanalyzer/tracker.env` (owner `root:blockanalyzer`, mode `0640`) with `DB_HOST`, `DB_PORT`, `DB_USERNAME`, `DB_PASSWORD`, `MARSCOIN_EXEC_PATH`, `MARSCOIN_CONF_PATH=/etc/blockanalyzer/marscoin`, and any `TRACKER_*`/`IPFS_*` settings. They take precedence over `../.env`. Better still, give it a MySQL user of its own with `SELECT, INSERT, UPDATE, DELETE` on the tracker's tables only (`feed`, `feed_log`, `tracker_state`, `chain_record_queue`, `profile`, `citizen`, `civic_wallet`, `hd_wallet`, `retired_addresses`, `civic_moves`, `civic_wallet_migrations`, `civic_move_requests`, `civic_move_votes`, `users`, `personal_access_tokens`, `population`, `proposals`, `forum_threads`, `votes`, `ballot_credits`, `publications`); `GET_LOCK` needs no grant.
4. **Install and switch:** `cp deploy/blockanalyzer.service /etc/systemd/system/`, then `systemctl daemon-reload && systemctl restart blockanalyzer.service`.
5. **Check:** `systemctl status blockanalyzer.service`, `journalctl -u blockanalyzer -n 50`, and `/var/log/blockanalyzer/track_marscoin.log`: it should log `Starting...`, then process or wait for blocks. If it cannot reach the node or the database, put the old unit back and restart.

The old log stays in `scripts/track_marscoin.log*`.

## Addresses listed for more than one account

An address that `civic_wallet`, `citizen` or `hd_wallet` lists for more than one account acts for nobody: the tracker logs a warning and credits nothing to it (before, the lookup took whichever row came first). The review found two such `hd_wallet` addresses. To list them:

```sql
SELECT public_addr, GROUP_CONCAT(DISTINCT user_id) FROM hd_wallet GROUP BY public_addr HAVING COUNT(DISTINCT user_id) > 1;
SELECT public_address, GROUP_CONCAT(DISTINCT userid) FROM citizen WHERE public_address <> '' GROUP BY public_address HAVING COUNT(DISTINCT userid) > 1;
```

Once the owner has decided which account each belongs to and the other rows are removed, a unique index on `hd_wallet.public_addr` keeps it that way (not added yet: it would fail while duplicates exist).
