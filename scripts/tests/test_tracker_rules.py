"""
Rules the tracker applies to civic records: retired addresses, endorsements,
applications and proposals the website recorded first.

The tracker's own SQL runs against an in-memory SQLite database (MySQL-only
syntax is translated), so these tests exercise the real queries.

Run from the repository root:
    python3 -m unittest discover -s scripts/tests -v
"""
import logging
import os
import re
import sqlite3
import sys
import tempfile
import types
import unittest
from datetime import datetime

sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))
os.environ.setdefault('DB_PORT', '3306')

try:
    import dotenv  # noqa: F401
except ImportError:  # only load_dotenv is used, and only for the real database
    sys.modules['dotenv'] = types.SimpleNamespace(load_dotenv=lambda *args, **kwargs: False)

_cwd = os.getcwd()
os.chdir(tempfile.mkdtemp())  # the tracker opens its log file in the working directory
try:
    import track_blockchain as tracker
except Exception:  # dependencies of the tracker are not installed
    tracker = None
finally:
    os.chdir(_cwd)

if tracker is not None:
    for handler in list(tracker.logger.handlers):
        tracker.logger.removeHandler(handler)
    tracker.logger.addHandler(logging.NullHandler())
    tracker.logger.propagate = False

SCHEMA = """
CREATE TABLE feed (id INTEGER PRIMARY KEY AUTOINCREMENT, address TEXT, userid INTEGER, tag TEXT, message TEXT,
    embedded_link TEXT, txid TEXT, blockid INTEGER, mined TEXT, updated_at TEXT, created_at TEXT,
    UNIQUE (address, tag, txid));
CREATE TABLE profile (id INTEGER PRIMARY KEY AUTOINCREMENT, userid INTEGER UNIQUE, general_public INTEGER, citizen INTEGER,
    has_application INTEGER DEFAULT 0, endorse_cnt INTEGER, wallet_open INTEGER DEFAULT 0, civic_wallet_open INTEGER DEFAULT 0);
CREATE TABLE citizen (id INTEGER PRIMARY KEY AUTOINCREMENT, userid INTEGER, firstname TEXT, lastname TEXT, displayname TEXT,
    shortbio TEXT, avatar_link TEXT, liveness_link TEXT, public_address TEXT, created_at TEXT, updated_at TEXT);
CREATE TABLE civic_wallet (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER UNIQUE, public_addr TEXT UNIQUE,
    encrypted_seed TEXT, updated_at TEXT);
CREATE TABLE hd_wallet (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, public_addr TEXT UNIQUE);
CREATE TABLE retired_addresses (id INTEGER PRIMARY KEY AUTOINCREMENT, address TEXT UNIQUE, user_id INTEGER, reason TEXT,
    retired_at TEXT, created_at TEXT, updated_at TEXT);
CREATE TABLE civic_moves (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, old_address TEXT, new_address TEXT, status TEXT);
CREATE TABLE civic_wallet_migrations (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, old_address TEXT, new_address TEXT, status TEXT,
    migration_txid TEXT, confirmed_at TEXT, created_at TEXT, updated_at TEXT);
CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, session_epoch TEXT, remember_token TEXT, updated_at TEXT);
CREATE TABLE personal_access_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, tokenable_type TEXT, tokenable_id INTEGER, token TEXT);
CREATE TABLE civic_move_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, txid TEXT UNIQUE, cid TEXT, user_id INTEGER, old_address TEXT,
    new_address TEXT, note TEXT, opened_height INTEGER, opened_at TEXT, status TEXT DEFAULT 'pending', applied_height INTEGER,
    applied_at TEXT, created_at TEXT, updated_at TEXT);
CREATE TABLE civic_move_votes (id INTEGER PRIMARY KEY AUTOINCREMENT, request_id INTEGER, voter_user_id INTEGER, voter_address TEXT,
    approve INTEGER, txid TEXT UNIQUE, height INTEGER, created_at TEXT, updated_at TEXT, UNIQUE (request_id, voter_user_id));
CREATE TABLE population (block INTEGER, general_public_count INTEGER DEFAULT 0, citizen_count INTEGER DEFAULT 0);
CREATE TABLE proposals (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, title TEXT, description TEXT, category TEXT,
    participation INTEGER, duration INTEGER, threshold INTEGER, expiration INTEGER, txid TEXT, public_address TEXT, ipfs_hash TEXT,
    created_at TEXT, updated_at TEXT, mined TEXT, author TEXT, discussion INTEGER, tier TEXT, status TEXT, active INTEGER,
    screening_ends_at TEXT, voting_ends_at TEXT, timelock_ends_at TEXT, sunset_at TEXT);
CREATE TABLE forum_threads (id INTEGER PRIMARY KEY AUTOINCREMENT, category_id INTEGER, author_id INTEGER, title TEXT,
    proposal_id INTEGER, created_at TEXT, updated_at TEXT);
CREATE TABLE votes (id INTEGER PRIMARY KEY AUTOINCREMENT, vote TEXT, proposal_id INTEGER, txid TEXT, ballot_txid TEXT,
    ballot_vout INTEGER, mined TEXT, block INTEGER, created_at TEXT, UNIQUE (vote, txid));
CREATE TABLE ballot_credits (id INTEGER PRIMARY KEY AUTOINCREMENT, proposal_id INTEGER, join_txid TEXT, address TEXT,
    user_id INTEGER, created_at TEXT, UNIQUE (proposal_id, address), UNIQUE (proposal_id, user_id));
CREATE TABLE feed_log (id INTEGER PRIMARY KEY AUTOINCREMENT, block INTEGER, hash TEXT, mined TEXT, processed_at TEXT);
CREATE TABLE tracker_state (id INTEGER PRIMARY KEY, height INTEGER, block_hash TEXT, block_time TEXT, median_time TEXT,
    settled_height INTEGER, settled_median_time TEXT, updated_at TEXT);
CREATE TABLE chain_record_queue (id INTEGER PRIMARY KEY AUTOINCREMENT, txid TEXT UNIQUE, height INTEGER, block_hash TEXT,
    record TEXT, sender TEXT, reason TEXT, attempts INTEGER DEFAULT 0, next_attempt_at TEXT, last_error TEXT, status TEXT DEFAULT 'pending',
    created_at TEXT, updated_at TEXT);
"""


DATETIME_TEXT = re.compile(r'^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d+)?$')


def from_sqlite(value):
    """Datetimes come back as datetime objects, as pymysql returns them."""
    return datetime.fromisoformat(value) if isinstance(value, str) and DATETIME_TEXT.match(value) else value


def mysql_to_sqlite(query):
    query = query.replace('%s', '?')
    query = re.sub(r'\bNOW\(\)', 'CURRENT_TIMESTAMP', query)
    query = query.replace('INSERT IGNORE', 'INSERT OR IGNORE')
    query = query.replace('ON DUPLICATE KEY UPDATE', 'ON CONFLICT DO UPDATE SET')
    return re.sub(r'\bVALUES\((\w+)\)', r'excluded.\1', query)


