#!/usr/bin/python
"""
Martian Republic Blockchain Transaction Analyzer

This script is designed to automatically process blockchain transactions specifically for the Martian Republic project. It identifies and caches OP_RETURN codes and related transaction data into a database for further analysis and application use.

The script operates by interfacing with the Marscoin blockchain through CLI commands, parsing transaction data, and performing several key operations as outlined below:

1. Retrieves the latest block hash and count using the Marscoin CLI's `getblockchaininfo` command. This serves as the starting point for transaction analysis.

2. For the latest block, it fetches all associated transactions by executing the `getblock <blockhash>` command, where `<blockhash>` is the hash of the latest or specified block.

3. For each transaction obtained from the block, it fetches the raw transaction data using `getrawtransaction <txid>`, where `<txid>` is the transaction ID.

4. The raw transaction data is then decoded using `decoderawtransaction <rawtx>`, which provides a detailed JSON representation of the transaction, including all its inputs (vin) and outputs (vout).

5. The script specifically looks for transaction outputs of the "nulldata" type, which indicate the presence of OP_RETURN data. The OP_RETURN data typically contains arbitrary data embedded by various applications for different purposes, such as proving ownership of a document without revealing the information itself.

6. Upon identifying an OP_RETURN output, the script extracts and decodes the associated data for caching and further analysis. This data often represents significant actions or statements on the blockchain, serving various use cases from simple messages to complex smart contract operations.

The script utilizes a robust error handling and reconnection strategy for database interactions to ensure resilience against transient network or database server issues. It employs parameterized SQL queries to prevent SQL injection attacks and logs significant events and errors for monitoring and debugging purposes.

By caching and analyzing blockchain transaction data, particularly OP_RETURN outputs, this script aids in uncovering insights and supporting the development of blockchain-based applications for the Martian Republic.

Dependencies:
- Python 3
- PyMySQL
- Marscoin CLI installed and configured
- Access to a MySQL database configured as per the script's DB_CONFIG

Usage:
Ensure the Marscoin CLI is correctly installed and configured, including setting the necessary environment variables for database and CLI paths. Run this script in an environment where Python and the required dependencies are installed. The script can be executed as a cron job or a background process for continuous operation.

Note: This script is part of the Martian Republic project and is tailored for analyzing Marscoin blockchain transactions. It requires access to a running Marscoin node and a configured database for storing transaction data.
"""
import re
import os
import sys
import json
import math
import time
import requests
import pymysql as MySQLdb
from datetime import datetime
from dotenv import load_dotenv
from pymysql.cursors import DictCursor
from subprocess import Popen, PIPE
from datetime import timezone, timedelta
import re
import secrets
import string
import base64
import vote_validation
import record_author
import message_signature

# Load environment variables. Settings already in the environment win (the
# service may pass them from an EnvironmentFile, see deploy/); a .env the
# service's user may not read is skipped.
try:
    load_dotenv("../.env")
except OSError:
    pass

# Set up logging
import logging
from logging.handlers import TimedRotatingFileHandler

# Configure logger
logger = logging.getLogger(__name__)
logger.setLevel(logging.INFO)
logger.propagate = True

# File handler for logging into a file
file_handler = TimedRotatingFileHandler(os.getenv('TRACKER_LOG_FILE', './track_marscoin.log'), when='midnight', interval=1, backupCount=10, encoding='utf-8')
file_handler.setLevel(logging.INFO)
formatter = logging.Formatter('%(asctime)s - %(name)s - %(levelname)s - %(message)s')
file_handler.setFormatter(formatter)

# Add the file handler to the logger
logger.addHandler(file_handler)

# Stream handler for logging to stdout
stream_handler = logging.StreamHandler(sys.stdout)
stream_handler.setLevel(logging.INFO)
stream_handler.setFormatter(formatter)

# Add the stream handler to the logger
logger.addHandler(stream_handler)

# Database configuration
DB_CONFIG = {
    'host': os.getenv('DB_HOST'),
    'port': int(os.getenv('DB_PORT')),
    'user': os.getenv('DB_USERNAME'),
    'passwd': os.getenv('DB_PASSWORD'),
    'db': "mrswalletdb"
}

MARSCOIN_EXEC_PATH = os.getenv('MARSCOIN_EXEC_PATH')
MARSCOIN_CONF_PATH = os.getenv('MARSCOIN_CONF_PATH')


def env_number(name, default, kind=int):
    try:
        return kind(os.getenv(name, default))
    except (TypeError, ValueError):
        return default


def db_connect(attempts=3, delay=5):
    """
    Attempts to connect to the database with a specified number of retries.

    :param attempts: Number of connection attempts
    :param delay: Delay between attempts in seconds
    :return: db connection and cursor if successful, None otherwise
    """
    for attempt in range(attempts):
        try:
            db = MySQLdb.connect(**DB_CONFIG, cursorclass=DictCursor)
            return db, db.cursor()
        except MySQLdb.Error as e:
            logger.error("Database connection error: %s", e)
            if attempt < attempts - 1:  # Not on last attempt
                logger.info("Attempting to reconnect in %s seconds...", delay)
                time.sleep(delay)
            else:
                logger.critical("Failed to connect to the database after %s attempts.", attempts)
    return None, None


class ChainReadError(Exception):
    """
    The node could not be asked, or did not answer. The block being read is
    abandoned, written to nowhere, and read again after a pause: a record
    must never be dropped or credited wrongly because a lookup failed.
    """


def node_call(*args):
    """The node's answer to a marscoin-cli call, parsed as JSON where it is JSON. Raises ChainReadError."""
    try:
        command = [MARSCOIN_EXEC_PATH, "-datadir=" + MARSCOIN_CONF_PATH, *[str(arg) for arg in args]]
        p = Popen(command, stdout=PIPE, stderr=PIPE, encoding='utf8')
        output, errors = p.communicate(timeout=120)
    except Exception as e:
        raise ChainReadError(f"marscoin-cli {args[0]}: {e}")
    if p.returncode != 0:
        raise ChainReadError(f"marscoin-cli {args[0]} {' '.join(str(arg) for arg in args[1:])[:80]}: {errors.strip()[:200]}")
    output = output.strip()
    try:
        return json.loads(output)
    except ValueError:
        return output


def node(*args):
    """node_call, but None instead of an exception."""
    try:
        return node_call(*args)
    except ChainReadError as e:
        logger.error(str(e))
        return None


def get_txs(block_hash):
    """The transaction ids of a block. Raises ChainReadError."""
    block = node_call("getblock", block_hash)
    if not isinstance(block, dict) or not isinstance(block.get('tx'), list):
        raise ChainReadError(f"block {block_hash} could not be read")
    return block['tx']


def get_tx_details(txid):
    """
    The decoded transaction for a given transaction ID. Raises
    ChainReadError: every transaction a mined record or its inputs name
    exists (the node runs with txindex=1), so a failed lookup is a failure
    of the node, never an answer.

    The node decodes it in one call. Passing the raw transaction back on the
    command line to be decoded, as this used to, failed for large transactions
    ("Argument list too long") and silently skipped them.
    """
    transaction = node_call("getrawtransaction", txid, 1)
    if not isinstance(transaction, dict):
        raise ChainReadError(f"transaction {txid} could not be read")
    return transaction


class Block:
    """A block as the tracker uses it. `mined` is its time as local time, as elsewhere in this script."""

    def __init__(self, details):
        self.height = details['height']
        self.hash = details['hash']
        self.time = details['time']
        self.median_time = details.get('mediantime', details['time'])
        self.previous_hash = details.get('previousblockhash')
        self.confirmations = details.get('confirmations', 0)
        self.mined = datetime.fromtimestamp(self.time)


def block_at(height):
    """The block at a height of the node's active chain. Raises ChainReadError."""
    block_hash = node_call("getblockhash", height)
    details = node_call("getblock", block_hash) if isinstance(block_hash, str) else None
    if not isinstance(details, dict):
        raise ChainReadError(f"block {height} could not be read")
    return Block(details)


def chain_tip():
    tip = node_call("getblockcount")
    if not isinstance(tip, int):
        raise ChainReadError("the node did not report its height")
    return tip


# A block is processed only once it has this many confirmations (it and
# TRACKER_CONFIRMATIONS - 1 blocks on top), so that the usual short
# reorganisations happen before the tracker reads it.
TRACKER_CONFIRMATIONS = max(env_number('TRACKER_CONFIRMATIONS', 6), 1)


class ChainReorganized(Exception):
    """
    The block after the last one processed does not build on it: the node
    has switched to another chain. The tracker stops; an operator recovers
    (docs/TRACKER.md). Rolling back by guesswork could undo citizenship,
    votes or moves that still stand.
    """

    def __init__(self, height, stored_hash, previous_hash, fork_height=None):
        self.height, self.stored_hash, self.previous_hash, self.fork_height = height, stored_hash, previous_hash, fork_height
        super().__init__(f"block {height} builds on {previous_hash}, but the tracker processed {stored_hash} at height {height - 1}")


def fork_height(cur, height, limit=1000):
    """
    The highest processed height below `height` whose block is still on the
    node's active chain (the chains agree up to it), or None when there is
    none within `limit` blocks. Read only.
    """
    for candidate in range(height - 1, max(height - 1 - limit, 0), -1):
        cur.execute("SELECT hash FROM feed_log WHERE block = %s ORDER BY id DESC LIMIT 1", (candidate,))
        row = cur.fetchone()
        if row and row['hash'] == node_call("getblockhash", candidate):
            return candidate
    return None


def load_next_block(cur):
    """
    The next block to process, after the last one in feed_log, or None when
    the node has none with TRACKER_CONFIRMATIONS confirmations yet. Raises
    ChainReadError when the node fails, and ChainReorganized when the next
    block does not build on the last one processed.
    """
    # A dropped database connection must reach the main loop, which
    # reconnects. Swallowing it here once left the tracker idle for months.
    cur.execute('SELECT * FROM feed_log ORDER BY block DESC, id DESC LIMIT 1')
    last_processed_block = cur.fetchone()
    next_block_height = last_processed_block['block'] + 1 if last_processed_block else 1
    if chain_tip() - next_block_height + 1 < TRACKER_CONFIRMATIONS:
        return None
    block = block_at(next_block_height)
    if block.confirmations < TRACKER_CONFIRMATIONS:
        return None
    if last_processed_block and last_processed_block['hash'] and block.previous_hash != last_processed_block['hash']:
        raise ChainReorganized(block.height, last_processed_block['hash'], block.previous_hash)
    return block


def get_specific_block_details(cur, block_height):
    """A block to process by hand. Refused (None) until it has TRACKER_CONFIRMATIONS confirmations."""
    block = block_at(block_height)
    if block.confirmations < TRACKER_CONFIRMATIONS:
        logger.error(f"Block {block_height} has {block.confirmations} confirmation(s); it is processed once it has {TRACKER_CONFIRMATIONS}")
        return None
    return block


def utc_datetime(unix_time):
    """A Unix time as naive UTC, as the website stores times."""
    return datetime.fromtimestamp(unix_time, tz=timezone.utc).replace(tzinfo=None)


# The website decides a proposal only once votes up to its closing time are
# final: the tracker has processed a block whose median time is past it, and
# TRACKER_SETTLE_BLOCKS more blocks after that one (tracker_state below).
TRACKER_SETTLE_BLOCKS = env_number('TRACKER_SETTLE_BLOCKS', 3)

TRACKER_STATE_UPSERT = """
    INSERT INTO tracker_state (id, height, block_hash, block_time, median_time, settled_height, settled_median_time, updated_at)
    VALUES (1, %s, %s, %s, %s, %s, %s, %s)
    ON DUPLICATE KEY UPDATE height = VALUES(height), block_hash = VALUES(block_hash), block_time = VALUES(block_time),
        median_time = VALUES(median_time), settled_height = VALUES(settled_height),
        settled_median_time = VALUES(settled_median_time), updated_at = VALUES(updated_at);
    """


def record_tracker_state(cur, block):
    """
    Tells the website how far the tracker has read the chain: the block just
    processed and the median time of the block TRACKER_SETTLE_BLOCKS below
    it. Every vote whose block's median time is before settled_median_time
    has been counted, and the block that passed it is buried that deep.
    (Median times only rise along a chain, so no later block can carry a vote
    for a window that closed before it.)
    """
    settled = block_at(max(block.height - TRACKER_SETTLE_BLOCKS, 0))
    cur.execute(TRACKER_STATE_UPSERT, (
        block.height, block.hash, utc_datetime(block.time), utc_datetime(block.median_time),
        settled.height, utc_datetime(settled.median_time), utc_now(),
    ))


def record_block_processed(cur, db, block):
    """
    Records that a block has been processed and commits the block: its
    records, its feed_log row and tracker_state are written together, or
    (on any failure) none of them and the block is processed again.
    """
    try:
        insert_query = """
        INSERT INTO feed_log (block, hash, mined, processed_at)
        VALUES (%s, %s, %s, NOW())
        ON DUPLICATE KEY UPDATE hash = VALUES(hash), mined = VALUES(mined), processed_at = NOW();
        """
        cur.execute(insert_query, (block.height, block.hash, block.mined))
        record_tracker_state(cur, block)
        db.commit()
        logger.info(f"Recorded block {block.height} as processed.")
    except BaseException:
        db.rollback()
        raise


RETIRED_ADDRESS_QUERIES = (
    "SELECT 1 FROM retired_addresses WHERE address = %s LIMIT 1",
    "SELECT 1 FROM civic_moves WHERE old_address = %s AND status = 'confirmed' LIMIT 1",
    "SELECT 1 FROM civic_wallet_migrations WHERE old_address = %s AND status = 'confirmed' LIMIT 1",
)