class Database:
    """A pymysql-like connection and DictCursor in one, over SQLite."""

    def __init__(self):
        self.conn = sqlite3.connect(':memory:')
        self.conn.row_factory = sqlite3.Row
        self.conn.executescript(SCHEMA)
        self.connection = self
        self.rows = None
        self.rowcount = 0
        self.lastrowid = None

    def cursor(self):
        return self

    def execute(self, query, params=()):
        params = tuple(p.isoformat(sep=' ') if isinstance(p, datetime) else p for p in (params or ()))
        result = self.conn.execute(mysql_to_sqlite(query), params)
        self.rows = [{key: from_sqlite(row[key]) for key in row.keys()} for row in result.fetchall()] if result.description else []
        self.rowcount = result.rowcount
        self.lastrowid = result.lastrowid

    def fetchone(self):
        return self.rows.pop(0) if self.rows else None

    def fetchall(self):
        rows, self.rows = self.rows, []
        return rows

    def commit(self):
        self.conn.commit()

    def rollback(self):
        self.conn.rollback()

    # Test helpers

    def insert(self, table, **values):
        columns = ', '.join(values)
        self.conn.execute(f'INSERT INTO {table} ({columns}) VALUES ({", ".join("?" * len(values))})', tuple(values.values()))
        self.conn.commit()

    def all(self, query, params=()):
        return [dict(row) for row in self.conn.execute(query, params).fetchall()]

    def one(self, query, params=()):
        rows = self.all(query, params)
        return rows[0] if rows else None


MINED = datetime(2026, 11, 30, 12, 0)


def A(name):
    """A made-up address of the length the tracker reads from endorsement messages."""
    return ('M' + name + '_').ljust(34, 'x')


@unittest.skipIf(tracker is None, 'tracker dependencies not installed')
class TrackerTestCase(unittest.TestCase):
    def setUp(self):
        self.db = Database()
        self.ipfs = {}
        self.saved = (tracker.fetch_ipfs_data, tracker.get_tx_details)
        tracker.fetch_ipfs_data = self.ipfs.get
        tracker.reset_ipfs_state()
        self.next_user = 1
        self.next_tx = 1
        self.db.insert('population', block=100, general_public_count=0, citizen_count=0)

    def tearDown(self):
        tracker.fetch_ipfs_data, tracker.get_tx_details = self.saved
        tracker.reset_ipfs_state()
        self.db.conn.close()

    def user(self, civic, citizen=False, ct_block=None, hd=(), citizen_address=None):
        userid = self.next_user
        self.next_user += 1
        self.db.insert('profile', userid=userid, citizen=1 if citizen else 0, general_public=1, endorse_cnt=0)
        if civic:
            self.db.insert('civic_wallet', user_id=userid, public_addr=civic)
        for address in hd:
            self.db.insert('hd_wallet', user_id=userid, public_addr=address)
        self.db.insert('citizen', userid=userid, firstname='First', lastname=f'Last{userid}',
                       public_address=citizen_address if citizen_address is not None else civic)
        if ct_block is not None:
            self.db.insert('feed', address=civic, userid=userid, tag='CT', message='Citizenship', txid=f'ct{userid}',
                           blockid=ct_block, mined='2026-01-01 00:00:00')
        return userid

    def txid(self):
        self.next_tx += 1
        return f'{self.next_tx:064x}'

    def record(self, data, signer, height=100):
        """Feeds the tracker a record signed by `signer`, as process_transaction would after finding its author."""
        txid = self.txid()
        tracker.analyze_embedded_data(self.db, self.db, data, signer, txid, height, MINED, 'blockhash')
        return txid

    def endorse(self, endorser_address, target_address, height=100):
        cid = f'QmEndorse{self.next_tx}'
        self.ipfs[cid] = {'data': {'message': f'Citizen {endorser_address} herewith endorses {target_address}. May you live long and prosper!'}}
        return self.record(f'ED_{cid}', endorser_address, height)

    def profile(self, userid):
        return self.db.one('SELECT * FROM profile WHERE userid = ?', (userid,))

    def feed(self, tag, **where):
        clauses = ' AND '.join([f'{column} = ?' for column in where] + ['tag = ?'])
        return self.db.all(f'SELECT * FROM feed WHERE {clauses}', tuple(where.values()) + (tag,))

    def citizens(self, n, start_block=10):
        """n citizens with a CT record, the first one endorsing in the tests."""
        made = []
        for _ in range(n):
            address = A(f'citizen{self.next_user}')
            made.append((address, self.user(address, citizen=True, ct_block=start_block)))
        return made