def is_retired_address(cur, address):
    """
    True when an address may no longer act for anyone: it is listed in
    retired_addresses (php artisan civic:retire), or an account has moved its
    civic identity away from it. Its key must be treated as known to others.

    Database errors are not swallowed here: the main loop then reconnects and
    processes the block again, rather than crediting a record to an address
    that might be retired.
    """
    if not address:
        return False
    for query in RETIRED_ADDRESS_QUERIES:
        cur.execute(query, (address,))
        if cur.fetchone():
            return True
    return False


def get_user_by_address(cur, address):
    """
    The user an address acts for, or None. A retired address acts for nobody.
    """
    if is_retired_address(cur, address):
        return None
    return find_user_by_address(cur, address)


def find_user_by_address(cur, address):
    """
    The user ID the registry knows a public address for, or None. Does not
    check whether the address is retired; use get_user_by_address.

    The civic wallet comes first: its address is unique and is not taken
    from the browser. The website once let anyone write the address on
    their own citizen record, so that one must not override a civic owner.
    An address that one of the tables lists for more than one account acts
    for nobody: picking one of them would be a guess.
    """
    for table, query in (
        ('civic_wallet', "SELECT DISTINCT user_id AS owner FROM civic_wallet WHERE public_addr = %s LIMIT 2"),
        ('citizen', "SELECT DISTINCT userid AS owner FROM citizen WHERE public_address = %s LIMIT 2"),
        ('hd_wallet', "SELECT DISTINCT user_id AS owner FROM hd_wallet WHERE public_addr = %s LIMIT 2"),
    ):
        cur.execute(query, (address,))
        owners = [row['owner'] for row in cur.fetchall() if row['owner'] is not None]
        if len(owners) > 1:
            logger.warning(f"Address {address} is listed in {table} for more than one account ({', '.join(map(str, owners))}); it acts for nobody")
            return None
        if owners:
            return owners[0]
    return None


def mark_application_submitted(cur, db, userid):
    """
    Marks in the user's profile that an application has been submitted.
    """
    cur.execute("UPDATE profile SET has_application = 1 WHERE userid = %s", (userid,))


def mark_application_processed(cur, db, userid):
    """
    Marks in the user's profile that an application has been completed.
    """
    cur.execute("UPDATE profile SET  general_public = 1, has_application = 0 WHERE userid = %s", (userid,))


# IPFS handling
##################
#
# Records name a JSON document on IPFS. Reading one must never hold up the
# tracker: anyone can publish a record naming a CID that does not exist, and
# a gateway waits about a minute before giving up on one. So every fetch has
# connect and read timeouts and an overall deadline, reads at most
# IPFS_MAX_BYTES, and a block may spend only so many fetches and seconds on
# IPFS. Records over that budget are deferred to chain_record_queue and read
# later (drain_record_queue). Documents are content-addressed: one that is
# invalid stays invalid, and one that just failed is not asked for again for
# a while.

IPFS_GATEWAY = 'https://ipfs.marscoin.org/ipfs/'
IPFS_CONNECT_TIMEOUT = env_number('IPFS_CONNECT_TIMEOUT', 5, float)
IPFS_READ_TIMEOUT = env_number('IPFS_READ_TIMEOUT', 10, float)
IPFS_FETCH_SECONDS = env_number('IPFS_FETCH_SECONDS', 15, float)
IPFS_MAX_BYTES = env_number('IPFS_MAX_BYTES', 64 * 1024)
IPFS_FETCHES_PER_BLOCK = env_number('IPFS_FETCHES_PER_BLOCK', 50)
IPFS_SECONDS_PER_BLOCK = env_number('IPFS_SECONDS_PER_BLOCK', 60, float)
IPFS_MOVE_FETCHES_PER_BLOCK = env_number('IPFS_MOVE_FETCHES_PER_BLOCK', 3)
IPFS_FETCHES_PER_SENDER = env_number('IPFS_FETCHES_PER_SENDER', 5)
IPFS_SECONDS_PER_SENDER = env_number('IPFS_SECONDS_PER_SENDER', 10, float)
IPFS_QUEUE_FETCHES = env_number('IPFS_QUEUE_FETCHES', 10)
IPFS_QUEUE_SECONDS = env_number('IPFS_QUEUE_SECONDS', 30, float)
IPFS_FAILED_SECONDS = env_number('IPFS_FAILED_SECONDS', 900, float)
IPFS_FAILED_CACHE_SIZE = 10000


class IpfsUnavailable(Exception):
    """The document could not be read now (timeout, gateway error). It may be readable later."""


class IpfsDeferred(IpfsUnavailable):
    """The fetch budget of this block (or queue run) is spent; the record is read later."""


class SenderShareSpent(IpfsDeferred):
    """This sender's share of the budget is spent; other senders' records may still be read."""


class FetchBudget:
    """
    How many fetches, and seconds of fetching, a block or a queue run may
    spend on IPFS: in all, on move requests, and for any one sender.
    """

    def __init__(self, fetches, seconds, move_fetches=None, sender_fetches=None, sender_seconds=None):
        self.fetches = fetches
        self.move_fetches = fetches if move_fetches is None else move_fetches
        self.sender_fetches = fetches if sender_fetches is None else sender_fetches
        self.sender_seconds = seconds if sender_seconds is None else sender_seconds
        self.seconds = seconds
        self.by_sender = {}  # sender -> [fetches, seconds]

    def spend(self, move=False, sender=None):
        if self.fetches <= 0 or self.seconds <= 0 or (move and self.move_fetches <= 0):
            raise IpfsDeferred("the IPFS budget of this block is spent")
        used = self.by_sender.setdefault(sender, [0, 0.0]) if sender is not None else None
        if used is not None and (used[0] >= self.sender_fetches or used[1] >= self.sender_seconds):
            raise SenderShareSpent(f"{sender} has used its share of this block's IPFS budget")
        self.fetches -= 1
        if move:
            self.move_fetches -= 1
        if used is not None:
            used[0] += 1

    def took(self, seconds, sender=None):
        self.seconds -= seconds
        if sender is not None and sender in self.by_sender:
            self.by_sender[sender][1] += seconds


_fetch_budget = None  # the budget in force; None outside block and queue processing
_failed_cids = {}  # cid -> (until, invalid): content-addressed, so invalid is for good
_block_documents = None  # documents read for the block being processed (prefetch_documents); None otherwise


class fetch_budget:
    """with fetch_budget(...): IPFS reads inside are limited to that budget."""

    def __init__(self, fetches, seconds, move_fetches=None, sender_fetches=None, sender_seconds=None):
        self.budget = FetchBudget(fetches, seconds, move_fetches, sender_fetches, sender_seconds)

    def __enter__(self):
        global _fetch_budget
        self.outer, _fetch_budget = _fetch_budget, self.budget
        return self.budget

    def __exit__(self, *exc):
        global _fetch_budget
        _fetch_budget = self.outer
        return False


def reset_ipfs_state():
    """Forgets failed CIDs (for tests, and an operator's console)."""
    global _fetch_budget
    _fetch_budget = None
    _failed_cids.clear()