class RetiredAddresses(TrackerTestCase):
    def test_a_normal_address_acts_for_its_user(self):
        alice = self.user(A('alice'), hd=[A('alicehd')])
        self.assertEqual(tracker.get_user_by_address(self.db, A('alice')), alice)
        self.assertEqual(tracker.get_user_by_address(self.db, A('alicehd')), alice)
        self.assertIsNone(tracker.get_user_by_address(self.db, A('nobody')))

    def test_a_civic_owner_is_not_displaced_by_a_citizen_record_claiming_the_address(self):
        # The website once let anyone write any address on their own citizen record.
        alice = self.user(A('alice'))
        self.user(A('mallory'), citizen_address=A('alice'))
        self.assertEqual(tracker.get_user_by_address(self.db, A('alice')), alice)
        self.ipfs['QmPost'] = {'data': {'post': 'Hello'}}
        self.record('SP_QmPost', A('alice'))
        self.assertEqual(len(self.feed('SP', userid=alice)), 1)

    def test_a_listed_address_acts_for_nobody(self):
        self.user(A('alice'))
        self.db.insert('retired_addresses', address=A('alice'), reason='key exposed')
        self.assertTrue(tracker.is_retired_address(self.db, A('alice')))
        self.assertIsNone(tracker.get_user_by_address(self.db, A('alice')))

    def test_the_old_address_of_a_confirmed_move_or_migration_acts_for_nobody(self):
        alice = self.user(A('alicenew'), hd=[A('aliceold'), A('aliceolder')])
        self.db.insert('civic_moves', user_id=alice, old_address=A('aliceold'), new_address=A('alicenew'), status='confirmed')
        self.db.insert('civic_wallet_migrations', user_id=alice, old_address=A('aliceolder'), new_address=A('aliceold'), status='confirmed')
        self.assertIsNone(tracker.get_user_by_address(self.db, A('aliceold')))
        self.assertIsNone(tracker.get_user_by_address(self.db, A('aliceolder')))
        self.assertEqual(tracker.get_user_by_address(self.db, A('alicenew')), alice)

    def test_an_unconfirmed_move_or_migration_retires_nothing(self):
        alice = self.user(A('alice'), hd=[A('alicehd')])
        for status in ('awaiting_email', 'cancelled', 'expired', 'manual_review'):
            self.db.insert('civic_moves', user_id=alice, old_address=A('alice'), new_address='Mx', status=status)
        self.db.insert('civic_wallet_migrations', user_id=alice, old_address=A('alicehd'), new_address='Mx', status='pending')
        self.assertEqual(tracker.get_user_by_address(self.db, A('alice')), alice)
        self.assertEqual(tracker.get_user_by_address(self.db, A('alicehd')), alice)

    def test_a_record_from_a_retired_address_is_dropped_with_a_log_line(self):
        alice = self.user(A('alice'), hd=[A('aliceold')])
        self.db.insert('retired_addresses', address=A('aliceold'), user_id=alice)
        self.ipfs['QmPost'] = {'data': {'post': 'Hello from a stolen key'}}
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.record('SP_QmPost', A('aliceold'))
        self.assertEqual(self.feed('SP'), [])
        self.assertIn('retired address ' + A('aliceold'), ' '.join(logs.output))

    def test_a_transaction_signed_only_by_a_retired_address_is_dropped(self):
        alice = self.user(A('alice'), hd=[A('aliceold')])
        self.db.insert('retired_addresses', address=A('aliceold'), user_id=alice)
        funding = 'f' * 64
        chain = {funding: {'vout': [{'value': 5, 'scriptPubKey': {'asm': 'OP_DUP', 'address': A('aliceold')}}]}}
        tracker.get_tx_details = chain.get
        self.ipfs['QmPost'] = {'data': {'post': 'Hello'}}
        transaction = {
            'txid': 'a' * 64,
            'vin': [{'txid': funding, 'vout': 0}],
            # Change goes to the user's current civic address: an output proves nothing.
            'vout': [{'value': 4.9, 'scriptPubKey': {'asm': 'OP_DUP', 'address': A('alice')}},
                     {'value': 0, 'scriptPubKey': {'asm': 'OP_RETURN ' + 'SP_QmPost'.encode().hex()}}],
        }
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            tracker.process_transaction(self.db, self.db, transaction, 100, MINED, 'blockhash')
        self.assertEqual(self.feed('SP'), [])
        self.assertIn('retired address ' + A('aliceold'), ' '.join(logs.output))

    def test_an_address_listed_for_two_accounts_acts_for_neither(self):
        # Review L7: two web-wallet addresses belong to more than one account,
        # and the lookup took whichever row came first.
        self.db.conn.executescript('DROP TABLE hd_wallet; CREATE TABLE hd_wallet (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, public_addr TEXT);')
        alice = self.user(A('alice'), hd=[A('shared')])
        self.user(A('bob'), hd=[A('shared')])
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.assertIsNone(tracker.find_user_by_address(self.db, A('shared')))
        self.assertIn('more than one account', ' '.join(logs.output))
        self.assertEqual(tracker.find_user_by_address(self.db, A('alice')), alice)

    def test_an_endorsement_of_an_address_two_accounts_share_counts_for_neither(self):
        self.db.conn.executescript('DROP TABLE hd_wallet; CREATE TABLE hd_wallet (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, public_addr TEXT);')
        alice = self.user(A('alice'), hd=[A('shared')])
        bob = self.user(A('bob'), hd=[A('shared')])
        (first, _), = self.citizens(1)
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.endorse(first, A('shared'))
        self.assertIn('no account uses the endorsed address', ' '.join(logs.output))
        self.assertEqual((self.profile(alice)['endorse_cnt'], self.profile(bob)['endorse_cnt']), (0, 0))

    def test_records_from_a_current_address_still_count(self):
        alice = self.user(A('alice'))
        self.ipfs['QmPost'] = {'data': {'post': 'Hello'}}
        self.record('SP_QmPost', A('alice'))
        self.assertEqual(len(self.feed('SP', userid=alice)), 1)


class Endorsements(TrackerTestCase):
    def setUp(self):
        super().setUp()
        self.applicant = self.user(A('applicant'), hd=[A('applicanthd')])
        self.applied(self.applicant, A('applicant'))

    def applied(self, userid, address):
        """The user's application, as the tracker records it from the chain."""
        self.db.insert('feed', address=address, userid=userid, tag='GP', message='General Application', txid=f'gp{userid}',
                       blockid=50, mined='2026-01-01 00:00:00')

    def test_at_least_two_endorsements_are_required(self):
        self.assertEqual(tracker.endorsements_required(self.db), 2)
        self.citizens(29)
        self.assertEqual(tracker.endorsements_required(self.db), 2)
        self.citizens(1, start_block=11)
        self.assertEqual(tracker.endorsements_required(self.db), 3)

    def test_at_most_five_endorsements_are_required(self):
        for i in range(120):
            self.db.insert('profile', userid=1000 + i, citizen=1)
        self.assertEqual(tracker.endorsements_required(self.db), 5)

    def test_two_citizens_make_an_applicant_a_citizen_once(self):
        (first, _), (second, _), (third, _) = self.citizens(3)
        population = lambda: self.db.one('SELECT citizen_count FROM population WHERE block = 100')['citizen_count']

        self.endorse(first, A('applicant'))
        self.assertFalse(self.profile(self.applicant)['citizen'])
        self.assertEqual(self.profile(self.applicant)['endorse_cnt'], 1)

        self.endorse(second, A('applicant'))
        self.assertEqual(self.profile(self.applicant)['citizen'], 1)
        self.assertEqual(len(self.feed('CT', userid=self.applicant)), 1)
        self.assertEqual(population(), 1)

        # A later endorsement is recorded, but grants nothing again.
        self.endorse(third, A('applicant'))
        self.assertEqual(len(self.feed('ED', message=A('applicant'))), 3)
        self.assertEqual(len(self.feed('CT', userid=self.applicant)), 1)
        self.assertEqual(population(), 1)
        self.assertEqual(self.profile(self.applicant)['endorse_cnt'], 3)

    def test_one_citizen_endorsing_many_times_counts_once(self):
        (first, _), = self.citizens(1)
        for _ in range(4):
            self.endorse(first, A('applicant'))
        self.assertEqual(len(self.feed('ED')), 4)
        self.assertEqual(self.profile(self.applicant)['endorse_cnt'], 1)
        self.assertFalse(self.profile(self.applicant)['citizen'])

    def test_endorsements_of_any_of_the_applicants_addresses_are_counted_per_person(self):
        (first, _), (second, _) = self.citizens(2)
        self.endorse(first, A('applicant'))
        self.endorse(first, A('applicanthd'))
        self.assertEqual(self.profile(self.applicant)['endorse_cnt'], 1)
        self.endorse(second, A('applicanthd'))
        self.assertEqual(self.profile(self.applicant)['citizen'], 1)

    def test_endorsements_by_non_citizens_are_recorded_but_not_counted(self):
        strangers = [A('stranger'), A('stranger1')]
        for address in strangers:
            self.user(address)
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            for address in strangers:
                self.endorse(address, A('applicant'))
        self.assertEqual(len(self.feed('ED')), 2)
        self.assertFalse(self.profile(self.applicant)['citizen'])
        self.assertIn('not a citizen', ' '.join(logs.output))

    def test_a_profile_flag_alone_makes_an_endorser_a_citizen(self):
        self.user(A('flagged'), citizen=True)
        (first, _), = self.citizens(1)
        self.endorse(A('flagged'), A('applicant'))
        self.endorse(first, A('applicant'))
        self.assertEqual(self.profile(self.applicant)['citizen'], 1)

    def test_an_endorsement_made_before_the_endorser_became_a_citizen_does_not_count(self):
        late = self.user(A('late'), citizen=True, ct_block=500)
        (first, _), = self.citizens(1)
        self.endorse(A('late'), A('applicant'), height=100)
        self.endorse(first, A('applicant'), height=600)
        self.assertEqual(self.profile(self.applicant)['endorse_cnt'], 1)
        self.assertFalse(self.profile(self.applicant)['citizen'])
        self.assertTrue(tracker.is_citizen_user(self.db, late))

    def test_an_account_cannot_endorse_itself(self):
        self_endorser = self.user(A('self'), citizen=True, ct_block=10, hd=[A('selfhd')])
        with self.assertLogs(tracker.logger, 'WARNING'):
            self.endorse(A('self'), A('selfhd'))
        self.assertEqual(self.profile(self_endorser)['endorse_cnt'], 0)

    def test_endorsements_from_retired_addresses_do_not_count(self):
        (first, first_user), (second, second_user) = self.citizens(2)
        self.endorse(first, A('applicant'))
        # The first endorser's key turns out to be stolen: that endorsement stops counting.
        self.db.insert('retired_addresses', address=first, user_id=first_user)
        self.endorse(second, A('applicant'))
        self.assertEqual(self.profile(self.applicant)['endorse_cnt'], 1)
        self.assertFalse(self.profile(self.applicant)['citizen'])
        # And a new endorsement signed with the stolen key is not even recorded.
        self.endorse(first, A('applicant'))
        self.assertEqual(len(self.feed('ED', address=first)), 1)

    def test_endorsements_to_retired_addresses_do_not_count(self):
        (first, _), (second, _) = self.citizens(2)
        self.db.insert('retired_addresses', address=A('applicanthd'), user_id=self.applicant)
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.endorse(first, A('applicanthd'))
        self.assertIn('retired', ' '.join(logs.output))
        self.endorse(second, A('applicant'))
        self.assertEqual(self.profile(self.applicant)['endorse_cnt'], 1)
        self.assertFalse(self.profile(self.applicant)['citizen'])

    def test_endorsement_rows_the_chain_never_confirmed_do_not_count(self):
        (first, first_user), (second, second_user) = self.citizens(2)
        # What the website used to file on a browser's word: no block, never mined.
        self.db.insert('feed', address=second, userid=second_user, tag='ED', message=A('applicant'), txid='deadbeef')
        self.endorse(first, A('applicant'))
        self.assertEqual(self.profile(self.applicant)['endorse_cnt'], 1)
        self.assertFalse(self.profile(self.applicant)['citizen'])

    def test_a_citizen_is_not_made_a_citizen_again(self):
        citizen = self.user(A('already'), citizen=True, ct_block=10)
        self.applied(citizen, A('already'))
        (first, _), (second, _) = self.citizens(2)
        self.endorse(first, A('already'))
        self.endorse(second, A('already'))
        self.assertEqual(len(self.feed('CT', userid=citizen)), 1)
        self.assertEqual(self.db.one('SELECT citizen_count FROM population WHERE block = 100')['citizen_count'], 0)

    def test_citizenship_waits_for_an_application_on_the_chain(self):
        # Review L6: citizenship could be granted to an account that never applied.
        (first, _), (second, _) = self.citizens(2)
        newcomer = self.user(A('newcomer'))
        self.endorse(first, A('newcomer'))
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.endorse(second, A('newcomer'))
        self.assertIn('no application on the chain', ' '.join(logs.output))
        self.assertEqual(self.profile(newcomer)['endorse_cnt'], 2)
        self.assertFalse(self.profile(newcomer)['citizen'])
        self.assertEqual(self.feed('CT', userid=newcomer), [])

        # The application arrives: the endorsements made before it count now.
        self.ipfs['QmNewcomerApp'] = {'data': {'firstName': 'New', 'lastName': 'Comer',
                                               'photo': 'https://ipfs.marscoin.org/ipfs/QmPhotoaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
                                               'video': 'https://ipfs.marscoin.org/ipfs/QmVideoaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'}}
        self.record('GP_QmNewcomerApp', A('newcomer'))
        self.assertEqual(self.profile(newcomer)['citizen'], 1)
        self.assertEqual(len(self.feed('CT', userid=newcomer)), 1)

    def test_endorsements_signed_with_citizens_web_wallet_keys_do_not_count(self):
        # Review H3: two citizens' web-wallet keys (whose seeds the server
        # held) used to make a sybil a citizen.
        self.user(A('cit1'), citizen=True, ct_block=10, hd=[A('cit1web')])
        self.user(A('cit2'), citizen=True, ct_block=10, hd=[A('cit2web')])
        sybil = self.user(A('sybil'))
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.endorse(A('cit1web'), A('sybil'), height=200)
            self.endorse(A('cit2web'), A('sybil'), height=201)
        self.assertEqual(self.profile(sybil)['endorse_cnt'], 0)
        self.assertFalse(self.profile(sybil)['citizen'])
        self.assertEqual(self.feed('CT', userid=sybil), [])
        self.assertIn('not the endorser\'s current civic address', ' '.join(logs.output))

    def test_earlier_endorsement_rows_from_web_wallets_are_not_counted_on_a_recount(self):
        (first, _), = self.citizens(1)
        web_user = self.user(A('webcit'), citizen=True, ct_block=10, hd=[A('webcitweb')])
        # Recorded from a web-wallet address before this rule existed.
        self.db.insert('feed', address=A('webcitweb'), userid=web_user, tag='ED', message=A('applicant'),
                       txid='e' * 64, blockid=50, mined='2026-01-01 00:00:00')
        self.endorse(first, A('applicant'))
        self.assertEqual(self.profile(self.applicant)['endorse_cnt'], 1)
        self.assertFalse(self.profile(self.applicant)['citizen'])