def remember_failed_cid(cid, invalid):
    if len(_failed_cids) >= IPFS_FAILED_CACHE_SIZE:
        for key in list(_failed_cids)[:IPFS_FAILED_CACHE_SIZE // 10]:
            del _failed_cids[key]
    _failed_cids[cid] = (float('inf') if invalid else time.monotonic() + IPFS_FAILED_SECONDS, invalid)


def fetch_ipfs_data(ipfs_hash):
    """
    The JSON object an IPFS CID names, or None when the document is not a
    JSON object of at most IPFS_MAX_BYTES. Raises IpfsUnavailable when it
    cannot be read now.
    """
    if not CID_PATTERN.match(ipfs_hash or '') or len(ipfs_hash) > 100:
        return None
    started = time.monotonic()
    try:
        response = requests.get(IPFS_GATEWAY + ipfs_hash, stream=True, timeout=(IPFS_CONNECT_TIMEOUT, IPFS_READ_TIMEOUT))
    except requests.RequestException as e:
        raise IpfsUnavailable(f"IPFS gateway: {e.__class__.__name__}")
    try:
        # Any answer but 200 says something about the gateway (not found yet,
        # rate limited, refused by a firewall), not about the document.
        if response.status_code != 200:
            raise IpfsUnavailable(f"IPFS gateway answered {response.status_code}")
        declared = response.headers.get('Content-Length')
        if declared and declared.isdigit() and int(declared) > IPFS_MAX_BYTES:
            logger.error(f"IPFS document {ipfs_hash} is larger than {IPFS_MAX_BYTES} bytes")
            return None
        body = bytearray()
        try:
            for chunk in response.iter_content(chunk_size=8192):
                body.extend(chunk)
                if len(body) > IPFS_MAX_BYTES:
                    logger.error(f"IPFS document {ipfs_hash} is larger than {IPFS_MAX_BYTES} bytes")
                    return None
                if time.monotonic() - started > IPFS_FETCH_SECONDS:
                    raise IpfsUnavailable(f"IPFS document took longer than {IPFS_FETCH_SECONDS:g} s")
        except requests.RequestException as e:
            raise IpfsUnavailable(f"IPFS gateway: {e.__class__.__name__}")
    finally:
        response.close()
    try:
        document = json.loads(bytes(body).decode('utf-8'))
    except (ValueError, RecursionError, MemoryError):  # UnicodeDecodeError is a ValueError
        logger.error(f"IPFS document {ipfs_hash} is not JSON (or nested too deeply)")
        return None
    if not isinstance(document, dict):
        logger.error(f"IPFS document {ipfs_hash} is not a JSON object")
        return None
    return document


def ipfs_document(cid, move=False, sender=None):
    """
    The document a record names, read within the budget in force, or None
    when it is invalid: then the record is dropped. Raises IpfsUnavailable
    when it cannot be read now, and IpfsDeferred when the budget is spent;
    either way the record waits in chain_record_queue. `move` marks a move
    request, which comes from an address no account knows yet and so has a
    smaller share of the budget; `sender`, the record's sender, which may
    use only IPFS_FETCHES_PER_SENDER of it.
    """
    if _block_documents is not None and cid in _block_documents:
        return _block_documents[cid]
    failed = _failed_cids.get(cid)
    if failed and failed[0] > time.monotonic():
        if failed[1]:
            logger.warning(f"IPFS document {cid} not read again: it is invalid")
            return None
        raise IpfsUnavailable(f"IPFS document {cid} failed recently")
    if _fetch_budget is not None:
        _fetch_budget.spend(move, sender)
    started = time.monotonic()
    try:
        document = fetch_ipfs_data(cid)
    except IpfsUnavailable as e:
        remember_failed_cid(cid, invalid=False)
        logger.error(f"IPFS document {cid} could not be read: {e}")
        raise
    finally:
        if _fetch_budget is not None:
            _fetch_budget.took(time.monotonic() - started, sender)
    if document is None:
        remember_failed_cid(cid, invalid=True)
    elif _block_documents is not None:
        _block_documents[cid] = document
    return document


# Applications (GP_). The app pins {"data": {firstName, lastName,
# displayName, bio, photo, video, civic}, "meta": {...}}; the website pins
# {firstname, lastname, displayname, shortbio, avatar_link, liveness_link,
# address, timestamp}. Photo and video must be links to the Republic's IPFS
# gateway (a bare CID is read as one).
IPFS_LINK = re.compile(r'^https://ipfs\.marscoin\.org/ipfs/(Qm[1-9A-HJ-NP-Za-km-z]{44}|b[a-z2-7]{20,100})$')
APPLICATION_FIELDS = {
    # column: (app key, website key, longest)
    'firstname': ('firstName', 'firstname', 100),
    'lastname': ('lastName', 'lastname', 100),
    'displayname': ('displayName', 'displayname', 200),
    'shortbio': ('bio', 'shortbio', 2000),
}
APPLICATION_LINKS = {'avatar_link': ('photo', 'avatar_link'), 'liveness_link': ('video', 'liveness_link')}
APPLICATION_DEFAULTS = {'firstname': 'DefaultFirstName', 'lastname': 'DefaultLastName'}


def _varint(data, at):
    """(value, next position) of an unsigned varint in data, or (None, at)."""
    value, shift = 0, 0
    while at < len(data) and shift < 63:
        byte = data[at]
        value |= (byte & 0x7F) << shift
        at += 1
        if not byte & 0x80:
            return value, at
        shift += 7
    return None, at


def cid_key(cid):
    """
    What a CID names, independent of how it is written: the codec and the
    multihash. A CIDv0 (Qm...) and its CIDv1 form (b...) name the same
    document and get the same key. None when it is not a CID.
    """
    if not isinstance(cid, str) or not CID_PATTERN.match(cid):
        return None
    if cid.startswith('Qm'):
        number = 0
        for char in cid:
            number = number * 58 + message_signature.BASE58.index(char)
        return f"112:{number.to_bytes(34, 'big').hex()}"  # dag-pb (0x70), sha2-256 multihash
    try:
        raw = base64.b32decode(cid[1:].upper() + '=' * (-len(cid[1:]) % 8))
    except (ValueError, TypeError):
        return None
    version, at = _varint(raw, 0)
    codec, at = _varint(raw, at) if version == 1 else (None, at)
    return f"{codec}:{raw[at:].hex()}" if codec is not None and at < len(raw) else None


def ipfs_link(value):
    """The gateway link for a photo or video reference, '' for none, or None when it is anything else."""
    if value is None or value == '':
        return ''
    if not isinstance(value, str) or len(value) > 200:
        return None
    value = value.strip()
    if CID_PATTERN.match(value) and len(value) <= 100:
        return IPFS_GATEWAY + value
    return value if IPFS_LINK.match(value) else None


def parse_application(document):
    """
    (citizen fields, the address the application names or None, None) for
    an application of either format, or (None, None, reason).
    """
    app = isinstance(document.get('data'), dict)
    data = document['data'] if app else document
    fields = {}
    for column, (app_key, web_key, longest) in APPLICATION_FIELDS.items():
        key = app_key if app else web_key
        value = data.get(key, APPLICATION_DEFAULTS.get(column, ''))
        if value is not None and not isinstance(value, str):
            return None, None, f"its {key} is not text"
        fields[column] = plain_text(value, longest)
    for column, (app_key, web_key) in APPLICATION_LINKS.items():
        key = app_key if app else web_key
        link = ipfs_link(data.get(key))
        if link is None:
            return None, None, f"its {key} is not a link to {IPFS_GATEWAY}<CID>"
        if not link:
            return None, None, f"it has no {key}"
        fields[column] = link
    if app:
        named = data['civic'] if 'civic' in data else data.get('address')
    else:
        named = data.get('address')
    if named is not None and not isinstance(named, str):
        return None, None, "the address it names is not text"
    return fields, named, None


def update_or_insert_applicant(cur, db, addr, fields, userid):
    """
    Updates or inserts the applicant data (parse_application) into the citizen table.

    addr is the account's civic address, which signed the application. An
    application never changes the address of an existing citizen record: it
    only fills it in when the record has none. Moving a civic identity is a
    separate step: a citizen-approved MV_ record (see the civic moves below).
    """
    if not fields['avatar_link']:
        logger.info("No avatar link found. Not overwriting the citizen record with empty data.")
        return None
    cur.execute("SELECT id FROM citizen WHERE userid = %s", (userid,))
    values = (fields['firstname'], fields['lastname'], fields['displayname'], fields['shortbio'], fields['avatar_link'], fields['liveness_link'])
    if cur.fetchone():
        # Update existing entry; its address is kept (filled in only when empty)
        cur.execute("""UPDATE citizen SET firstname = %s, lastname = %s, displayname = %s, shortbio = %s, avatar_link = %s, liveness_link = %s, public_address = COALESCE(NULLIF(public_address, ''), %s), updated_at = NOW() WHERE userid = %s""",
                    values + (addr, userid))
    else:
        cur.execute("""INSERT INTO citizen (userid, firstname, lastname, displayname, shortbio, avatar_link, liveness_link, public_address, created_at, updated_at) VALUES (%s, %s, %s, %s, %s, %s, %s, %s, NOW(), NOW())""",
                    (userid,) + values + (addr,))
    mark_application_submitted(cur, db, userid)
    logger.info("Application cached successfully")


def get_author_name_by_user_id(cur, user_id):
    """
    Fetches the first and last name of a user by their ID from the citizen table.

    Args:
    cur: Database cursor to execute the query.
    user_id: The user ID of the citizen.

    Returns:
    The concatenated first and last name of the user, or None if not found.
    """
    try:
        cur.execute("SELECT firstname, lastname FROM citizen WHERE userid = %s", (user_id,))
        result = cur.fetchone()
        if result:
            # Concatenate first name and last name to form the author's name
            author_name = f"{result['firstname']} {result['lastname']}".strip()
            return author_name
        else:
            return None
    except Exception as e:
        logger.error(f"Error retrieving author name for user ID {user_id}: {e}")
        return None

CID_PATTERN = re.compile(r'^(Qm[1-9A-HJ-NP-Za-km-z]{44}|b[a-z2-7]{20,})$')


def find_proposal_by_ipfs(cur, ipfs_hash):
    """
    The proposal a record refers to, with its voting window. When the website
    and this tracker have both recorded the same proposal, the row carrying the
    lifecycle timestamps is the authoritative one.
    """
    if not CID_PATTERN.match(ipfs_hash or ''):
        return None
    cur.execute(
        "SELECT id, mined, screening_ends_at, voting_ends_at FROM proposals WHERE ipfs_hash = %s OR ipfs_hash LIKE %s "
        "ORDER BY (mined IS NULL), (voting_ends_at IS NULL), id LIMIT 1",
        (ipfs_hash, f"%/{ipfs_hash}"),
    )
    return cur.fetchone()


def find_proposal_id_by_ipfs(cur, ipfs_hash):
    proposal = find_proposal_by_ipfs(cur, ipfs_hash)
    return proposal['id'] if proposal else None


def voting_citizen(cur, address):
    """
    The user id of the citizen whose current civic address this is, or None.

    Only a citizen's current civic address can fund a ballot issuance: their
    web-wallet and older addresses act for the same person, so accepting them
    would let one citizen fill an issuance, and its ballots, alone.
    """
    if not address or is_retired_address(cur, address):
        return None
    cur.execute("SELECT user_id FROM civic_wallet WHERE public_addr = %s", (address,))
    owners = {row['user_id'] for row in cur.fetchall() if row['user_id'] is not None}
    if len(owners) != 1:
        return None
    userid = owners.pop()
    cur.execute("SELECT 1 FROM feed WHERE tag = 'CT' AND userid = %s LIMIT 1", (userid,))
    return userid if cur.fetchone() is not None else None


def credited_citizens(cur, proposal_id):
    """
    (user ids credited on a proposal, ballot issuances that credited them).
    Rows from before credits were kept per person name only an address; they
    count for the account that address belongs to.
    """
    cur.execute("SELECT user_id, address, join_txid FROM ballot_credits WHERE proposal_id = %s", (proposal_id,))
    citizens, issuances = set(), set()
    for row in list(cur.fetchall()):
        issuances.add(row['join_txid'])
        userid = row['user_id'] if row['user_id'] is not None else find_user_by_address(cur, row['address'])
        if userid is not None:
            citizens.add(userid)
    return citizens, issuances


def utc_timestamp(value):
    """Unix time of a lifecycle timestamp. The website stores these in UTC."""
    return value.replace(tzinfo=timezone.utc).timestamp() if value else None


#Caching functions
##################
def cache_vote(cur, db, head, body, transaction, height, mined, median_time=None):
    """
    Count an anonymous vote if, and only if, it satisfies the rules in
    vote_validation: it spends a ballot issued to citizens, voting is open,
    and no citizen is counted twice.

    Args:
    cur: Database cursor to execute the query.
    db: Database connection object for committing the transaction.
    head: The voting indication (PRY, PRN, PRA).
    body: The IPFS record of the proposal voted on.
    transaction: The decoded vote transaction.
    height: The block height at which the vote was mined.
    mined: The time the block was mined (local time, as elsewhere in this script).
    median_time: The block's median time (Unix), which decides whether voting
        was open. A miner sets a block's own time within wide limits; the
        median of the last 11 blocks it cannot move, and it only rises.
        (Without it, as in tests that pass none, the block time is used.)
    """
    txid = transaction['txid']
    vote = vote_validation.VOTE_TAGS.get(head)
    if vote is None:
        logger.error(f"Invalid vote head: {head}")
        return

    proposal = find_proposal_by_ipfs(cur, body)
    if proposal is None:
        logger.error(f"Vote {txid} not counted: no proposal with IPFS hash {body}")
        return
    proposal_id = proposal['id']
    if proposal['mined'] is None:
        # Recorded by the website from a transaction in the mempool, which
        # may never be mined (or be replaced): not a proposal until it is.
        logger.warning(f"Vote {txid} not counted: proposal {proposal_id} is not confirmed on the chain")
        return

    cur.execute("SELECT 1 FROM votes WHERE txid = %s LIMIT 1", (txid,))
    if cur.fetchone():
        return  # already counted (a block being processed again)

    opens_at = utc_timestamp(proposal['screening_ends_at'])
    closes_at = utc_timestamp(proposal['voting_ends_at'])
    when = median_time if median_time is not None else mined.timestamp()
    if not vote_validation.voting_open(when, opens_at, closes_at):
        logger.warning(f"Vote {txid} not counted: voting on proposal {proposal_id} was not open at block {height}")
        return

    ballot, reason = vote_validation.examine_vote(transaction, get_tx_details, lambda address: voting_citizen(cur, address))
    if ballot is None:
        logger.warning(f"Vote {txid} not counted: {reason}")
        return

    # Credit this issuance's citizens to the proposal the first time one of
    # its ballots is used; the unique keys keep a citizen credited once.
    credited, issuances = credited_citizens(cur, proposal_id)
    if ballot['ballot_txid'] not in issuances:
        address_of = dict(zip(ballot['citizens'], ballot['addresses']))
        for userid in vote_validation.issuance_allowance(ballot['citizens'], credited):
            cur.execute(
                "INSERT IGNORE INTO ballot_credits (proposal_id, join_txid, address, user_id, created_at) VALUES (%s, %s, %s, %s, NOW())",
                (proposal_id, ballot['ballot_txid'], address_of[userid], userid),
            )
    cur.execute("SELECT COUNT(*) AS n FROM ballot_credits WHERE proposal_id = %s AND join_txid = %s", (proposal_id, ballot['ballot_txid']))
    allowance = cur.fetchone()['n']
    cur.execute("SELECT COUNT(*) AS n FROM votes WHERE proposal_id = %s AND ballot_txid = %s", (proposal_id, ballot['ballot_txid']))
    counted = cur.fetchone()['n']
    if counted >= allowance:
        logger.warning(f"Vote {txid} not counted: every citizen in its ballot issuance is already counted on proposal {proposal_id}")
        return

    cur.execute(
        "INSERT INTO votes (vote, proposal_id, txid, mined, block, ballot_txid, ballot_vout, created_at) "
        "VALUES (%s, %s, %s, %s, %s, %s, %s, NOW())",
        (vote, proposal_id, txid, mined, height, ballot['ballot_txid'], ballot['ballot_vout']),
    )
    logger.info(f"Counted vote {txid} on proposal {proposal_id}")


def cache_signed_messages(cur, db, addr, head, body, userid, txid, block, blockdate):
    """
    Cache signed messages in the database, using the message content from IPFS.
    Only a post sent from the account's current civic address is recorded.
    """
    if not is_civic_address_of(cur, userid, addr):
        logger.warning(f"Signed post {txid} of user {userid} skipped: signed by {addr}, which is not the account's current civic address")
        return
    ipfs_data = ipfs_document(body, sender=addr)

    # If the IPFS fetch is unsuccessful or the 'post' field is missing, log an error and skip caching
    if not ipfs_data or 'data' not in ipfs_data or 'post' not in ipfs_data['data']:
        logger.error(f"IPFS data not accessible or incomplete for hash: {body}. Skipping caching signed message.")
        return
    
    post_message = ipfs_data['data']['post']
    if not isinstance(post_message, str):
        logger.warning(f"Signed post {txid} dropped: its post is not text")
        return
    post_message = plain_text(post_message, 765)  # feed.message is 765 characters
    embedded_link = f'https://ipfs.marscoin.org/ipfs/{body}'
    
    insert_query = """
    INSERT INTO feed (address, userid, tag, message, embedded_link, txid, blockid, mined, updated_at, created_at) 
    VALUES (%s, %s, %s, %s, %s, %s, %s, %s, NOW(), NOW())
    ON DUPLICATE KEY UPDATE mined = VALUES(mined), blockid = VALUES(blockid), updated_at = NOW();
    """
    cur.execute(insert_query, (addr, userid, head, post_message, embedded_link, txid, block, blockdate))
    logger.info("Successfully cached signed message for txid: %s", txid)


FEED_UPSERT = """
    INSERT INTO feed (address, userid, tag, message, embedded_link, txid, blockid, mined, updated_at, created_at)
    VALUES (%s, %s, %s, %s, %s, %s, %s, %s, NOW(), NOW())
    ON DUPLICATE KEY UPDATE mined = VALUES(mined), blockid = VALUES(blockid), updated_at = NOW();
    """

# Endorsements needed for citizenship: 10% of citizens, at most 5, at least 2.
MIN_ENDORSEMENTS = 2
MAX_ENDORSEMENTS = 5


def insert_endorsement(cur, db, addr, userid, tag, message, embedded_link, txid, height, blockdate):
    cur.execute(FEED_UPSERT, (addr, userid, tag, message, embedded_link, txid, height, blockdate))
    logger.info(f"Successfully logged endorsement for txid: {txid}")


def endorsements_required(cur):
    """max(min(floor(10% of citizens), 5), 2)."""
    cur.execute("SELECT COUNT(*) AS total_citizens FROM profile WHERE citizen = 1")
    result = cur.fetchone()
    total_citizens = int(result['total_citizens']) if result and result['total_citizens'] else 0
    return max(min(total_citizens // 10, MAX_ENDORSEMENTS), MIN_ENDORSEMENTS)


def is_citizen_user(cur, userid, at_block=None):
    """
    Whether a user is a citizen: has a citizenship (CT) record from the chain,
    or the citizen flag on their profile. With at_block, a user whose first CT
    record is from a later block was not a citizen yet at that block.
    """
    if userid is None:
        return False
    cur.execute("SELECT MIN(blockid) AS first_block, COUNT(*) AS n FROM feed WHERE tag = 'CT' AND userid = %s AND mined IS NOT NULL", (userid,))
    row = cur.fetchone()
    if row and row['n']:
        return at_block is None or row['first_block'] is None or row['first_block'] <= at_block
    cur.execute("SELECT citizen FROM profile WHERE userid = %s", (userid,))
    row = cur.fetchone()
    return bool(row and row['citizen'] == 1)


def user_addresses(cur, userid):
    """The addresses that act for a user now: known to the registry, resolving to that user, not retired."""
    addresses = []
    for query in (
        "SELECT public_addr AS address FROM civic_wallet WHERE user_id = %s",
        "SELECT public_address AS address FROM citizen WHERE userid = %s",
        "SELECT public_addr AS address FROM hd_wallet WHERE user_id = %s",
    ):
        cur.execute(query, (userid,))
        for row in cur.fetchall():
            if row['address'] and row['address'] not in addresses:
                addresses.append(row['address'])
    return [address for address in addresses if get_user_by_address(cur, address) == userid]


def counted_endorsers(cur, target_userid):
    """
    The distinct users whose endorsements of target_userid count. An
    endorsement counts when the tracker recorded it from the chain, it names
    an address that acts for the target now (so not a retired one), it was
    signed from the endorser's current civic address (not a web wallet or an
    older address, and not a retired one), by someone other than the target,
    who was a citizen at the block it was mined in.
    """
    targets = user_addresses(cur, target_userid)
    if not targets:
        return set()
    placeholders = ', '.join(['%s'] * len(targets))
    cur.execute(
        "SELECT userid, address, blockid FROM feed WHERE tag = 'ED' AND mined IS NOT NULL AND blockid IS NOT NULL "
        f"AND message IN ({placeholders}) ORDER BY blockid, id",
        tuple(targets),
    )
    endorsers = set()
    for row in list(cur.fetchall()):
        endorser = row['userid']
        if endorser is None or endorser == target_userid or endorser in endorsers:
            continue
        if is_retired_address(cur, row['address']) or not is_civic_address_of(cur, endorser, row['address']):
            continue
        if not is_citizen_user(cur, endorser, row['blockid']):
            continue
        endorsers.add(endorser)
    return endorsers


def endorsement_target(cur, endorser_userid, endorser_address, endorsed_address, height):
    """(target user id, None) for an endorsement that counts, or (None, reason) for one that does not."""
    if not is_civic_address_of(cur, endorser_userid, endorser_address):
        return None, f"it was signed by {endorser_address}, not the endorser's current civic address"
    if not is_citizen_user(cur, endorser_userid, height):
        return None, "the endorser is not a citizen"
    if is_retired_address(cur, endorsed_address):
        return None, f"the endorsed address {endorsed_address} is retired"
    target_userid = get_user_by_address(cur, endorsed_address)
    if target_userid is None:
        return None, f"no account uses the endorsed address {endorsed_address}"
    if target_userid == endorser_userid:
        return None, "an account cannot endorse itself"
    return target_userid, None


def grant_citizenship(cur, db, userid, endorsed_address, txid, height, blockdate, embedded_link):
    """Records citizenship (CT) for a user, sets their profile, and counts them in the population."""
    cur.execute(FEED_UPSERT, (endorsed_address, userid, 'CT', "Citizenship confirmed via blockchain endorsement.", embedded_link, txid, height, blockdate))
    cur.execute("UPDATE profile SET general_public = 1, citizen = 1, has_application = 0 WHERE userid = %s", (userid,))
    logger.info(f"Citizenship granted to user {userid} by txid: {txid}")
    update_population_count(cur, db, height, 'CT')


def has_application_on_chain(cur, userid):
    """Whether the tracker has recorded an application (GP) of the user from the chain."""
    cur.execute("SELECT 1 FROM feed WHERE tag = 'GP' AND userid = %s AND blockid IS NOT NULL LIMIT 1", (userid,))
    return cur.fetchone() is not None


def evaluate_citizenship(cur, db, target_userid, endorsed_address, txid, height, blockdate, embedded_link):
    """
    Recounts the target's endorsements and grants citizenship once, when the
    count first reaches the threshold and the target's application is on the
    chain (it is evaluated again when the application is recorded). A citizen
    is never granted it again.
    """
    endorsers = counted_endorsers(cur, target_userid)
    required = endorsements_required(cur)
    cur.execute("UPDATE profile SET endorse_cnt = %s WHERE userid = %s", (len(endorsers), target_userid))
    logger.info(f"User {target_userid} has {len(endorsers)} counted endorsement(s), {required} required")
    if is_citizen_user(cur, target_userid):
        logger.info(f"User {target_userid} is already a citizen; citizenship is not granted again")
        return
    if len(endorsers) < required:
        return
    if not has_application_on_chain(cur, target_userid):
        logger.warning(f"User {target_userid} has enough endorsements, but no application on the chain: citizenship waits for one")
        return
    grant_citizenship(cur, db, target_userid, endorsed_address, txid, height, blockdate, embedded_link)


def process_endorsement(cur, db, addr, head, body, userid, txid, height, blockdate, block_hash):
    # Only an endorsement from the endorser's current civic address can count
    # (endorsement_target); one from any other address is not read at all.
    if not is_civic_address_of(cur, userid, addr):
        logger.warning(f"Endorsement {txid} by user {userid} not recorded: it was signed by {addr}, not the endorser's current civic address")
        return
    embedded_link = f"https://ipfs.marscoin.org/ipfs/{body}"
    ipfs_data = ipfs_document(body, sender=addr)

    # Check if IPFS data was successfully fetched
    if not ipfs_data or 'data' not in ipfs_data or 'message' not in ipfs_data['data']:
        logger.error(f"IPFS data not accessible for hash: {body}. Skipping potential endorsement as it might be missing or incomplete.")
        return

    message = ipfs_data.get('data', {}).get('message', 'Endorsement')

    # Assuming the address format is consistent and can be identified by a regular expression
    # This regex matches the Marscoin address format
    address_pattern = r'M\w{33}'
    addresses = re.findall(address_pattern, message)

    endorsed_address = None
    for address in addresses:
        if address != addr:  # Find the address in the message that's not the endorser's
            endorsed_address = address
            break

    if not endorsed_address:
        logger.error("Could not extract endorsed address from message.")
        return

    # Every endorsement on the chain is recorded, for the history. Whether it
    # counts towards citizenship is decided from the rules, not from the row.
    insert_endorsement(cur, db, addr, userid, head, endorsed_address, embedded_link, txid, height, blockdate)

    target_userid, reason = endorsement_target(cur, userid, addr, endorsed_address, height)
    if reason:
        logger.warning(f"Endorsement {txid} by user {userid} recorded but not counted: {reason}")
        return

    evaluate_citizenship(cur, db, target_userid, endorsed_address, txid, height, blockdate, embedded_link)


def update_population_count(cur, db, block, tag):
    """
    Updates the population count in the database based on the transaction tag.
    
    block: The block number in which the transaction was found.
    tag: The tag from the transaction that determines which counter to increment.
    """
    if tag == 'GP':
        update_query = "UPDATE population SET general_public_count = general_public_count + 1 WHERE block = %s"
    elif tag == 'CT':
        update_query = "UPDATE population SET citizen_count = citizen_count + 1 WHERE block = %s"
    else:
        return  # If the tag is neither GP nor CT, do nothing

    cur.execute(update_query, (block,))
    logger.info(f"Updated population count for block {block} with tag {tag}.")



def is_civic_address_of(cur, userid, address):
    """True when the address is the user's current civic address."""
    cur.execute("SELECT 1 FROM civic_wallet WHERE user_id = %s AND public_addr = %s LIMIT 1", (userid, address))
    return cur.fetchone() is not None


def application_used_by_another(cur, cid, addr):
    """
    The address that used the same application record (the same document,
    however its CID is written) on the chain before, if it is not addr.
    """
    key = cid_key(cid)
    cur.execute("SELECT address, embedded_link FROM feed WHERE tag = 'GP' AND address <> %s AND blockid IS NOT NULL", (addr,))
    for row in cur.fetchall():
        used = str(row['embedded_link'] or '').rstrip('/').split('/')[-1]
        if used == cid or (key is not None and cid_key(used) == key):
            return row['address']
    return None


def cache_general_applications(cur, db, addr, head, body, userid, txid, height, blockdate):
    """
    Cache general public applications

    An application counts only when signed by the account's current civic
    address. One signed by any other address of the account (an old web
    wallet, say, whose key may be known to others) is skipped entirely.

    It is recorded, and the account made a member of the general public,
    only once its document has been read: a document that cannot be read
    now waits in chain_record_queue (IpfsUnavailable), and one that is not
    an application is dropped.
    """
    if not is_civic_address_of(cur, userid, addr):
        logger.warning(f"Application {txid} of user {userid} skipped: signed by {addr}, which is not the account's current civic address")
        return
    # The document is read before anything is written, so that a record
    # waiting for IPFS leaves nothing behind.
    edata = ipfs_document(body, sender=addr)
    if not isinstance(edata, dict):
        logger.warning(f"Application {txid} of user {userid} dropped: its record on IPFS is not an application")
        return
    fields, named, reason = parse_application(edata)
    if reason:
        logger.warning(f"Application {txid} of user {userid} dropped: {reason}")
        return
    embedded_link = "https://ipfs.marscoin.org/ipfs/" + body
    # An application's record holds no signature binding it to its address
    # yet (docs/TRACKER.md), so anyone can publish someone else's. A copy is
    # recognised by the address the record names, or failing that by its CID
    # having been used by another address first.
    if named is not None and named != addr:
        logger.warning(f"Application {txid} of user {userid} dropped: its record names {named or 'no address'}, not its sender {addr}")
        return
    used = application_used_by_another(cur, body, addr)
    if used:
        logger.warning(f"Application {txid} of user {userid} dropped: its record {body} was used by {used} first")
        return
    message = "General Application"
    insert_query = """
    INSERT INTO feed (`address`, `userid`, `tag`, `message`, `embedded_link`, `txid`, `blockid`, `mined`, `updated_at`, `created_at`) 
    VALUES (%s, %s, %s, %s, %s, %s, %s, %s, NOW(), NOW())
    ON DUPLICATE KEY UPDATE mined = VALUES(mined), blockid = VALUES(blockid), updated_at = NOW();
    """
    # Processing a block again (by hand) must not count the member twice.
    cur.execute("SELECT 1 FROM feed WHERE address = %s AND tag = %s AND txid = %s LIMIT 1", (addr, head, txid))
    seen_before = cur.fetchone() is not None
    cur.execute(insert_query, (addr, userid, head, message, embedded_link, txid, height, blockdate))
    logger.info("Successfully cached application for user: %s", userid)
    update_or_insert_applicant(cur, db, addr, fields, userid)
    if not seen_before:
        update_population_count(cur, db, height, head)
    mark_application_processed(cur, db, userid)
    # Endorsements that came before the application count now.
    evaluate_citizenship(cur, db, userid, addr, txid, height, blockdate, embedded_link)


def cache_logbook_entry(cur, db, addr, head, body, userid, txid, height, blockdate):
    """
    Cache LogBook entries in the database, updating both feed and publications tables.
    Only an entry sent from the account's current civic address is recorded.
    """
    if not is_civic_address_of(cur, userid, addr):
        logger.warning(f"Logbook entry {txid} of user {userid} skipped: signed by {addr}, which is not the account's current civic address")
        return
    embedded_link = f'https://ipfs.marscoin.org/ipfs/{body}'

    # Insert or update the feed table
    insert_feed_query = """
    INSERT INTO feed (address, userid, tag, message, embedded_link, txid, blockid, mined, updated_at, created_at) 
    VALUES (%s, %s, %s, %s, %s, %s, %s, %s, NOW(), NOW())
    ON DUPLICATE KEY UPDATE mined = VALUES(mined), blockid = VALUES(blockid), updated_at = NOW();
    """
    cur.execute(insert_feed_query, (addr, userid, head, "", embedded_link, txid, height, blockdate))
    logger.info(f"Successfully cached LogBook entry for txid: {txid}")

    # Stamp the author's own publication with this IPFS hash, once: another
    # member's entry naming the same document stamps nothing, and a later
    # entry does not move the first notarization.
    update_publications_query = """
    UPDATE publications
    SET notarized_at = %s, blockid = %s, updated_at = NOW()
    WHERE ipfs_hash = %s AND userid = %s AND notarized_at IS NULL;
    """
    cur.execute(update_publications_query, (blockdate, height, body, userid))
    if cur.rowcount > 0:  # Check if any row was updated
        logger.info(f"Successfully updated publications entry for IPFS hash: {body}")
    else:
        logger.info(f"No publications entry found to update for IPFS hash: {body}")



# Governance tiers. Keep in step with app/Includes/GovernanceTiers.php, the
# source of truth: (voting sols, timelock sols, sunset sols).
SCREENING_SOLS = 3
TIER_SOLS = {
    'signal': (7, 0, 0),
    'operational': (14, 3, 668),
    'legislative': (30, 7, 2672),
    'constitutional': (60, 30, 0),
}
CATEGORY_TIERS = {'poll': 'signal', 'regulation': 'operational', 'statute': 'legislative', 'law': 'legislative', 'amendment': 'constitutional'}
# (quorum percent, threshold percent), as in app/Includes/GovernanceTiers.php.
TIER_RULES = {
    'signal': (10, 51),
    'operational': (25, 60),
    'legislative': (40, 66),
    'constitutional': (50, 75),
}


def proposal_tier(category):
    category = str(category or '').lower()
    return category if category in TIER_SOLS else CATEGORY_TIERS.get(category, 'signal')


def proposal_lifecycle(tier, mined):
    """Lifecycle timestamps in UTC (as the website stores them) for a proposal
    mined at `mined`, a local-time datetime as used throughout this script."""
    voting, timelock, sunset = TIER_SOLS[tier]
    start = datetime.fromtimestamp(mined.timestamp(), tz=timezone.utc).replace(tzinfo=None)
    screening_ends = start + timedelta(days=SCREENING_SOLS)
    voting_ends = screening_ends + timedelta(days=voting)
    timelock_ends = voting_ends + timedelta(days=timelock) if timelock else None
    sunset_at = (timelock_ends or voting_ends) + timedelta(days=sunset) if sunset else None
    return {'screening_ends_at': screening_ends, 'voting_ends_at': voting_ends, 'timelock_ends_at': timelock_ends, 'sunset_at': sunset_at}


# Proposal text is stored as plain Markdown without HTML, whatever the record
# on IPFS holds. The same rules as App\Includes\PlainText on the website.
PROPOSAL_TITLE_MAX = 500
PROPOSAL_DESCRIPTION_MAX = 50000
AUTOLINK = re.compile(r'<((?:https?|ipfs)://[^<>\s]+)>', re.IGNORECASE)
HTML_TAG = re.compile(r'<(?=[A-Za-z/!?])[^<>]*>')
TAG_OPENER = re.compile(r'<(?=[A-Za-z/!?])')
UNSAFE_LINK = re.compile(r'(\]\(\s*<?\s*|^[ \t]{0,3}\[[^\]\n]*\]:[ \t]*<?[ \t]*)(?:javascript|vbscript|data)[ \t]*:', re.IGNORECASE | re.MULTILINE)
CONTROL_CHARACTERS = re.compile(r'[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]')


def plain_text(value, limit):
    """
    The text with HTML removed, at most `limit` characters. Tags are dropped
    (the text between them stays), a '<' that could still open a tag is
    followed by a space so that no browser reads it as one, and Markdown links to
    javascript:, vbscript: or data: lead nowhere. Anything but a string is
    empty.
    """
    if not isinstance(value, str):
        return ''
    text = CONTROL_CHARACTERS.sub('', value.replace('\r\n', '\n').replace('\r', '\n'))
    text = AUTOLINK.sub(r'\1', text)
    # Removing a tag can join the text around it into a new one; a few passes
    # catch that. Whatever is left after them is disarmed by TAG_OPENER.
    for _ in range(5):
        stripped = HTML_TAG.sub('', text)
        if stripped == text:
            break
        text = stripped
    text = TAG_OPENER.sub('< ', text)
    text = UNSAFE_LINK.sub(lambda match: match.group(1) + '#', text)
    return text.strip()[:limit]


def proposal_title(proposal_data):
    return plain_text(proposal_data.get('title'), PROPOSAL_TITLE_MAX)


def proposal_description(proposal_data):
    return plain_text(proposal_data.get('description'), PROPOSAL_DESCRIPTION_MAX)


def basic_plane(text):
    """
    The text with characters beyond the Basic Multilingual Plane (emoji, say)
    replaced by U+FFFD: the proposals table is utf8mb3, which cannot store
    them, and under strict SQL the whole row would be refused.
    """
    return ''.join(char if ord(char) <= 0xFFFF else '\ufffd' for char in text)


def whole_number(value, lowest, highest, default):
    """An integer field from IPFS within [lowest, highest], or the default for anything else."""
    if type(value) is int and lowest <= value <= highest:
        return value
    return default


def proposal_fields(proposal_data):
    """
    (the columns of a proposal, None) from its record on IPFS, or (None,
    reason) when it is not a proposal. The website's rules apply: a title is
    required, the tier follows the category, and quorum, threshold, voting
    sols and sunset sols default to the tier's (they are shown, not used for
    the result, which always applies the tier's rules).
    """
    if not isinstance(proposal_data, dict):
        return None, "its data is not an object"
    title = basic_plane(proposal_title(proposal_data))
    if not title:
        return None, "it has no title"
    category = basic_plane(plain_text(proposal_data.get('category'), 50))
    tier = proposal_tier(category)
    quorum, threshold = TIER_RULES[tier]
    voting, _, sunset = TIER_SOLS[tier]
    return {
        'title': title,
        'description': basic_plane(proposal_description(proposal_data)),
        'category': category,
        'tier': tier,
        'participation': whole_number(proposal_data.get('participation'), 0, 100, quorum),
        'threshold': whole_number(proposal_data.get('threshold'), 0, 100, threshold),
        'duration': whole_number(proposal_data.get('duration'), 0, 100000, voting),
        'expiration': whole_number(proposal_data.get('expiration'), 0, 100000, sunset),
    }, None


def confirm_precreated_proposal(cur, existing, fields, addr, txid, blockdate):
    """
    Confirms a proposal the website recorded before its block was mined. Its
    title, description and category are taken from the record on IPFS that the
    transaction names, as for a proposal first seen on the chain; the browser's
    copy is only a preview. When that changes the tier, the lifecycle is
    counted from the block.
    """
    title, description, category, tier = fields['title'], fields['description'], fields['category'], fields['tier']
    if (existing['title'], existing['description'], existing['category']) != (title, description, category):
        logger.warning(f"Proposal {existing['id']}: the website's copy differed from the record on IPFS; the record is used")
    cur.execute("UPDATE proposals SET mined = %s, txid = %s, public_address = %s, title = %s, description = %s, category = %s "
                "WHERE id = %s AND mined IS NULL",
                (blockdate, txid, addr, title, description, category, existing['id']))
    if existing['tier'] != tier:
        lifecycle = proposal_lifecycle(tier, blockdate)
        logger.warning(f"Proposal {existing['id']}: tier {existing['tier']} recorded by the website, {tier} on IPFS; lifecycle counted from the block")
        cur.execute("UPDATE proposals SET tier = %s, screening_ends_at = %s, voting_ends_at = %s, timelock_ends_at = %s, sunset_at = %s WHERE id = %s",
                    (tier, lifecycle['screening_ends_at'], lifecycle['voting_ends_at'], lifecycle['timelock_ends_at'], lifecycle['sunset_at'], existing['id']))


def cache_voting_proposal(cur, db, addr, head, body, userid, txid, height, blockdate):
    """
    Cache voting proposal in the database and insert corresponding details into the proposals table.

    A proposal counts only when a citizen sent it from their current civic
    address, as the website requires (ApiController::cacheproposal). Its
    title and description are stored without HTML.
    """
    if not is_civic_address_of(cur, userid, addr):
        logger.warning(f"Proposal {txid} of user {userid} skipped: signed by {addr}, which is not the account's current civic address")
        return
    if not is_citizen_user(cur, userid, height):
        logger.warning(f"Proposal {txid} of user {userid} skipped: the author was not a citizen at block {height}")
        return
    embedded_link = f'https://ipfs.marscoin.org/ipfs/{body}'
    ipfs_data = ipfs_document(body, sender=addr)
    if not ipfs_data or 'data' not in ipfs_data:
        logger.error(f"IPFS data not accessible for hash: {body}. Skipping caching voting proposal.")
        return
    fields, reason = proposal_fields(ipfs_data['data'])
    if reason:
        logger.warning(f"Proposal {txid} of user {userid} dropped: {reason}")
        return

    named = ipfs_data['data'].get('address')
    if named is not None and named != addr:
        logger.warning(f"Proposal {txid} of user {userid} dropped: its record names {named or 'no address'}, not its sender {addr}")
        return

    # The website records a proposal as soon as it is published. When this
    # tracker later sees the same transaction mined, it confirms that row
    # instead of creating a second proposal (and a second forum thread).
    # Only the author's own record is confirmed, and the chain decides its
    # transaction, address and the feed entry. The first record mined wins;
    # a row another account recorded on the website for a transaction that
    # is not mined (it may never be) does not stand in the author's way.
    cur.execute("SELECT id, user_id, ipfs_hash, title, description, category, tier, mined FROM proposals "
                "WHERE txid = %s OR ipfs_hash = %s ORDER BY (mined IS NULL), id", (txid, embedded_link))
    rows = list(cur.fetchall())
    this_record = lambda row: str(row['ipfs_hash'] or '').rstrip('/').split('/')[-1] == body
    mined_rows = [row for row in rows if row['mined'] is not None]
    if mined_rows:
        first = mined_rows[0]
        if first['user_id'] != userid or not this_record(first):
            logger.warning(f"Proposal {txid} of user {userid} not recorded: proposal {first['id']} with this record was mined "
                           f"for user {first['user_id']} first")
        return
    own = [row for row in rows if row['user_id'] == userid and this_record(row)]
    if own:
        confirm_precreated_proposal(cur, own[0], fields, addr, txid, blockdate)
        cur.execute(FEED_UPSERT, (addr, userid, head, fields['title'], embedded_link, txid, height, blockdate))
        logger.info(f"Proposal {own[0]['id']} confirmed on chain by txid: {txid}")
        return
    if rows:
        logger.warning(f"Proposal {txid} of user {userid}: the website's unconfirmed record(s) "
                       f"{', '.join(str(row['id']) for row in rows)} of another account are left as they are")

    author_name = basic_plane(get_author_name_by_user_id(cur, userid) or '')[:50]  # proposals.author is 50 characters
    if not author_name:
        logger.error(f"Author name not found for user ID {userid}.")
        return

    # The feed entry, the forum thread and the proposal are written together
    # or not at all: the record's savepoint (process_transaction) undoes the
    # others when one fails.
    cur.execute(FEED_UPSERT, (addr, userid, head, fields['title'], embedded_link, txid, height, blockdate))
    cur.execute(
        "INSERT INTO forum_threads (category_id, author_id, title, proposal_id, created_at, updated_at) VALUES (2, %s, %s, NULL, NOW(), NOW())",
        (userid, fields['title'][:255]),
    )
    forum_thread_id = cur.lastrowid

    # A proposal first seen on the chain (published from the mobile
    # app, say) gets the same lifecycle the website would give it,
    # counted from the block that carried it.
    tier = fields['tier']
    lifecycle = proposal_lifecycle(tier, blockdate)
    insert_proposal_query = """
    INSERT INTO proposals (user_id, title, description, category, participation, duration, threshold, expiration, txid, public_address, ipfs_hash, created_at, updated_at, mined, author, discussion, tier, status, active, screening_ends_at, voting_ends_at, timelock_ends_at, sunset_at) 
    VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, NOW(), NOW(), %s, %s, NULL, %s, 'screening', 1, %s, %s, %s, %s);
    """
    cur.execute(insert_proposal_query, (
        userid,
        fields['title'],
        fields['description'],
        fields['category'],
        fields['participation'],
        fields['duration'],
        fields['threshold'],
        fields['expiration'],
        txid,
        addr,
        embedded_link,
        blockdate,
        author_name,
        tier,
        lifecycle['screening_ends_at'],
        lifecycle['voting_ends_at'],
        lifecycle['timelock_ends_at'],
        lifecycle['sunset_at'],
    ))
    proposal_id = cur.lastrowid
    cur.execute("UPDATE forum_threads SET proposal_id = %s WHERE id = %s", (proposal_id, forum_thread_id))
    cur.execute("UPDATE proposals SET discussion = %s WHERE id = %s", (forum_thread_id, proposal_id))
    logger.info(f"Successfully processed voting proposal and associated forum thread for txid: {txid}")


# Citizen-approved civic identity moves
# (MarsWallet docs/CIVIC_MOVE_SPEC.md)
##################
#
# MV_<cid>   a request, sent from the NEW address. The CID names a JSON record
#            signed by both the old and the new address.
# MA_<txid>  an approval, MX_<txid> an objection, sent from a citizen's civic
#            address. <txid> is the MV_ transaction.
#
# A request applies once the challenge window has passed, enough citizens
# approved (the endorsement threshold) and approvals outnumber objections.
# civic_move_requests and civic_move_votes are written only here.

MOVE_WINDOW_BLOCKS = 720  # W: about one sol
MOVE_EXPIRY_BLOCKS = 30 * 720  # unapplied requests expire after 30 sols
MOVE_NOTE_MAX = 200
OPEN_MOVE_STATUSES = ('pending', 'contested')
TXID_PATTERN = re.compile(r'^[0-9a-f]{64}$')
SANCTUM_USER_TYPE = 'App\\Models\\User'


def civic_move_message(old, new, t):
    """The exact words both addresses sign (the app's civicMoveMessage)."""
    return f"Martian Republic civic move: {old} -> {new} at {t}"


def utc_naive(moment):
    """A block time of this script (local time) as naive UTC, as the website stores times."""
    return datetime.fromtimestamp(moment.timestamp(), tz=timezone.utc).replace(tzinfo=None)


def parse_move_request(document):
    """
    (request, None) for a pinned move request of the right shape, or (None, reason).

    The app pins {"data": <request>, "meta": {...}} through /api/pinjson; a
    bare request is read the same way.
    """
    if not isinstance(document, dict):
        return None, "the record on IPFS is not a JSON object"
    data = document['data'] if isinstance(document.get('data'), dict) else document
    if data.get('type') != 'civic-move' or type(data.get('version')) is not int or data.get('version') != 1:
        return None, "the record is not a civic move, version 1"
    old, new, t = data.get('old'), data.get('new'), data.get('t')
    sig_old, sig_new = data.get('sig_old'), data.get('sig_new')
    if not isinstance(old, str) or not isinstance(new, str) or type(t) is not int or t <= 0:
        return None, "the record lacks its addresses or time"
    for signature in (sig_old, sig_new):
        if not isinstance(signature, str) or not signature or len(signature) > message_signature.MAX_SIGNATURE_LENGTH:
            return None, "the record lacks its signatures"
    note = data.get('note')
    if note is not None and (not isinstance(note, str) or len(note) > MOVE_NOTE_MAX):
        return None, f"the note is not text of at most {MOVE_NOTE_MAX} characters"
    return {'old': old, 'new': new, 't': t, 'sig_old': sig_old, 'sig_new': sig_new, 'note': (note or '').strip()}, None


def address_owners(cur, address):
    """Every account the registry knows the address for."""
    owners = set()
    for query in (
        "SELECT user_id AS owner FROM civic_wallet WHERE public_addr = %s",
        "SELECT userid AS owner FROM citizen WHERE public_address = %s",
        "SELECT user_id AS owner FROM hd_wallet WHERE public_addr = %s",
    ):
        cur.execute(query, (address,))
        owners.update(row['owner'] for row in cur.fetchall() if row['owner'] is not None)
    return owners


def move_destination_problem(cur, new, subject):
    """Why `new` cannot become the civic address of `subject`, or None."""
    if not message_signature.is_marscoin_address(new):
        return f"the new address {new} is not a valid Marscoin address"
    if is_retired_address(cur, new):
        return f"the new address {new} is retired"
    # Old web wallets: their encrypted seeds were kept on the server, so their
    # keys must be treated as exposed (as CivicMoveService does).
    cur.execute("SELECT 1 FROM hd_wallet WHERE public_addr = %s LIMIT 1", (new,))
    if cur.fetchone():
        return f"the new address {new} is a web wallet address"
    if address_owners(cur, new) - {subject}:
        return f"the new address {new} belongs to another account"
    return None


def could_be_move_destination(cur, address):
    """
    Whether a move request sent from this address could be valid, judged
    before its record is read: the address could be the `new` of a move (see
    move_destination_problem), or it already is the civic address of an
    account moved in the database first (the idempotent case).
    """
    if not message_signature.is_marscoin_address(address) or is_retired_address(cur, address):
        return False
    cur.execute("SELECT 1 FROM hd_wallet WHERE public_addr = %s LIMIT 1", (address,))
    if cur.fetchone():
        return False
    owners = address_owners(cur, address)
    if not owners:
        return True
    cur.execute(
        "SELECT 1 FROM civic_wallet_migrations WHERE new_address = %s AND status = 'confirmed' AND migration_txid IS NULL LIMIT 1",
        (address,),
    )
    return len(owners) == 1 and cur.fetchone() is not None


def retired_for_someone_else(cur, address, subject):
    """True when the address was retired, or moved away from, as the address of an account other than subject."""
    for query in (
        "SELECT user_id FROM retired_addresses WHERE address = %s",
        "SELECT user_id FROM civic_moves WHERE old_address = %s AND status = 'confirmed'",
        "SELECT user_id FROM civic_wallet_migrations WHERE old_address = %s AND status = 'confirmed'",
    ):
        cur.execute(query, (address,))
        if any(row['user_id'] is not None and row['user_id'] != subject for row in cur.fetchall()):
            return True
    return False


def unattached_migration(cur, subject, old, new):
    """
    The id of a confirmed civic_wallet_migrations row old -> new of the
    subject that no transaction confirms yet: a move made in the database
    first (the owner's move of 2026-11-30). None otherwise.
    """
    cur.execute(
        "SELECT id FROM civic_wallet_migrations WHERE user_id = %s AND old_address = %s AND new_address = %s "
        "AND status = 'confirmed' AND migration_txid IS NULL ORDER BY id LIMIT 1",
        (subject, old, new),
    )
    row = cur.fetchone()
    return row['id'] if row else None


def move_subject(cur, old, new):
    """
    The account a request moves: the one whose current civic address is
    `old`, or (the idempotent case) the one already moved from old to new in
    the database first. None when there is no such account.
    """
    cur.execute("SELECT user_id FROM civic_wallet WHERE public_addr = %s LIMIT 1", (old,))
    row = cur.fetchone()
    if row and row['user_id'] is not None:
        return row['user_id']
    cur.execute("SELECT user_id FROM civic_wallet WHERE public_addr = %s LIMIT 1", (new,))
    row = cur.fetchone()
    if row and row['user_id'] is not None and unattached_migration(cur, row['user_id'], old, new) is not None:
        return row['user_id']
    return None


def examine_move_request(cur, cid, transaction):
    """
    (request with its subject, None) for an MV_ record that opens a request,
    or (None, reason) for one that is logged and ignored.

    A retired old address. Retiring an address (civic:retire, after a theft)
    leaves its account unable to act until it moves to a new wallet, so a
    retired `old` must still be able to move. That is safe because the
    retired key does not act here: the transaction is sent and paid for by
    the new address, the new key signs too, and nothing happens until
    citizens approve. Whoever else holds the old key can at most open a
    rival request, which makes both contested. The exception is narrow:
    `old` must still be the subject's current civic address (or the
    idempotent case), and no retirement or earlier move may name it as
    another account's address.
    """
    if not CID_PATTERN.match(cid or '') or len(cid) > 100:
        return None, "its reference is not an IPFS CID"
    # Checked before the record is read: anyone can send MV_ records naming
    # any CID, from addresses no account knows, so reading them is limited.
    signers = record_author.signer_addresses(transaction, get_tx_details)
    if not any(could_be_move_destination(cur, signer) for signer in signers):
        return None, "it was not sent from an address that could become a civic address"
    document = ipfs_document(cid, move=True, sender=signers[0] if len(signers) == 1 else None)
    if document is None:
        return None, "the record on IPFS could not be read as JSON"
    request, reason = parse_move_request(document)
    if reason:
        return None, reason
    old, new = request['old'], request['new']
    if old == new:
        return None, "the old and the new address are the same"
    if not message_signature.is_marscoin_address(old):
        return None, f"the old address {old} is not a valid Marscoin address"
    if not message_signature.is_marscoin_address(new):
        return None, f"the new address {new} is not a valid Marscoin address"
    message = civic_move_message(old, new, request['t'])
    if not message_signature.verify_message(old, request['sig_old'], message):
        return None, f"the signature of the old address {old} does not verify"
    if not message_signature.verify_message(new, request['sig_new'], message):
        return None, f"the signature of the new address {new} does not verify"
    sender = record_author.record_author(transaction, get_tx_details, lambda address: address == new)
    if sender != new:
        return None, f"it was sent from {sender}, not from the new address {new}"
    subject = move_subject(cur, old, new)
    if subject is None:
        return None, f"{old} is not the current civic address of any account"
    problem = move_destination_problem(cur, new, subject)
    if problem:
        return None, problem
    if is_retired_address(cur, old):
        owner = find_user_by_address(cur, old)
        if (owner is not None and owner != subject) or retired_for_someone_else(cur, old, subject):
            return None, f"the old address {old} is retired as another account's address"
    request['subject'] = subject
    return request, None


def process_move_request(cur, db, cid, transaction, height, mined, opened_height=None):
    """
    Opens a move request from an MV_ record, if it satisfies every rule.

    Its challenge window starts at `opened_height`: the height being
    processed when the request is recorded. That is its own block, unless
    its record waited in the queue; then the window starts late too, so
    that citizens always have the whole window to see it and object.
    """
    opened_height = max(height, opened_height or height)
    txid = transaction['txid']
    cur.execute("SELECT 1 FROM civic_move_requests WHERE txid = %s LIMIT 1", (txid,))
    if cur.fetchone():
        return  # recorded before (a block being processed again)
    request, reason = examine_move_request(cur, cid, transaction)
    if reason:
        logger.warning(f"Move request {txid} ignored: {reason}")
        return
    subject, old, new = request['subject'], request['old'], request['new']

    cur.execute("SELECT id, txid, new_address FROM civic_move_requests WHERE user_id = %s AND status IN ('pending', 'contested')", (subject,))
    rivals = cur.fetchall()
    for rival in rivals:
        if rival['new_address'] == new:
            # The same move published again: the open request stands.
            logger.warning(f"Move request {txid} ignored: request {rival['txid']} for the same move of user {subject} is open")
            return
    status = 'contested' if rivals else 'pending'
    cur.execute(
        "INSERT INTO civic_move_requests (txid, cid, user_id, old_address, new_address, note, opened_height, opened_at, status, created_at, updated_at) "
        "VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, NOW(), NOW())",
        (txid, cid, subject, old, new, request['note'] or None, opened_height,
         utc_naive(mined) if opened_height == height else utc_now(), status),
    )
    for rival in rivals:
        cur.execute("UPDATE civic_move_requests SET status = 'contested', updated_at = NOW() WHERE id = %s", (rival['id'],))
    cur.execute(FEED_UPSERT, (new, subject, 'MV', f"Move requested: {old} -> {new}", f"https://ipfs.marscoin.org/ipfs/{cid}", txid, height, mined))
    if rivals:
        logger.warning(f"Move request {txid} for user {subject} contested with {', '.join(r['txid'] for r in rivals)}")
    logger.info(f"Move request {txid} opened for user {subject}: {old} -> {new} at block {opened_height}")


def move_vote_problem(cur, request, addr, height):
    """(voter user id, None) for an approval or objection that counts, or (None, reason)."""
    if request['status'] not in OPEN_MOVE_STATUSES:
        return None, f"the request is {request['status']}"
    voter = get_user_by_address(cur, addr)
    if voter is None:
        return None, f"{addr} is retired or belongs to no account"
    if not is_civic_address_of(cur, voter, addr):
        return None, f"{addr} is not the current civic address of user {voter}"
    if voter == request['user_id'] or addr in (request['old_address'], request['new_address']):
        return None, "a citizen cannot vote on their own move"
    if not is_citizen_user(cur, voter, height):
        return None, f"user {voter} is not a citizen"
    return voter, None


def process_move_vote(cur, db, addr, head, body, txid, height, blockdate):
    """Records an approval (MA_) or objection (MX_) of a move request. A citizen's latest record counts."""
    if not TXID_PATTERN.match(body or ''):
        logger.warning(f"Move vote {txid} ignored: {body!r} is not a transaction id")
        return
    cur.execute("SELECT id, user_id, old_address, new_address, status FROM civic_move_requests WHERE txid = %s LIMIT 1", (body,))
    request = cur.fetchone()
    if request is None:
        logger.warning(f"Move vote {txid} ignored: no move request {body}")
        return
    voter, reason = move_vote_problem(cur, request, addr, height)
    if reason:
        logger.warning(f"Move vote {txid} on {body} ignored: {reason}")
        return
    approve = 1 if head == 'MA' else 0
    cur.execute("SELECT id, txid, height FROM civic_move_votes WHERE request_id = %s AND voter_user_id = %s LIMIT 1", (request['id'], voter))
    existing = cur.fetchone()
    if existing is None:
        cur.execute(
            "INSERT INTO civic_move_votes (request_id, voter_user_id, voter_address, approve, txid, height, created_at, updated_at) "
            "VALUES (%s, %s, %s, %s, %s, %s, NOW(), NOW())",
            (request['id'], voter, addr, approve, txid, height),
        )
    elif existing['txid'] != txid and height >= existing['height']:
        cur.execute(
            "UPDATE civic_move_votes SET voter_address = %s, approve = %s, txid = %s, height = %s, updated_at = NOW() WHERE id = %s",
            (addr, approve, txid, height, existing['id']),
        )
    cur.execute(FEED_UPSERT, (addr, voter, head, body, None, txid, height, blockdate))
    logger.info(f"Move vote {txid}: user {voter} {'approves' if approve else 'objects to'} {body}")


def counted_move_votes(cur, request):
    """
    (approvals, objections) that count for a request now: each citizen once,
    from an address that still acts for them (not retired since), and never
    the subject.
    """
    cur.execute("SELECT voter_user_id, voter_address, approve FROM civic_move_votes WHERE request_id = %s", (request['id'],))
    approvals = objections = 0
    for row in list(cur.fetchall()):
        voter = row['voter_user_id']
        if voter == request['user_id'] or get_user_by_address(cur, row['voter_address']) != voter:
            continue
        if not is_citizen_user(cur, voter):
            continue
        if row['approve']:
            approvals += 1
        else:
            objections += 1
    return approvals, objections


def ready_move(requests, tallies, needed, height):
    """
    Of one account's open requests, the one to apply at this height, or None.
    It needs the window behind it, `needed` approvals and more approvals than
    objections. A contested one also needs more approvals than every open
    rival.
    """
    for request in requests:
        approvals, objections = tallies[request['id']]
        if height < request['opened_height'] + MOVE_WINDOW_BLOCKS or approvals < needed or approvals <= objections:
            continue
        rivals = [tallies[other['id']][0] for other in requests if other is not request]
        if any(approvals <= rival for rival in rivals):
            continue
        return request
    return None


def random_token(length=60):
    alphabet = string.ascii_letters + string.digits
    return ''.join(secrets.choice(alphabet) for _ in range(length))


def end_account_sessions(cur, userid):
    """Ends the account's app tokens and web sessions, including remember-me cookies (see EnforceSessionEpoch)."""
    cur.execute("DELETE FROM personal_access_tokens WHERE tokenable_type = %s AND tokenable_id = %s", (SANCTUM_USER_TYPE, userid))
    epoch = datetime.now(timezone.utc).replace(tzinfo=None, microsecond=0)
    cur.execute("UPDATE users SET session_epoch = %s, remember_token = %s WHERE id = %s", (epoch, random_token(), userid))


def reject_move(cur, request, reason):
    cur.execute("UPDATE civic_move_requests SET status = 'rejected', updated_at = NOW() WHERE id = %s", (request['id'],))
    logger.warning(f"Move request {request['txid']} of user {request['user_id']} rejected: {reason}")


def apply_move_request(cur, request, rivals, height, mined):
    """
    Carries out an approved request. The account must still be where the
    request found it; otherwise the request is rejected. Rival requests of
    the same account are rejected. Written with the block.
    """
    subject, old, new, txid = request['user_id'], request['old_address'], request['new_address'], request['txid']
    cur.execute("SELECT public_addr FROM civic_wallet WHERE user_id = %s LIMIT 1", (subject,))
    row = cur.fetchone()
    civic = row['public_addr'] if row else None
    migration = None
    if civic == new:
        migration = unattached_migration(cur, subject, old, new)
        if migration is None:
            reject_move(cur, request, f"the account already uses {new}, with no move from {old} to confirm")
            return False
    elif civic != old:
        reject_move(cur, request, f"{old} is no longer the account's civic address")
        return False
    problem = move_destination_problem(cur, new, subject)
    if problem is None and migration is None and retired_for_someone_else(cur, old, subject):
        problem = f"the old address {old} is retired as another account's address"
    if problem:
        reject_move(cur, request, problem)
        return False

    applied_at = utc_naive(mined)
    if migration is not None:
        # Moved in the database first: the chain record now confirms it.
        cur.execute("UPDATE civic_wallet_migrations SET migration_txid = %s, updated_at = NOW() WHERE id = %s AND migration_txid IS NULL", (txid, migration))
    else:
        cur.execute("UPDATE civic_wallet SET public_addr = %s, encrypted_seed = 'UNSET', updated_at = NOW() WHERE user_id = %s AND public_addr = %s", (new, subject, old))
        cur.execute("UPDATE citizen SET public_address = %s, updated_at = NOW() WHERE userid = %s", (new, subject))
        cur.execute(
            "INSERT IGNORE INTO retired_addresses (address, user_id, reason, retired_at, created_at, updated_at) VALUES (%s, %s, 'moved', %s, NOW(), NOW())",
            (old, subject, applied_at),
        )
        cur.execute(
            "INSERT INTO civic_wallet_migrations (user_id, old_address, new_address, migration_txid, status, confirmed_at, created_at, updated_at) "
            "VALUES (%s, %s, %s, %s, 'confirmed', %s, NOW(), NOW())",
            (subject, old, new, txid, applied_at),
        )
        cur.execute("UPDATE profile SET wallet_open = 0, civic_wallet_open = 0 WHERE userid = %s", (subject,))
        end_account_sessions(cur, subject)
    cur.execute(FEED_UPSERT, (old, subject, 'MV', f"Move applied: {old} -> {new}", f"https://ipfs.marscoin.org/ipfs/{request['cid']}", txid, height, mined))
    cur.execute(
        "UPDATE civic_move_requests SET status = 'applied', applied_height = %s, applied_at = %s, updated_at = NOW() WHERE id = %s",
        (height, applied_at, request['id']),
    )
    for rival in rivals:
        reject_move(cur, rival, f"request {txid} of the same account was applied")
    logger.info(f"Move request {txid} applied at block {height}: user {subject} {old} -> {new}")
    return True


def settle_move_requests(cur, db, height, mined):
    """At the end of each block: expire old requests and apply approved ones."""
    cur.execute("SELECT * FROM civic_move_requests WHERE status IN ('pending', 'contested') ORDER BY opened_height, id")
    open_requests = cur.fetchall()
    if not open_requests:
        return
    needed = endorsements_required(cur)
    by_account = {}
    for request in open_requests:
        by_account.setdefault(request['user_id'], []).append(request)
    # Written with the block: never half a move (process_block_transactions
    # undoes all of the settling if any of it fails).
    for subject, requests in by_account.items():
        live = []
        for request in requests:
            if height >= request['opened_height'] + MOVE_EXPIRY_BLOCKS:
                cur.execute("UPDATE civic_move_requests SET status = 'expired', updated_at = NOW() WHERE id = %s", (request['id'],))
                logger.info(f"Move request {request['txid']} of user {subject} expired at block {height}")
            else:
                live.append(request)
        tallies = {request['id']: counted_move_votes(cur, request) for request in live}
        winner = ready_move(live, tallies, needed, height)
        if winner is not None:
            apply_move_request(cur, winner, [request for request in live if request is not winner], height, mined)


def analyze_embedded_data(cur, db, data, addr, txid, height, blockdate, block_hash):
    if is_retired_address(cur, addr):
        logger.warning(f"Record {str(data)[:3]} in {txid} dropped: signed by retired address {addr}")
        return
    userid = find_user_by_address(cur, addr)
    if userid is None:
        logger.error("User ID not found for address: %s", addr)
        return
    else:
        logger.info("User: " + str(userid))

    logger.info(data)
    if "_" not in data:
        logger.info("Not a Republic record (no tag), ignoring...")
        return

    head, body = data.split("_", 1)  # Safely unpack data with a maxsplit=1

    # Mapping head codes to human-readable messages, assuming these messages are used for logging or similar
    head_messages = {
        "GP": "General Public Application",
        "CT": "Citizenship",
        "LB": "Logbook Entry",
        "ED": "Citizenship Endorsement",
        "PR": "Voting Proposal launched",
        "SP": "Signed Post",
        "MG": "Civic Wallet Migration",
        "MA": "Civic Move Approval",
        "MX": "Civic Move Objection",
    }

    logger.info(head_messages.get(head, "Unknown operation"))

    # Directly call cache_vote for relevant operations, avoids repetition and makes future modifications easier
    if head == "ED":
        process_endorsement(cur, db, addr, head, body, userid, txid, height, blockdate, block_hash)
    elif head == "SP":
        cache_signed_messages(cur, db, addr, head, body, userid, txid, height, blockdate)
    elif head == "GP":
        cache_general_applications(cur, db, addr, head, body, userid, txid, height, blockdate)
    elif head == "LB":
        cache_logbook_entry(cur, db, addr, head, body, userid, txid, height, blockdate)
    elif head == "PR":
        cache_voting_proposal(cur, db, addr, head, body, userid, txid, height, blockdate)
    elif head in ("MA", "MX"):
        process_move_vote(cur, db, addr, head, body, txid, height, blockdate)
    elif head == "MG":
        # Legacy MG_ wallet-migration tags are retired and superseded by
        # citizen-approved MV_ / MA_ / MX_ identity moves (WO-003).
        logger.info(f"Ignoring retired MG_ record in {txid[:8]} (superseded by MV_/MA_/MX_)")


def analyze_embedded_anonymous_data(cur, db, data, transaction, height, blockdate, block_hash, median_time=None):
    if "_" not in data:
        return
    head, body = data.split("_", 1)  # Safely unpack data with a maxsplit=1
    head_messages = {
        "PRY": "Vote Yes on Proposal",
        "PRN": "Vote No on Proposal",
        "PRA": "Vote Abstain on Proposal",
    }
    logger.info(head_messages.get(head, "Unknown operation"))
    if head in ["PRY", "PRN", "PRA"]:
        cache_vote(cur, db, head, body, transaction, height, blockdate, median_time)


################################################################################
#
#
#   MartianRepublic
#   autoprocess blockchain transactions
#   identify and db cache OP_RETURN codes
#   v.1.0 (05/04/2022)
#
#
#
################################################################################


# Database errors that abandon the whole block (it is processed again from
# the start): the connection failed (client errors 2000-2999, InterfaceError),
# a lock wait or deadlock (InnoDB may have rolled the transaction back), a
# statement was cut off, or the schema is not what the tracker expects (a
# migration not run yet). Any other database error is about the data of one
# record (a value the table refuses, or one pymysql cannot send): that record
# is skipped, like any other record that cannot be processed. A record must
# never be able to stop the tracker.
BLOCK_DATABASE_ERRORS = {1044, 1045, 1049, 1054, 1142, 1143, 1146, 1205, 1213, 1290, 1317, 1792, 3024}


def is_block_error(error):
    """Whether an error abandons the whole block rather than one record."""
    if isinstance(error, (ChainReadError, MySQLdb.InterfaceError)):
        return True
    if isinstance(error, MySQLdb.MySQLError):
        code = error.args[0] if error.args and isinstance(error.args[0], int) else None
        return code is not None and (2000 <= code < 3000 or code in BLOCK_DATABASE_ERRORS)
    return False


def process_block_transactions(db, cur, block_hash, height, mined, median_time=None):
    """
    Processes a block's records, writing nothing durable: the caller commits
    them together with the block's feed_log row (record_block_processed), or
    rolls all of them back. Each record has a savepoint, so one that cannot
    be processed is undone on its own and the others stand.

    Every transaction is read from the node before any record is processed,
    and any failed lookup raises ChainReadError. The IPFS documents the
    records name are read next, before anything is written, so that the
    block's transaction never waits on IPFS while holding locks. Those reads
    are limited (IPFS_FETCHES_PER_BLOCK, IPFS_SECONDS_PER_BLOCK); records
    over that budget wait in chain_record_queue.
    """
    global _block_documents
    transactions = [get_tx_details(tx) for tx in get_txs(block_hash)]
    _block_documents = {}
    try:
        with fetch_budget(IPFS_FETCHES_PER_BLOCK, IPFS_SECONDS_PER_BLOCK, IPFS_MOVE_FETCHES_PER_BLOCK,
                          IPFS_FETCHES_PER_SENDER, IPFS_SECONDS_PER_SENDER):
            prefetch_documents(cur, transactions)
            for transaction in transactions:
                process_transaction(cur, db, transaction, height, mined, block_hash, median_time=median_time)
    finally:
        _block_documents = None
    cur.execute("SAVEPOINT tracker_settle")
    try:
        settle_move_requests(cur, db, height, mined)
    except Exception as e:
        if is_block_error(e):
            raise
        cur.execute("ROLLBACK TO SAVEPOINT tracker_settle")
        logger.error(f"Settling civic move requests at block {height} failed: {e}")


DOCUMENT_RECORDS = ('ED_', 'SP_', 'GP_', 'PR_')


def prefetch_documents(cur, transactions):
    """
    Reads the IPFS documents of a block's records before anything of the
    block is written, as far as the budget allows, for the records that will
    read one: from an account's current civic address (and MV_ from an
    address that could become one). A document that cannot be read is read
    again, or queued, when its record is processed.
    """
    for transaction in transactions:
        if transaction['vin'] and transaction['vin'][0].get('coinbase') is not None:
            continue
        plain, _ = transaction_record(transaction)
        if not plain or not CID_PATTERN.match(plain[3:]) or len(plain) > 103:
            continue
        try:
            signers = signers_of(transaction)
            if len(signers) != 1:
                continue  # dropped when processed (process_record)
            if plain.startswith('MV_'):
                if could_be_move_destination(cur, signers[0]):
                    ipfs_document(plain[3:], move=True, sender=signers[0])
            elif plain.startswith(DOCUMENT_RECORDS):
                userid = get_user_by_address(cur, signers[0])
                if userid is not None and is_civic_address_of(cur, userid, signers[0]):
                    ipfs_document(plain[3:], sender=signers[0])
        except IpfsUnavailable:
            continue
        except Exception as e:
            if is_block_error(e):
                raise
            continue  # the record fails again, on its own, when it is processed


def transaction_record(transaction):
    """(the readable OP_RETURN text or None, the largest non-data output's address or None)."""
    max_value = 0
    owner_address = None
    plain = None
    for vo in transaction['vout']:
        script = vo['scriptPubKey']
        if "OP_RETURN" in script['asm']:
            # Other applications also write data outputs; anything that is
            # not readable text is simply not a Republic record.
            try:
                data = script['asm'].split(" ")[1]
                plain = bytearray.fromhex(data).decode()
            except (IndexError, ValueError):
                plain = None
        elif vo['value'] > max_value:
            # Marscoin v28+ uses 'address' (singular), older versions use 'addresses' (plural)
            max_value = vo['value']
            addresses = script.get('addresses', [])
            owner_address = addresses[0] if addresses else script.get('address', None)
    return plain, owner_address


def process_transaction(cur, db, transaction, height, mined, block_hash, queued=False, median_time=None, processing_height=None):
    """
    Process a single transaction, checking for OP_RETURN and other criteria.

    A record whose IPFS document cannot be read now, or not within the
    block's budget, waits in chain_record_queue, unless it comes from that
    queue (`queued`): then the exception reaches drain_record_queue.
    """
    vins = transaction['vin']
    if vins[0].get('coinbase') is not None:
        return
    plain, owner_address = transaction_record(transaction)
    if not plain:
        return
    txid = transaction['txid']
    logger.info(f"Processing record {plain[:3]} in transaction {txid[:8]}, block {height}")
    cur.execute("SAVEPOINT tracker_record")
    try:
        return process_record(cur, db, plain, owner_address, transaction, height, mined, block_hash, median_time, processing_height)
    except IpfsUnavailable as e:
        cur.execute("ROLLBACK TO SAVEPOINT tracker_record")
        if queued:
            raise
        reason = 'deferred' if isinstance(e, IpfsDeferred) else 'unavailable'
        signers = signers_of(transaction)
        enqueue_record(cur, db, txid, height, block_hash, plain, reason, str(e), signers[0] if len(signers) == 1 else None)
    except Exception as e:
        if is_block_error(e):
            raise
        # One record that cannot be processed must not hold up every later
        # block. Nothing of it is kept.
        cur.execute("ROLLBACK TO SAVEPOINT tracker_record")
        if queued:
            raise
        logger.error(f"Record {plain[:3]} in {txid} (block {height}) skipped: {e.__class__.__name__}: {e}")


def signers_of(transaction):
    """The distinct addresses whose coins a transaction spends."""
    return record_author.signer_addresses(transaction, get_tx_details)


ANONYMOUS_VOTE_PREFIXES = ("PRY_", "PRN_", "PRA_")


def process_record(cur, db, plain, owner_address, transaction, height, mined, block_hash, median_time=None, processing_height=None):
    is_anonymous_vote = plain.startswith(ANONYMOUS_VOTE_PREFIXES) and not owner_address
    if plain.startswith("MV_") or owner_address or not is_anonymous_vote:
        # A civic record is sent from one address. In a transaction several
        # people sign, any of them could attach a record in another
        # signer's name (votes, sent from a ballot alone, are not affected).
        signers = signers_of(transaction)
        if len(signers) > 1:
            logger.warning(f"Record {plain[:3]} in {transaction['txid']} dropped: it spends coins of {len(signers)} addresses, "
                           "and a civic record is sent from one")
            return
    if plain.startswith("MV_"):
        # A move request is sent from the NEW address, which acts for no
        # account yet; process_move_request checks its sender itself.
        return process_move_request(cur, db, plain[3:], transaction, height, mined, processing_height)
    if is_anonymous_vote:
        logger.info("Anonymous data discovered...analyzing...")
        return analyze_embedded_anonymous_data(cur, db, plain, transaction, height, mined, block_hash, median_time)
    # A civic record belongs to the address that signed the transaction (vin),
    # never merely an output recipient — even when all change is routed to a
    # fresh internal HD address or consumed entirely as transaction fee.
    retired = []

    def acts_for_someone(address):
        if is_retired_address(cur, address):
            retired.append(address)
            return False
        return find_user_by_address(cur, address) is not None

    author = record_author.record_author(transaction, get_tx_details, acts_for_someone)
    if author is None:
        if retired:
            logger.warning(f"Record in {transaction['txid']} dropped: signed by retired address {', '.join(retired)}")
        else:
            logger.info(f"Record in {transaction['txid'][:8]} has no registered signer. Ignoring.")
        return
    if owner_address and author != owner_address:
        logger.info(f"Record in {transaction['txid'][:8]} credited to its signer {author}, not to {owner_address}")
    logger.info(f"Transaction initiated by: {author}")
    return analyze_embedded_data(cur, db, plain, author, transaction['txid'], height, mined, block_hash)


# Records waiting for their IPFS document
##################
#
# chain_record_queue holds records whose document could not be read when
# their block was processed. drain_record_queue reads them later, within a
# budget of its own, records of accounts before move requests (which anyone
# can send). A record is processed as it would have been at its block, but
# against the registry as it is when it is read.

def utc_now():
    return datetime.now(timezone.utc).replace(tzinfo=None, microsecond=0)


def enqueue_record(cur, db, txid, height, block_hash, record, reason, error, sender=None):
    cur.execute(
        "INSERT IGNORE INTO chain_record_queue (txid, height, block_hash, record, sender, reason, attempts, next_attempt_at, last_error, status, created_at, updated_at) "
        "VALUES (%s, %s, %s, %s, %s, %s, 0, %s, %s, 'pending', NOW(), NOW())",
        (txid, height, block_hash, record[:100], sender, reason, utc_now(), error[:255]),
    )
    logger.warning(f"Record {record[:3]} in {txid} (block {height}) queued: {error}")


IPFS_RETRY_SECONDS = env_number('IPFS_RETRY_SECONDS', 300)
IPFS_RETRY_MAX_SECONDS = 6 * 3600
IPFS_RETRY_ATTEMPTS = env_number('IPFS_RETRY_ATTEMPTS', 20)  # about four days


def retry_delay(attempts):
    """Seconds before the next attempt at a record that has failed `attempts` times."""
    return min(IPFS_RETRY_SECONDS * 2 ** max(attempts - 1, 0), IPFS_RETRY_MAX_SECONDS)


def finish_queued_record(cur, db, row, status, error=None):
    cur.execute(
        "UPDATE chain_record_queue SET status = %s, attempts = attempts + 1, last_error = %s, updated_at = NOW() WHERE id = %s",
        (status, (error or '')[:255] or None, row['id']),
    )
    db.commit()


def retry_queued_record_later(cur, db, row, error):
    attempts = row['attempts'] + 1
    if attempts >= IPFS_RETRY_ATTEMPTS:
        finish_queued_record(cur, db, row, 'failed', error)
        logger.error(f"Queued record {row['record'][:3]} in {row['txid']} given up after {attempts} attempts: {error}")
        return
    cur.execute(
        "UPDATE chain_record_queue SET reason = 'unavailable', attempts = %s, next_attempt_at = %s, last_error = %s, updated_at = NOW() WHERE id = %s",
        (attempts, utc_now() + timedelta(seconds=retry_delay(attempts)), error[:255], row['id']),
    )
    db.commit()
    logger.warning(f"Queued record {row['record'][:3]} in {row['txid']} still unreadable ({error}); next attempt in {retry_delay(attempts)} s")


def process_queued_record(cur, db, row):
    transaction = get_tx_details(row['txid'])
    header = node_call("getblockheader", row['block_hash'])
    if not isinstance(header, dict) or header.get('confirmations', 0) < 1:
        finish_queued_record(cur, db, row, 'dropped', 'its block is no longer on the chain')
        return
    cur.execute("SELECT MAX(block) AS height FROM feed_log")
    processed = cur.fetchone()
    process_transaction(cur, db, transaction, row['height'], datetime.fromtimestamp(header['time']), row['block_hash'], queued=True,
                        median_time=header.get('mediantime'), processing_height=(processed or {}).get('height'))
    finish_queued_record(cur, db, row, 'done')
    logger.info(f"Queued record {row['record'][:3]} in {row['txid']} processed")


QUEUE_SENDERS_PER_RUN = 100
QUEUE_COLUMNS = "id, txid, height, block_hash, record, sender, attempts"


def due_queued_records(cur):
    """
    Queued records due now: the oldest few (IPFS_FETCHES_PER_SENDER) of each
    sender, for the senders with the oldest records, so that one sender's
    backlog cannot fill a run. Records of accounts are chosen apart from
    move requests, whose senders are new addresses anyone can make.
    """
    now = utc_now()
    rows = []
    for kind in ("<>", "="):
        cur.execute(
            "SELECT sender, MIN(height) AS oldest FROM chain_record_queue WHERE status = 'pending' AND next_attempt_at <= %s "
            f"AND SUBSTR(record, 1, 3) {kind} 'MV_' GROUP BY sender ORDER BY oldest LIMIT %s",
            (now, QUEUE_SENDERS_PER_RUN),
        )
        for group in list(cur.fetchall()):
            sender_is = "sender IS NULL" if group['sender'] is None else "sender = %s"
            cur.execute(
                f"SELECT {QUEUE_COLUMNS} FROM chain_record_queue WHERE status = 'pending' AND next_attempt_at <= %s "
                f"AND SUBSTR(record, 1, 3) {kind} 'MV_' AND {sender_is} ORDER BY height, id LIMIT %s",
                (now, IPFS_FETCHES_PER_SENDER) if group['sender'] is None else (now, group['sender'], IPFS_FETCHES_PER_SENDER),
            )
            rows.extend(cur.fetchall())
    return rows


def fair_order(rows):
    """
    The queued rows taken in turn from each sender (in their order), so that
    one sender's many records cannot keep everyone else's waiting. Move
    requests, which come last, stay last.
    """
    ordered = []
    for group in ([row for row in rows if not row['record'].startswith('MV_')], [row for row in rows if row['record'].startswith('MV_')]):
        by_sender = {}
        for row in group:
            by_sender.setdefault(row.get('sender') or row['txid'], []).append(row)
        queues = list(by_sender.values())
        while queues:
            ordered.extend(queue.pop(0) for queue in queues)
            queues = [queue for queue in queues if queue]
    return ordered


def drain_record_queue(cur, db, fetches=None, seconds=None):
    """Processes deferred records whose time has come, within a budget."""
    fetches = IPFS_QUEUE_FETCHES if fetches is None else fetches
    seconds = IPFS_QUEUE_SECONDS if seconds is None else seconds
    rows = fair_order(due_queued_records(cur))
    with fetch_budget(fetches, seconds, fetches, IPFS_FETCHES_PER_SENDER, IPFS_SECONDS_PER_SENDER):
        for row in rows:
            try:
                process_queued_record(cur, db, row)
            except SenderShareSpent:
                db.rollback()
                continue  # this sender's turn is over; others go on
            except IpfsDeferred:
                db.rollback()
                return  # the budget is spent; the rest waits for the next run
            except IpfsUnavailable as e:
                db.rollback()
                retry_queued_record_later(cur, db, row, str(e))
            except Exception as e:
                db.rollback()
                if is_block_error(e):
                    raise
                # A record the database refuses, or that fails, is marked
                # failed: it must not hold up the records behind it.
                logger.error(f"Queued record {row['txid']} failed: {e.__class__.__name__}: {e}")
                finish_queued_record(cur, db, row, 'failed', f"{e.__class__.__name__}: {e}")


# The main loop
##################

# Only one tracker may write at a time: two would process the same blocks
# twice. MySQL holds a named lock for as long as the connection lives.
TRACKER_LOCK = 'martianrepublic.blockanalyzer'


def acquire_tracker_lock(cur):
    cur.execute("SELECT GET_LOCK(%s, 0) AS acquired", (TRACKER_LOCK,))
    row = cur.fetchone()
    return bool(row) and row['acquired'] == 1


def connect_with_lock(wait):
    """
    A database connection holding the tracker lock, or (None, None) when
    the database cannot be reached, or another tracker holds the lock and
    `wait` is false.
    """
    while True:
        db, cur = db_connect()
        if not db or not cur:
            return None, None
        if acquire_tracker_lock(cur):
            return db, cur
        db.close()
        if not wait:
            logger.critical(f"Another tracker holds the database lock '{TRACKER_LOCK}'. Stop blockanalyzer.service first.")
            return None, None
        logger.error(f"Another tracker holds the database lock '{TRACKER_LOCK}'; this one waits and tries again in 60 s")
        time.sleep(60)


def process_block_by_hand(db, cur, height):
    """
    Processes one block given on the command line. Its records are written,
    but feed_log is not: the main loop's position is not moved, so no block
    is skipped. Records already recorded are recognised and kept once.
    """
    block = get_specific_block_details(cur, height)
    if block is None:
        return None
    logger.info(f"Processing specified block -> Height: {block.height}, Hash: {block.hash[:8]}, Mined: {block.mined}")
    try:
        process_block_transactions(db, cur, block.hash, block.height, block.mined, block.median_time)
        db.commit()
    except BaseException:
        db.rollback()
        raise
    logger.info(f"Block {block.height} processed by hand; feed_log was not changed")
    return block


CHAIN_RETRY_SECONDS = 5
CHAIN_RETRY_MAX_SECONDS = 300


def chain_retry_delay(failures):
    """Seconds to wait after the node failed `failures` times in a row."""
    return min(CHAIN_RETRY_SECONDS * 2 ** max(failures - 1, 0), CHAIN_RETRY_MAX_SECONDS)


def process_next_block(db, cur):
    """
    Processes the next block, if the node has one, and records it in
    feed_log. Returns the block, or None when there is none yet. Raises
    ChainReadError, ChainReorganized (and database errors) without
    recording anything.
    """
    block = load_next_block(cur)
    if block is None:
        return None
    logger.info(f"Next block to process -> Height: {block.height}, Hash: {block.hash[:8]}, Mined: {block.mined}")
    process_block_transactions(db, cur, block.hash, block.height, block.mined, block.median_time)
    record_block_processed(cur, db, block)
    return block


REORG_RECHECK_SECONDS = 300
REORG_ALERT_SECONDS = 3600


class LoopState:
    def __init__(self):
        self.chain_failures = 0
        self.halted = None  # the ChainReorganized that stopped the tracker
        self.halt_alerted_at = None


def reorganization_alert(error):
    fork = (f"The chains agree up to height {error.fork_height}: feed_log rows from {error.fork_height + 1} to {error.height - 1} "
            "name blocks that are no longer on the chain, and records written from them may not stand."
            if error.fork_height is not None else "No common block was found in the last 1000 processed heights.")
    return (f"CHAIN REORGANIZATION at height {error.height}: the node's block {error.height} builds on {error.previous_hash}, "
            f"but the tracker processed {error.stored_hash} at height {error.height - 1}. {fork} "
            "The tracker has stopped processing blocks and will not resume by itself. "
            "Recover as docs/TRACKER.md describes ('Recovering from a chain reorganization').")


def tracker_step(db, cur, state):
    """
    One turn of the main loop: the next block, then records waiting in the
    queue. Returns how many seconds to wait before the next turn.
    """
    # Start from a fresh transaction. The connection does not autocommit, so
    # the reads of an idle turn would otherwise keep one snapshot open (under
    # REPEATABLE READ) and the next block would be read against a registry as
    # it was minutes ago: an address retired since would still act.
    db.rollback()
    try:
        block = process_next_block(db, cur)
    except ChainReorganized as e:
        db.rollback()
        now = time.monotonic()
        if state.halt_alerted_at is None or now - state.halt_alerted_at >= REORG_ALERT_SECONDS:
            try:
                e.fork_height = fork_height(cur, e.height - 1)
            except ChainReadError:
                e.fork_height = None
            logger.critical(reorganization_alert(e))
            state.halt_alerted_at = now
        state.halted = e
        return REORG_RECHECK_SECONDS
    except ChainReadError as e:
        # Nothing of the block was recorded as processed: it is read
        # again, from the start, once the node answers.
        db.rollback()
        state.chain_failures += 1
        delay = chain_retry_delay(state.chain_failures)
        logger.error(f"The node failed ({e}); the block is read again in {delay} s")
        return delay
    if state.halted is not None:
        logger.warning(f"Processing resumed at block {block.height if block else 'tip'} after the halt at height {state.halted.height}")
        state.halted = state.halt_alerted_at = None
    state.chain_failures = 0
    drain_record_queue(cur, db)
    if block is None:
        logger.info("Waiting for next block...")
        return 30
    return 0


def main_loop():
    # A block height on the command line processes that block alone.
    specific_block_height = int(sys.argv[1]) if len(sys.argv) > 1 else None
    logger.info(f"Starting... (blocks are processed at {TRACKER_CONFIRMATIONS} confirmations)")
    db, cur = connect_with_lock(wait=specific_block_height is None)
    if not db or not cur:
        logger.critical("No database connection holding the tracker lock. Exiting.")
        sys.exit(1)

    if specific_block_height:
        try:
            process_block_by_hand(db, cur, specific_block_height)
        finally:
            db.close()
        return

    state = LoopState()
    while True:
        try:
            time.sleep(tracker_step(db, cur, state))
        except ChainReadError as e:
            db.rollback()
            logger.error(f"The node failed ({e}); trying again in 30 s")
            time.sleep(30)
        except MySQLdb.Error as e:
            logger.error("Database error occurred: %s", e)
            time.sleep(5)
            try:
                db.close()
            except Exception:
                pass
            db, cur = connect_with_lock(wait=True)  # reconnect; the lock went with the old connection
            if not db or not cur:
                # Exit non-zero so the service manager starts a fresh process.
                logger.error("Reconnection failed. Exiting.")
                sys.exit(1)
        except KeyboardInterrupt:
            logger.info("Shutting down...")
            break
        except Exception as e:
            # Nothing half-done may be committed with a later block.
            try:
                db.rollback()
            except MySQLdb.Error:
                pass
            logger.error("An unexpected error occurred: %s", e)
            time.sleep(10)  # Delay before retrying after an error

    if db:
        db.close()  # Ensure the database connection is closed properly on exit


if __name__ == "__main__":
    try:
        main_loop()
    except KeyboardInterrupt:
        logger.info("Shutting down...")
    except Exception as e:
        logger.error("Unexpected error: %s", e)