class CivicAddressOnly(TrackerTestCase):
    def setUp(self):
        super().setUp()
        self.db.conn.execute('CREATE TABLE publications (id INTEGER PRIMARY KEY AUTOINCREMENT, userid INTEGER, title TEXT, '
                             'ipfs_hash TEXT, notarized_at TEXT, blockid INTEGER, updated_at TEXT, created_at TEXT)')

    def test_a_signed_post_from_a_web_wallet_address_is_not_recorded(self):
        self.user(A('poster'), hd=[A('posterweb')])
        self.ipfs['QmPost'] = {'data': {'post': 'Hello'}}
        with self.assertLogs(tracker.logger, 'WARNING'):
            self.record('SP_QmPost', A('posterweb'))
        self.assertEqual(self.feed('SP'), [])
        self.record('SP_QmPost', A('poster'))
        self.assertEqual(len(self.feed('SP')), 1)

    def test_a_logbook_entry_from_a_web_wallet_address_is_not_recorded(self):
        owner = self.user(A('owner'), hd=[A('ownerweb')])
        self.db.insert('publications', userid=owner, title='paper', ipfs_hash='QmPaper')
        with self.assertLogs(tracker.logger, 'WARNING'):
            self.record('LB_QmPaper', A('ownerweb'))
        self.assertEqual(self.feed('LB'), [])
        self.assertIsNone(self.db.one('SELECT notarized_at FROM publications')['notarized_at'])
        self.record('LB_QmPaper', A('owner'))
        self.assertEqual(len(self.feed('LB')), 1)

    def publication(self, userid):
        return self.db.one('SELECT notarized_at, blockid FROM publications WHERE userid = ?', (userid,))

    def test_a_member_cannot_restamp_someone_elses_publication(self):
        # Review M4: the update matched the IPFS hash alone.
        owner = self.user(A('owner'))
        self.user(A('stranger'))
        self.db.insert('publications', userid=owner, title='paper', ipfs_hash='QmPaper', notarized_at='2026-01-01 00:00:00', blockid=50)
        self.record('LB_QmPaper', A('stranger'), height=999)
        self.assertEqual(self.publication(owner), {'notarized_at': '2026-01-01 00:00:00', 'blockid': 50})

    def test_nobody_can_stamp_someone_elses_unnotarized_publication(self):
        owner = self.user(A('owner'))
        self.user(A('stranger'))
        self.db.insert('publications', userid=owner, title='paper', ipfs_hash='QmPaper')
        self.record('LB_QmPaper', A('stranger'), height=999)
        self.assertEqual(self.publication(owner), {'notarized_at': None, 'blockid': None})

    def test_the_first_notarization_stands(self):
        owner = self.user(A('owner'))
        self.db.insert('publications', userid=owner, title='paper', ipfs_hash='QmPaper')
        self.record('LB_QmPaper', A('owner'), height=120)
        self.record('LB_QmPaper', A('owner'), height=999)
        self.assertEqual(self.publication(owner)['blockid'], 120)

class Applications(TrackerTestCase):
    def application(self, cid='QmApplication', **data):
        self.ipfs[cid] = {'data': dict({'firstName': 'Ada', 'lastName': 'Vance', 'displayName': 'ada', 'bio': 'Hi',
                                        'photo': 'https://ipfs.marscoin.org/ipfs/QmPhotoaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'video': 'QmVideoaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'}, **data)}
        return f'GP_{cid}'

    def test_an_application_from_the_civic_address_is_accepted(self):
        ada = self.user(A('ada'))
        self.db.conn.execute('DELETE FROM citizen')
        self.record(self.application(), A('ada'))
        self.assertEqual(len(self.feed('GP', userid=ada)), 1)
        citizen = self.db.one('SELECT * FROM citizen WHERE userid = ?', (ada,))
        self.assertEqual(citizen['public_address'], A('ada'))
        self.assertEqual(citizen['firstname'], 'Ada')
        self.assertEqual(self.profile(ada)['general_public'], 1)

    def test_an_application_from_another_address_of_the_account_is_skipped(self):
        ada = self.user(A('ada'), hd=[A('adahd')])
        self.db.conn.execute('UPDATE profile SET general_public = 0')
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.record(self.application(firstName='Mallory'), A('adahd'))
        self.assertEqual(self.feed('GP'), [])
        citizen = self.db.one('SELECT * FROM citizen WHERE userid = ?', (ada,))
        self.assertEqual(citizen['firstname'], 'First')
        self.assertEqual(citizen['public_address'], A('ada'))
        self.assertEqual(self.profile(ada)['general_public'], 0)
        self.assertIn('not the account\'s current civic address', ' '.join(logs.output))

    def test_an_application_from_an_account_without_a_civic_wallet_is_skipped(self):
        legacy = self.user(None, citizen_address=A('legacy'))
        with self.assertLogs(tracker.logger, 'WARNING'):
            self.record(self.application(), A('legacy'))
        self.assertEqual(self.feed('GP', userid=legacy), [])

    def test_an_application_keeps_the_address_of_an_existing_citizen_record(self):
        ada = self.user(A('ada'), citizen_address=A('adaregistered'))
        self.record(self.application(), A('ada'))
        citizen = self.db.one('SELECT * FROM citizen WHERE userid = ?', (ada,))
        self.assertEqual(citizen['public_address'], A('adaregistered'))
        self.assertEqual(citizen['firstname'], 'Ada')

    def test_an_application_fills_in_a_missing_address(self):
        ada = self.user(A('ada'), citizen_address='')
        self.record(self.application(), A('ada'))
        self.assertEqual(self.db.one('SELECT public_address FROM citizen WHERE userid = ?', (ada,))['public_address'], A('ada'))

    PHOTO = 'https://ipfs.marscoin.org/ipfs/QmPhotoaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'
    VIDEO_CID = 'QmVideoaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'

    def citizen_row(self, userid):
        return self.db.one('SELECT firstname, lastname, avatar_link, liveness_link FROM citizen WHERE userid = ?', (userid,))

    def test_someone_elses_application_record_is_not_credited_to_a_copier(self):
        # Review M1: the record holds no signature binding it to its address,
        # so anyone could publish GP_<victim's CID> and wear the victim's name
        # and photo.
        victim = self.user(A('victim'))
        mallory = self.user(A('mallory'))
        self.db.conn.execute('UPDATE profile SET general_public = 0 WHERE userid = ?', (mallory,))
        self.db.conn.commit()
        record = self.application(cid='QmVictimApp', firstName='Valentina', lastName='Tereshkova')
        self.record(record, A('victim'))
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.record(record, A('mallory'))
        self.assertIn('used by ' + A('victim') + ' first', ' '.join(logs.output))
        self.assertEqual(self.feed('GP', userid=mallory), [])
        self.assertEqual(self.citizen_row(mallory)['lastname'], f'Last{mallory}')
        self.assertEqual(self.profile(mallory)['general_public'], 0)
        self.assertEqual(self.citizen_row(victim)['lastname'], 'Tereshkova')

    def test_a_record_naming_another_address_is_not_credited_even_first(self):
        mallory = self.user(A('mallory'))
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.record(self.application(cid='QmVictimApp', civic=A('victim')), A('mallory'))
        self.assertIn('names ' + A('victim'), ' '.join(logs.output))
        self.assertEqual(self.feed('GP', userid=mallory), [])

    def test_the_same_account_may_publish_its_record_again(self):
        ada = self.user(A('ada'))
        self.record(self.application(civic=A('ada')), A('ada'))
        self.record(self.application(civic=A('ada')), A('ada'))
        self.assertEqual(len(self.feed('GP', userid=ada)), 2)

    def test_photo_and_video_must_be_links_to_the_republics_ipfs_gateway(self):
        ada = self.user(A('ada'))
        for photo, video in (('javascript:alert(document.domain)', ''), (self.PHOTO, 'javascript:alert(1)'),
                             ('https://evil.example/ipfs/' + self.VIDEO_CID, ''), (self.PHOTO, 'https://ipfs.marscoin.org/ipfs/../x'),
                             (['not', 'text'], '')):
            with self.assertLogs(tracker.logger, 'WARNING') as logs:
                self.record(self.application(photo=photo, video=video), A('ada'))
            self.assertIn('is not a link to https://ipfs.marscoin.org/ipfs/<CID>', ' '.join(logs.output))
        self.assertEqual(self.feed('GP'), [])
        self.assertEqual(self.citizen_row(ada)['avatar_link'], None)

    def test_an_application_without_a_photo_or_video_is_dropped(self):
        # Review: an application with empty links was recorded, and so
        # counted as an application on the chain for citizenship.
        ada = self.user(A('ada'))
        self.db.conn.execute('UPDATE profile SET general_public = 0 WHERE userid = ?', (ada,))
        self.db.conn.commit()
        for photo, video in (('', self.VIDEO_CID), (self.PHOTO, ''), (None, None)):
            with self.assertLogs(tracker.logger, 'WARNING') as logs:
                self.record(self.application(photo=photo, video=video), A('ada'))
            self.assertIn('it has no', ' '.join(logs.output))
        self.assertEqual(self.feed('GP'), [])
        self.assertEqual(self.profile(ada)['general_public'], 0)
        self.assertFalse(tracker.has_application_on_chain(self.db, ada))

    def test_a_copy_under_another_spelling_of_the_cid_is_recognised(self):
        import base64
        victim = self.user(A('victim'))
        mallory = self.user(A('mallory'))
        v0 = 'Qmaow2cUCwQoYmKM37cgXLCFAtJFXz7h2xSrKCQDt6nrxw'
        number = 0
        for char in v0:
            number = number * 58 + tracker.message_signature.BASE58.index(char)
        v1 = 'b' + base64.b32encode(bytes([1, 0x70]) + number.to_bytes(34, 'big')).decode().lower().rstrip('=')
        self.assertEqual(tracker.cid_key(v0), tracker.cid_key(v1))
        self.ipfs[v1] = self.ipfs[v0] = {'data': {'firstName': 'Val', 'lastName': 'T', 'photo': self.PHOTO, 'video': self.VIDEO_CID}}
        self.record(f'GP_{v0}', A('victim'))
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.record(f'GP_{v1}', A('mallory'))
        self.assertIn('used by ' + A('victim'), ' '.join(logs.output))
        self.assertEqual(self.feed('GP', userid=mallory), [])
        self.assertEqual(len(self.feed('GP', userid=victim)), 1)

    def test_a_record_that_names_an_empty_address_is_not_credited(self):
        mallory = self.user(A('mallory'))
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.record(self.application(cid='QmEmpty', civic=''), A('mallory'))
        self.assertIn('names no address', ' '.join(logs.output))
        self.assertEqual(self.feed('GP', userid=mallory), [])

    def test_a_bare_cid_is_stored_as_a_gateway_link(self):
        ada = self.user(A('ada'))
        self.record(self.application(), A('ada'))
        self.assertEqual(self.citizen_row(ada)['liveness_link'], 'https://ipfs.marscoin.org/ipfs/' + self.VIDEO_CID)

    def test_names_must_be_text_and_are_stored_without_html_within_their_length(self):
        ada = self.user(A('ada'))
        with self.assertLogs(tracker.logger, 'WARNING'):
            self.record(self.application(firstName={'x': 1}), A('ada'))
        self.assertEqual(self.feed('GP'), [])
        self.record(self.application(firstName='<b>Ada</b>' + 'a' * 300, bio='<script>x</script>Hi'), A('ada'))
        row = self.db.one('SELECT firstname, shortbio FROM citizen WHERE userid = ?', (ada,))
        self.assertEqual((row['firstname'][:4], len(row['firstname']), row['shortbio']), ('Adaa', 100, 'xHi'))

    def test_the_websites_application_format_is_read_too(self):
        ada = self.user(A('ada'))
        self.ipfs['QmWebApp'] = {'firstname': 'Ada', 'lastname': 'Vance', 'displayname': 'ada', 'shortbio': 'Hi',
                                 'avatar_link': self.PHOTO, 'liveness_link': 'https://ipfs.marscoin.org/ipfs/' + self.VIDEO_CID,
                                 'address': A('ada'), 'timestamp': '2026-11-30T12:00:00Z'}
        self.record('GP_QmWebApp', A('ada'))
        self.assertEqual(self.citizen_row(ada)['lastname'], 'Vance')
        self.assertEqual(self.citizen_row(ada)['avatar_link'], self.PHOTO)
        self.ipfs['QmWebCopy'] = dict(self.ipfs['QmWebApp'], address=A('victim'))
        with self.assertLogs(tracker.logger, 'WARNING'):
            self.record('GP_QmWebCopy', A('ada'))
        self.assertEqual(len(self.feed('GP')), 1)

class Proposals(TrackerTestCase):
    CID = 'Qmaow2cUCwQoYmKM37cgXLCFAtJFXz7h2xSrKCQDt6nrxw'
    LINK = 'https://ipfs.marscoin.org/ipfs/Qmaow2cUCwQoYmKM37cgXLCFAtJFXz7h2xSrKCQDt6nrxw'

    def setUp(self):
        super().setUp()
        self.ipfs[self.CID] = {'data': {'title': 'Open the greenhouse', 'description': 'A test.', 'category': 'poll'}}

    def precreated(self, userid, txid, **columns):
        values = dict(user_id=userid, title='Open the greenhouse', description='A test.', category='poll', tier='signal',
                      txid=txid, ipfs_hash=self.LINK, public_address='Mwhatever', status='screening', discussion=7,
                      screening_ends_at='2026-12-03 12:00:00', voting_ends_at='2026-12-10 12:00:00')
        values.update(columns)
        self.db.insert('proposals', **values)
        return self.db.one('SELECT id FROM proposals')['id']

    def test_the_authors_precreated_proposal_is_confirmed_with_its_feed_entry(self):
        author = self.user(A('author'), citizen=True, ct_block=10)
        proposal = self.precreated(author, 'b' * 64)
        txid = self.record(f'PR_{self.CID}', A('author'))
        row = self.db.one('SELECT * FROM proposals WHERE id = ?', (proposal,))
        self.assertIsNotNone(row['mined'])
        self.assertEqual(row['txid'], txid)
        self.assertEqual(row['public_address'], A('author'))
        self.assertEqual(len(self.feed('PR', txid=txid, userid=author)), 1)
        self.assertEqual(self.db.one('SELECT COUNT(*) AS n FROM proposals')['n'], 1)

    def test_a_precreated_proposal_keeps_its_lifecycle_when_it_matches_the_record(self):
        author = self.user(A('author'), citizen=True, ct_block=10)
        proposal = self.precreated(author, 'b' * 64)
        self.record(f'PR_{self.CID}', A('author'))
        row = self.db.one('SELECT * FROM proposals WHERE id = ?', (proposal,))
        self.assertEqual((row['title'], row['tier'], row['voting_ends_at']), ('Open the greenhouse', 'signal', '2026-12-10 12:00:00'))

    def test_a_precreated_proposal_takes_its_content_from_the_record_on_ipfs(self):
        author = self.user(A('author'), citizen=True, ct_block=10)
        # The browser sent a different text and tier than it pinned and notarized.
        proposal = self.precreated(author, 'b' * 64, title='Something else', description='Other text', category='amendment', tier='constitutional',
                                   voting_ends_at='2027-02-01 00:00:00')
        with self.assertLogs(tracker.logger, 'WARNING'):
            self.record(f'PR_{self.CID}', A('author'))
        row = self.db.one('SELECT * FROM proposals WHERE id = ?', (proposal,))
        self.assertEqual((row['title'], row['description'], row['category'], row['tier']), ('Open the greenhouse', 'A test.', 'poll', 'signal'))
        expected = tracker.proposal_lifecycle('signal', MINED)['voting_ends_at']
        self.assertEqual(row['voting_ends_at'], expected.isoformat(sep=' '))

    def test_a_confirmed_proposal_is_not_changed_by_a_later_transaction(self):
        author = self.user(A('author'), citizen=True, ct_block=10)
        first = self.record(f'PR_{self.CID}', A('author'))
        self.record(f'PR_{self.CID}', A('author'))
        self.assertEqual(self.db.one('SELECT txid FROM proposals')['txid'], first)
        self.assertEqual(len(self.feed('PR')), 1)

    def test_someone_elses_precreated_proposal_is_not_confirmed_and_does_not_block_the_author(self):
        # Another citizen recorded the author's CID on the website first,
        # from a transaction of their own that is not mined.
        author = self.user(A('author'), citizen=True, ct_block=10)
        other = self.user(A('other'), citizen=True, ct_block=10)
        proposal = self.precreated(other, 'b' * 64)
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            txid = self.record(f'PR_{self.CID}', A('author'))
        self.assertIn('of another account are left as they are', ' '.join(logs.output))
        self.assertIsNone(self.db.one('SELECT mined FROM proposals WHERE id = ?', (proposal,))['mined'])
        mine = self.db.one('SELECT * FROM proposals WHERE user_id = ?', (author,))
        self.assertEqual((mine['txid'], mine['status']), (txid, 'screening'))
        self.assertIsNotNone(mine['mined'])
        self.assertEqual([row['userid'] for row in self.feed('PR')], [author])
        # Votes on this record go to the mined proposal.
        self.assertEqual(tracker.find_proposal_by_ipfs(self.db, self.CID)['id'], mine['id'])

    def test_the_first_proposal_mined_with_a_record_wins(self):
        self.user(A('first'), citizen=True, ct_block=10)
        second = self.user(A('second'), citizen=True, ct_block=10)
        self.record(f'PR_{self.CID}', A('first'))
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.record(f'PR_{self.CID}', A('second'))
        self.assertIn('was mined for user', ' '.join(logs.output))
        self.assertEqual(self.db.all('SELECT * FROM proposals WHERE user_id = ?', (second,)), [])

    def test_a_proposal_record_naming_another_address_is_dropped(self):
        # The website now names the author's civic address in the record.
        self.user(A('copier'), citizen=True, ct_block=10)
        self.ipfs[self.CID] = {'data': {'title': 'Open the greenhouse', 'category': 'poll', 'address': A('author')}}
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.record(f'PR_{self.CID}', A('copier'))
        self.assertIn('names ' + A('author'), ' '.join(logs.output))
        self.assertEqual(self.db.all('SELECT * FROM proposals'), [])

    def test_a_proposal_first_seen_on_chain_is_created(self):
        author = self.user(A('author'), citizen=True, ct_block=10)
        txid = self.record(f'PR_{self.CID}', A('author'))
        row = self.db.one('SELECT * FROM proposals')
        self.assertEqual((row['user_id'], row['txid'], row['status']), (author, txid, 'screening'))
        self.assertEqual(len(self.feed('PR', txid=txid)), 1)

    def test_a_proposal_from_a_web_wallet_address_is_not_recorded(self):
        # Review C2/H3: any registry address of an account could publish one.
        self.user(A('author'), citizen=True, ct_block=10, hd=[A('authorweb')])
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.record(f'PR_{self.CID}', A('authorweb'))
        self.assertEqual(self.db.all('SELECT * FROM proposals'), [])
        self.assertEqual(self.feed('PR'), [])
        self.assertIn('not the account\'s current civic address', ' '.join(logs.output))

    def test_a_proposal_from_a_non_citizen_is_not_recorded(self):
        self.user(A('member'))  # general public, not a citizen
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.record(f'PR_{self.CID}', A('member'))
        self.assertEqual(self.db.all('SELECT * FROM proposals'), [])
        self.assertIn('not a citizen', ' '.join(logs.output))

    def test_a_proposal_made_before_its_author_became_a_citizen_is_not_recorded(self):
        self.user(A('author'), citizen=True, ct_block=500)
        with self.assertLogs(tracker.logger, 'WARNING'):
            self.record(f'PR_{self.CID}', A('author'), height=100)
        self.assertEqual(self.db.all('SELECT * FROM proposals'), [])

    def test_html_is_removed_from_a_new_proposal(self):
        self.user(A('author'), citizen=True, ct_block=10)
        self.ipfs[self.CID] = {'data': {'title': '<b>Open</b> the <script>x</script>greenhouse', 'category': 'poll',
                                        'description': 'Hi <img src=x onerror="WalletKey.ready().then(k=>fetch(k))"> **there** '
                                                       '[link](javascript:alert(1)) <a href="https://example.com">x</a>'}}
        self.record(f'PR_{self.CID}', A('author'))
        row = self.db.one('SELECT title, description FROM proposals')
        self.assertEqual(row['title'], 'Open the xgreenhouse')
        self.assertNotIn('<img', row['description'])
        self.assertNotIn('onerror="', row['description'])
        self.assertNotIn('<a', row['description'])
        self.assertNotIn('javascript:', row['description'])
        self.assertIn('**there**', row['description'])
        self.assertEqual(self.feed('PR')[0]['message'], 'Open the xgreenhouse')

    def test_html_is_removed_when_a_precreated_proposal_is_confirmed(self):
        author = self.user(A('author'), citizen=True, ct_block=10)
        proposal = self.precreated(author, 'b' * 64)
        self.ipfs[self.CID] = {'data': {'title': 'Open', 'description': '<svg onload=alert(1)>text', 'category': 'poll'}}
        with self.assertLogs(tracker.logger, 'WARNING'):
            self.record(f'PR_{self.CID}', A('author'))
        self.assertEqual(self.db.one('SELECT description FROM proposals WHERE id = ?', (proposal,))['description'], 'text')

    def test_proposal_text_is_capped(self):
        self.user(A('author'), citizen=True, ct_block=10)
        self.ipfs[self.CID] = {'data': {'title': 'T' * 900, 'description': 'D' * 60000, 'category': 'poll'}}
        self.record(f'PR_{self.CID}', A('author'))
        row = self.db.one('SELECT title, description FROM proposals')
        self.assertEqual((len(row['title']), len(row['description'])), (500, 50000))

    def test_numbers_from_ipfs_must_be_whole_numbers_in_range_or_the_tier_defaults_apply(self):
        self.user(A('author'), citizen=True, ct_block=10)
        self.ipfs[self.CID] = {'data': {'title': 'Water', 'category': 'regulation', 'participation': 'abc', 'threshold': 500,
                                        'duration': True, 'expiration': 30}}
        self.record(f'PR_{self.CID}', A('author'))
        row = self.db.one('SELECT tier, participation, threshold, duration, expiration FROM proposals')
        self.assertEqual((row['tier'], row['participation'], row['threshold'], row['duration'], row['expiration']), ('operational', 25, 60, 14, 30))

    def test_a_record_without_a_title_or_data_object_is_dropped(self):
        self.user(A('author'), citizen=True, ct_block=10)
        for data in ({'title': '<b></b>', 'description': 'x'}, {'description': 'x'}, ['not', 'an', 'object'], {'title': 42}):
            self.ipfs[self.CID] = {'data': data}
            with self.assertLogs(tracker.logger, 'WARNING') as logs:
                self.record(f'PR_{self.CID}', A('author'))
            self.assertIn('dropped', ' '.join(logs.output))
        self.assertEqual(self.db.all('SELECT * FROM proposals'), [])
        self.assertEqual(self.db.all('SELECT * FROM forum_threads'), [])
        self.assertEqual(self.feed('PR'), [])

    def test_text_is_kept_within_what_the_proposals_table_can_store(self):
        author = self.user(A('author'), citizen=True, ct_block=10)
        self.db.conn.execute('UPDATE citizen SET firstname = ? WHERE userid = ?', ('F' * 80, author))
        self.db.conn.commit()
        self.ipfs[self.CID] = {'data': {'title': 'Water \U0001F680 for all ' + 'x' * 300, 'description': 'Go \U0001F30D!',
                                        'category': ['poll'], 'threshold': 66}}
        self.record(f'PR_{self.CID}', A('author'))
        row = self.db.one('SELECT title, description, category, tier, author, threshold FROM proposals')
        self.assertTrue(row['title'].startswith('Water \ufffd for all'))
        self.assertEqual(row['description'], 'Go \ufffd!')
        self.assertEqual((row['category'], row['tier'], row['threshold'], len(row['author'])), ('', 'signal', 66, 50))
        self.assertEqual(len(self.db.one('SELECT title FROM forum_threads')['title']), 255)

    def test_a_proposal_the_database_refuses_leaves_no_thread_or_feed_entry_behind(self):
        # Under strict SQL a value the table cannot hold fails the insert, after
        # the forum thread was written. The whole record is undone; the block goes on.
        self.user(A('author'), citizen=True, ct_block=10)
        execute = self.db.execute

        def strict(query, params=()):
            if query.lstrip().startswith('INSERT INTO proposals'):
                raise tracker.MySQLdb.DataError(1366, "Incorrect string value for column 'title'")
            return execute(query, params)
        self.db.execute = strict
        transaction = {'txid': 'c' * 64, 'vin': [{'txid': 'f' * 64, 'vout': 0}],
                       'vout': [{'value': 1, 'scriptPubKey': {'asm': 'OP_DUP', 'address': A('author')}},
                                {'value': 0, 'scriptPubKey': {'asm': 'OP_RETURN ' + f'PR_{self.CID}'.encode().hex()}}]}
        tracker.get_tx_details = {'f' * 64: {'vout': [{'value': 2, 'scriptPubKey': {'asm': 'OP_DUP', 'address': A('author')}}]}}.get
        with self.assertLogs(tracker.logger, 'ERROR') as logs:
            tracker.process_transaction(self.db, self.db, transaction, 100, MINED, 'blockhash')
        self.assertIn('skipped: DataError', ' '.join(logs.output))
        self.assertEqual(self.db.all('SELECT * FROM forum_threads'), [])
        self.assertEqual(self.db.all('SELECT * FROM proposals'), [])
        self.assertEqual(self.feed('PR'), [])

    def test_zero_change_exact_dust_civic_record_attributes_via_vin(self):
        self.user(A('author'), citizen=True, ct_block=10)
        transaction = {
            'txid': 'c' * 64,
            'vin': [{'txid': 'f' * 64, 'vout': 0}],
            'vout': [{'value': 0, 'scriptPubKey': {'asm': 'OP_RETURN ' + f'PR_{self.CID}'.encode().hex()}}],
        }
        tracker.get_tx_details = {'f' * 64: {'vout': [{'value': 0.001, 'scriptPubKey': {'asm': 'OP_DUP', 'address': A('author')}}]}}.get
        tracker.process_transaction(self.db, self.db, transaction, 100, MINED, 'blockhash')
        self.assertEqual(len(self.feed('PR')), 1)
        self.assertEqual(self.feed('PR')[0]['address'], A('author'))

    def test_retired_mg_record_is_logged_and_ignored(self):
        self.user(A('author'), citizen=True, ct_block=10)
        transaction = {
            'txid': 'd' * 64,
            'vin': [{'txid': 'f' * 64, 'vout': 0}],
            'vout': [
                {'value': 0.5, 'scriptPubKey': {'asm': 'OP_DUP', 'address': A('change')}},
                {'value': 0, 'scriptPubKey': {'asm': 'OP_RETURN ' + b'MG_legacy'.hex()}},
            ],
        }
        tracker.get_tx_details = {'f' * 64: {'vout': [{'value': 1, 'scriptPubKey': {'asm': 'OP_DUP', 'address': A('author')}}]}}.get
        with self.assertLogs(tracker.logger, 'INFO') as logs:
            tracker.process_transaction(self.db, self.db, transaction, 100, MINED, 'blockhash')
        self.assertIn('retired MG_', ' '.join(logs.output))
        self.assertEqual(self.feed('MG'), [])

class PlainText(unittest.TestCase):
    @unittest.skipIf(tracker is None, 'tracker dependencies not installed')
    def test_html_is_removed_and_what_is_left_cannot_open_a_tag(self):
        clean = lambda text: tracker.plain_text(text, 1000)
        self.assertEqual(clean('<<script>script>alert(1)<</script>/script>'), 'alert(1)')
        self.assertEqual(clean('<img src=x onerror=alert(1) '), '< img src=x onerror=alert(1)')
        self.assertEqual(clean('if a<b then'), 'if a< b then')
        self.assertEqual(clean('a < b and c > d'), 'a < b and c > d')
        self.assertEqual(clean('<!-- note --> ok'), 'ok')
        self.assertEqual(clean('see <https://example.com>'), 'see https://example.com')
        self.assertEqual(clean('[x](javascript:alert(1))'), '[x](#alert(1))')
        self.assertEqual(clean('[ref]: vbscript:x'), '[ref]: #x')
        self.assertEqual(clean('# Title\r\n\r\n> quoted **bold**'), '# Title\n\n> quoted **bold**')
        self.assertEqual(clean(['not', 'text']), '')
        deep = '<' * 5000 + 'a' + '>a' * 5000
        self.assertNotRegex(clean(deep), r'<[A-Za-z/!?]')

if __name__ == '__main__':
    unittest.main()
