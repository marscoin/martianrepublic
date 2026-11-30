"""
Citizen-approved civic identity moves (MarsWallet docs/CIVIC_MOVE_SPEC.md):
MV_ requests, MA_ approvals, MX_ objections, and applying them.

The tracker's own SQL runs against an in-memory SQLite database (see
test_tracker_rules), and signatures are real ones over real keys.

Run from the repository root:
    python3 -m unittest discover -s scripts/tests -v
"""
import base64
import hashlib
import os
import secrets
import sys
import unittest
from datetime import datetime, timezone

sys.path.insert(0, os.path.dirname(__file__))
sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))

import message_signature as ms  # noqa: E402
from test_tracker_rules import MINED, A, TrackerTestCase, tracker  # noqa: E402

H = 1000  # the height requests are opened at in these tests
W = 720
EXPIRY = 30 * 720


def sign(secret, message, compressed=True):
    """A compact message signature as bitcoinjs-message makes it."""
    z = int.from_bytes(ms.message_hash(message), 'big')
    while True:
        k = secrets.randbelow(ms.N - 1) + 1
        point = ms._multiply(ms.G, k)
        r = point[0] % ms.N
        s = pow(k, -1, ms.N) * (z + r * secret) % ms.N
        if r == 0 or s == 0:
            continue
        recid = (point[1] & 1) | (2 if point[0] >= ms.N else 0)
        if s > ms.N // 2:
            s, recid = ms.N - s, recid ^ 1
        header = 27 + recid + (4 if compressed else 0)
        return base64.b64encode(bytes([header]) + r.to_bytes(32, 'big') + s.to_bytes(32, 'big')).decode()


class Key:
    _made = {}

    def __init__(self, label):
        self.secret = int.from_bytes(hashlib.sha256(f'civic move test {label}'.encode()).digest(), 'big') % ms.N
        if label not in Key._made:
            Key._made[label] = ms.address_for_public_key(ms._encode_point(ms._multiply(ms.G, self.secret), True))
        self.address = Key._made[label]

    def sign(self, message):
        return sign(self.secret, message)


def cid(n):
    digits = ''.join(ms.BASE58[int(d) + 1] for d in str(n))
    return ('QmMove' + digits).ljust(46, 'x')


@unittest.skipIf(tracker is None, 'tracker dependencies not installed')
class MoveTestCase(TrackerTestCase):
    def setUp(self):
        super().setUp()
        self.chain = {}
        tracker.get_tx_details = self.chain.get
        self.next_cid = 1

    def user(self, civic, **kwargs):
        userid = super().user(civic, **kwargs)
        self.db.insert('users', id=userid)
        self.db.conn.execute('UPDATE civic_wallet SET encrypted_seed = ? WHERE user_id = ?', ('seed', userid))
        self.db.conn.execute('UPDATE profile SET wallet_open = 1, civic_wallet_open = 1 WHERE userid = ?', (userid,))
        self.db.insert('personal_access_tokens', tokenable_type='App\\Models\\User', tokenable_id=userid, token=f'token{userid}')
        self.db.conn.commit()
        return userid

    def mover(self, label='ada', **kwargs):
        """An account whose civic address is the key `label`, and a fresh key to move to."""
        old, new = Key(f'{label}-old'), Key(f'{label}-new')
        return self.user(old.address, **kwargs), old, new

    def document(self, old, new, t=1795200000, note=None, sig_old=None, sig_new=None, wrap=True, **extra):
        message = tracker.civic_move_message(old.address, new.address, t)
        data = {'type': 'civic-move', 'version': 1, 'old': old.address, 'new': new.address, 't': t,
                'sig_old': sig_old if sig_old is not None else old.sign(message),
                'sig_new': sig_new if sig_new is not None else new.sign(message)}
        if note is not None:
            data['note'] = note
        data.update(extra)
        return {'data': data, 'meta': {'hash': 'f' * 64}} if wrap else data

    def publish(self, document, sender, height=H, change_to=None):
        """An MV_ transaction spending the sender's coins, processed as the tracker would."""
        reference = cid(self.next_cid)
        self.next_cid += 1
        self.ipfs[reference] = document
        funding = self.txid()
        self.chain[funding] = {'vout': [{'value': 1, 'scriptPubKey': {'asm': 'OP_DUP', 'address': sender}}]}
        transaction = {
            'txid': self.txid(),
            'vin': [{'txid': funding, 'vout': 0}],
            'vout': [{'value': 0.99, 'scriptPubKey': {'asm': 'OP_DUP', 'address': change_to or sender}},
                     {'value': 0, 'scriptPubKey': {'asm': 'OP_RETURN ' + f'MV_{reference}'.encode().hex()}}],
        }
        tracker.process_transaction(self.db, self.db, transaction, height, MINED, 'blockhash')
        return transaction['txid']

    def request_move(self, old, new, height=H, **kwargs):
        return self.publish(self.document(old, new, **kwargs), new.address, height)

    def vote(self, voter_address, txid, approve=True, height=H + 1):
        return self.record(f"{'MA' if approve else 'MX'}_{txid}", voter_address, height)

    def settle(self, height):
        tracker.settle_move_requests(self.db, self.db, height, MINED)

    def request(self, txid):
        return self.db.one('SELECT * FROM civic_move_requests WHERE txid = ?', (txid,))

    def status(self, txid):
        row = self.request(txid)
        return row['status'] if row else None

    def civic(self, userid):
        return self.db.one('SELECT public_addr FROM civic_wallet WHERE user_id = ?', (userid,))['public_addr']


class OpeningRequests(MoveTestCase):
    def test_a_valid_request_opens_pending_with_a_feed_row(self):
        ada, old, new = self.mover()
        txid = self.request_move(old, new, note='  New phone, old one lost.  ')
        row = self.request(txid)
        self.assertEqual((row['status'], row['user_id'], row['old_address'], row['new_address']), ('pending', ada, old.address, new.address))
        self.assertEqual((row['opened_height'], row['note']), (H, 'New phone, old one lost.'))
        self.assertEqual(row['opened_at'], tracker.utc_naive(MINED).isoformat(sep=' '))
        feed = self.feed('MV', txid=txid)
        self.assertEqual(len(feed), 1)
        self.assertEqual((feed[0]['address'], feed[0]['userid'], feed[0]['blockid']), (new.address, ada, H))
        self.assertEqual(feed[0]['message'], f'Move requested: {old.address} -> {new.address}')
        # Nothing moves yet.
        self.assertEqual(self.civic(ada), old.address)

    def test_a_bare_request_is_read_like_the_apps_wrapped_one(self):
        ada, old, new = self.mover()
        txid = self.publish(self.document(old, new, wrap=False), new.address)
        self.assertEqual(self.status(txid), 'pending')

    def test_a_request_seen_again_is_recorded_once(self):
        ada, old, new = self.mover()
        reference = cid(99)
        self.ipfs[reference] = self.document(old, new)
        funding = self.txid()
        self.chain[funding] = {'vout': [{'value': 1, 'scriptPubKey': {'asm': 'OP_DUP', 'address': new.address}}]}
        transaction = {'txid': self.txid(), 'vin': [{'txid': funding, 'vout': 0}],
                       'vout': [{'value': 0.99, 'scriptPubKey': {'asm': 'OP_DUP', 'address': new.address}},
                                {'value': 0, 'scriptPubKey': {'asm': 'OP_RETURN ' + f'MV_{reference}'.encode().hex()}}]}
        for _ in range(2):
            tracker.process_transaction(self.db, self.db, transaction, H, MINED, 'blockhash')
        self.assertEqual(len(self.db.all('SELECT * FROM civic_move_requests')), 1)
        self.assertEqual(self.status(transaction['txid']), 'pending')

    def assertIgnored(self, txid, words):
        self.assertIsNone(self.request(txid))
        self.assertEqual(self.feed('MV', txid=txid), [])
        self.assertIn(words, ' '.join(self.logs.output))

    def publish_ignored(self, document, sender, words, **kwargs):
        with self.assertLogs(tracker.logger, 'WARNING') as self.logs:
            txid = self.publish(document, sender, **kwargs)
        self.assertIgnored(txid, words)

    def test_a_bad_signature_of_the_old_address_is_ignored(self):
        ada, old, new = self.mover()
        other = Key('someone')
        message = tracker.civic_move_message(old.address, new.address, 1795200000)
        self.publish_ignored(self.document(old, new, sig_old=other.sign(message)), new.address, 'signature of the old address')

    def test_a_bad_signature_of_the_new_address_is_ignored(self):
        ada, old, new = self.mover()
        message = tracker.civic_move_message(old.address, new.address, 1795200000)
        self.publish_ignored(self.document(old, new, sig_new=old.sign(message)), new.address, 'signature of the new address')

    def test_signatures_over_other_words_are_ignored(self):
        ada, old, new = self.mover()
        message = tracker.civic_move_message(old.address, new.address, 1795200001)
        self.publish_ignored(self.document(old, new, sig_old=old.sign(message), sig_new=new.sign(message)), new.address, 'does not verify')

    def test_a_request_sent_from_any_other_address_is_ignored(self):
        ada, old, new = self.mover()
        # Whoever else holds the old key cannot send it, nor can a third party re-send it.
        # (The old address is an account's address, so its record is not even read.)
        self.publish_ignored(self.document(old, new), old.address, 'could become a civic address')
        self.publish_ignored(self.document(old, new), Key('stranger').address, 'not from the new address')
        # Coins merely paid to the new address prove nothing.
        self.publish_ignored(self.document(old, new), old.address, 'could become a civic address', change_to=new.address)

    def test_the_old_address_must_be_the_current_civic_address(self):
        hd = Key('ada-hd')
        ada, old, new = self.mover(hd=[hd.address])
        self.publish_ignored(self.document(hd, new), new.address, 'not the current civic address')
        nobody = Key('nobody')
        self.publish_ignored(self.document(nobody, new), new.address, 'not the current civic address')

    def test_the_new_address_must_not_belong_to_another_account(self):
        ada, old, new = self.mover()
        taken = Key('taken')
        self.user(taken.address)
        # Refused before the record is read: the sender is another account's address.
        self.publish_ignored(self.document(old, taken), taken.address, 'could become a civic address')

        on_citizen_record = Key('claimed')
        self.user(Key('bob').address, citizen_address=on_citizen_record.address)
        self.publish_ignored(self.document(old, on_citizen_record), on_citizen_record.address, 'could become a civic address')
        # The rule itself, as it is checked again when a request applies.
        self.assertIn('belongs to another account', tracker.move_destination_problem(self.db, taken.address, ada))

    def test_the_new_address_must_not_be_a_web_wallet_address_even_of_the_same_account(self):
        hd = Key('ada-hd')
        ada, old, new = self.mover(hd=[hd.address])
        self.publish_ignored(self.document(old, hd), hd.address, 'could become a civic address')
        self.assertIn('web wallet', tracker.move_destination_problem(self.db, hd.address, ada))

    def test_the_new_address_must_not_be_retired(self):
        ada, old, new = self.mover()
        self.db.insert('retired_addresses', address=new.address, reason='key exposed')
        self.publish_ignored(self.document(old, new), new.address, 'could become a civic address')
        self.assertIn('is retired', tracker.move_destination_problem(self.db, new.address, ada))

    def test_records_of_the_wrong_shape_are_ignored(self):
        ada, old, new = self.mover()
        cases = [
            (self.document(old, new, type='civic-moved'), 'not a civic move'),
            (self.document(old, new, version=2), 'not a civic move'),
            (self.document(old, new, version=True), 'not a civic move'),
            (self.document(old, new, t='1795200000'), 'addresses or time'),
            (self.document(old, new, t=True), 'addresses or time'),
            (self.document(old, new, note='x' * 201), 'note'),
            (self.document(old, new, note=42), 'note'),
            (self.document(old, new, sig_old=''), 'signatures'),
            (['not', 'an', 'object'], 'not a JSON object'),
        ]
        for document, words in cases:
            self.publish_ignored(document, new.address, words)
        self.publish_ignored(None, new.address, 'could not be read')  # not on IPFS, or not JSON

    def test_the_same_address_twice_is_ignored(self):
        ada, old, new = self.mover()
        # Sent from an account's address, so refused before its record is read.
        self.publish_ignored(self.document(old, old), old.address, 'could become a civic address')


class RetiredOldAddress(MoveTestCase):
    """
    A retired address cannot act, but its account must still be able to move
    away from it: the new address sends the request, and citizens decide.
    """

    def test_a_theft_victim_can_move_away_from_their_retired_civic_address(self):
        (first, _), (second, _) = self.citizens(2)
        ada, old, new = self.mover()
        self.db.insert('retired_addresses', address=old.address, user_id=ada, reason='key stolen')
        txid = self.request_move(old, new)
        self.assertEqual(self.status(txid), 'pending')
        self.vote(first, txid)
        self.vote(second, txid)
        self.settle(H + W)
        self.assertEqual(self.status(txid), 'applied')
        self.assertEqual(self.civic(ada), new.address)
        # The earlier retirement and its reason stay as they were.
        self.assertEqual(self.db.one('SELECT reason FROM retired_addresses WHERE address = ?', (old.address,))['reason'], 'key stolen')

    def test_a_retirement_with_no_account_named_is_accepted_for_the_civic_owner(self):
        ada, old, new = self.mover()
        self.db.insert('retired_addresses', address=old.address, reason='key exposed')
        self.assertEqual(self.status(self.request_move(old, new)), 'pending')

    def test_an_address_retired_as_another_accounts_address_cannot_be_moved(self):
        ada, old, new = self.mover()
        bob = self.user(Key('bob').address)
        self.db.insert('retired_addresses', address=old.address, user_id=bob, reason='key stolen')
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            txid = self.request_move(old, new)
        self.assertIsNone(self.request(txid))
        self.assertIn("another account's address", ' '.join(logs.output))

    def test_an_address_another_account_moved_away_from_cannot_be_moved(self):
        ada, old, new = self.mover()
        bob = self.user(Key('bob').address)
        self.db.insert('civic_wallet_migrations', user_id=bob, old_address=old.address, new_address=Key('bob').address,
                       status='confirmed', migration_txid='c' * 64)
        with self.assertLogs(tracker.logger, 'WARNING'):
            txid = self.request_move(old, new)
        self.assertIsNone(self.request(txid))


class Contested(MoveTestCase):
    def test_a_second_request_for_the_same_account_makes_both_contested(self):
        ada, old, new = self.mover()
        thief = Key('thief-new')
        with self.assertLogs(tracker.logger, 'WARNING'):
            first = self.request_move(old, new)
            second = self.request_move(old, thief, height=H + 5)
        self.assertEqual((self.status(first), self.status(second)), ('contested', 'contested'))

    def test_the_same_move_published_again_leaves_the_open_request_alone(self):
        ada, old, new = self.mover()
        first = self.request_move(old, new)
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            again = self.request_move(old, new, height=H + 5, t=1795200100)
        self.assertEqual(self.status(first), 'pending')
        self.assertIsNone(self.request(again))
        self.assertIn('same move', ' '.join(logs.output))

    def test_requests_of_other_accounts_do_not_contest_each_other(self):
        ada, ada_old, ada_new = self.mover('ada')
        bob, bob_old, bob_new = self.mover('bob')
        self.assertEqual(self.status(self.request_move(ada_old, ada_new)), 'pending')
        self.assertEqual(self.status(self.request_move(bob_old, bob_new)), 'pending')

    def test_the_contested_side_with_more_approvals_applies_and_the_rival_is_rejected(self):
        (c1, _), (c2, _), (c3, _), (c4, _) = self.citizens(4)
        ada, old, new = self.mover()
        thief = Key('thief-new')
        with self.assertLogs(tracker.logger, 'WARNING'):
            mine = self.request_move(old, new)
            theirs = self.request_move(old, thief)
        for voter in (c1, c2, c3):
            self.vote(voter, mine)
        self.vote(c4, theirs)
        self.vote(c1, theirs, approve=False)  # c1 also objects to the rival: a separate request, so it counts there
        self.settle(H + W)
        self.assertEqual((self.status(mine), self.status(theirs)), ('applied', 'rejected'))
        self.assertEqual(self.civic(ada), new.address)

    def test_a_tie_between_contested_requests_applies_neither(self):
        (c1, _), (c2, _), (c3, _), (c4, _) = self.citizens(4)
        ada, old, new = self.mover()
        thief = Key('thief-new')
        with self.assertLogs(tracker.logger, 'WARNING'):
            mine = self.request_move(old, new)
            theirs = self.request_move(old, thief)
        for voter in (c1, c2):
            self.vote(voter, mine)
        for voter in (c3, c4):
            self.vote(voter, theirs)
        self.settle(H + W)
        self.assertEqual((self.status(mine), self.status(theirs)), ('contested', 'contested'))
        self.assertEqual(self.civic(ada), old.address)


class Votes(MoveTestCase):
    def setUp(self):
        super().setUp()
        self.ada, self.old, self.new = self.mover()
        self.txid_ = self.request_move(self.old, self.new)

    def votes(self):
        return self.db.all('SELECT * FROM civic_move_votes ORDER BY id')

    def test_an_approval_and_an_objection_are_recorded_with_feed_rows(self):
        (c1, u1), (c2, u2) = self.citizens(2)
        approval = self.vote(c1, self.txid_)
        objection = self.vote(c2, self.txid_, approve=False)
        rows = self.votes()
        self.assertEqual([(r['voter_user_id'], r['approve'], r['txid']) for r in rows], [(u1, 1, approval), (u2, 0, objection)])
        self.assertEqual(self.feed('MA', txid=approval)[0]['message'], self.txid_)
        self.assertEqual(self.feed('MX', txid=objection)[0]['userid'], u2)
        self.assertEqual(self.feed('MA', txid=approval)[0]['blockid'], H + 1)

    def test_each_citizen_counts_once_and_their_latest_record_wins(self):
        (c1, u1), = self.citizens(1)
        self.vote(c1, self.txid_, height=H + 1)
        self.vote(c1, self.txid_, height=H + 2)
        latest = self.vote(c1, self.txid_, approve=False, height=H + 3)
        rows = self.votes()
        self.assertEqual(len(rows), 1)
        self.assertEqual((rows[0]['approve'], rows[0]['txid'], rows[0]['height']), (0, latest, H + 3))
        self.assertEqual(tracker.counted_move_votes(self.db, self.request(self.txid_)), (0, 1))
        # Every record stays in the public history.
        self.assertEqual(len(self.feed('MA')) + len(self.feed('MX')), 3)

    def test_an_earlier_record_seen_again_does_not_replace_a_later_one(self):
        (c1, _), = self.citizens(1)
        earlier = self.vote(c1, self.txid_, height=H + 1)
        later = self.vote(c1, self.txid_, approve=False, height=H + 5)
        tracker.analyze_embedded_data(self.db, self.db, f'MA_{self.txid_}', c1, earlier, H + 1, MINED, 'blockhash')
        self.assertEqual((self.votes()[0]['txid'], self.votes()[0]['approve']), (later, 0))

    def assertNotCounted(self, address, words, approve=True):
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.vote(address, self.txid_, approve=approve)
        self.assertEqual(self.votes(), [])
        self.assertEqual(self.feed('MA') + self.feed('MX'), [])
        self.assertIn(words, ' '.join(logs.output))

    def test_votes_from_non_citizens_do_not_count(self):
        self.user(A('resident'))
        self.assertNotCounted(A('resident'), 'not a citizen')

    def test_a_citizen_who_became_one_later_did_not_count_before(self):
        self.user(A('late'), citizen=True, ct_block=H + 100)
        self.assertNotCounted(A('late'), 'not a citizen')

    def test_the_subject_cannot_vote_on_their_own_move(self):
        self.db.conn.execute('UPDATE profile SET citizen = 1 WHERE userid = ?', (self.ada,))
        self.db.conn.commit()
        self.assertNotCounted(self.old.address, 'own move')

    def test_votes_from_an_address_other_than_the_civic_one_do_not_count(self):
        self.user(A('carol'), citizen=True, ct_block=10, hd=[A('carolhd')])
        self.assertNotCounted(A('carolhd'), 'not the current civic address')

    def test_votes_from_retired_addresses_are_dropped(self):
        (c1, u1), = self.citizens(1)
        self.db.insert('retired_addresses', address=c1, user_id=u1)
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.vote(c1, self.txid_)
        self.assertEqual(self.votes(), [])
        self.assertIn('retired address', ' '.join(logs.output))

    def test_votes_on_unknown_or_closed_requests_or_malformed_references_do_not_count(self):
        (c1, _), = self.citizens(1)
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.vote(c1, 'e' * 64)
            self.record(f'MA_{self.txid_[:-1]}F', c1)  # transaction ids are lower-case hex
            self.record(f'MA_{self.txid_}x', c1)
            self.record('MA_QmSomethingElse', c1)
        self.assertEqual(self.votes(), [])
        self.assertIn('no move request', ' '.join(logs.output))
        self.assertIn('not a transaction id', ' '.join(logs.output))
        for status in ('applied', 'rejected', 'expired'):
            self.db.conn.execute('UPDATE civic_move_requests SET status = ?', (status,))
            self.db.conn.commit()
            self.assertNotCounted(c1, f'the request is {status}')

    def test_a_vote_whose_address_is_retired_later_stops_counting(self):
        (c1, u1), (c2, _) = self.citizens(2)
        self.vote(c1, self.txid_)
        self.vote(c2, self.txid_)
        self.db.insert('retired_addresses', address=c1, user_id=u1, reason='key stolen')
        self.assertEqual(tracker.counted_move_votes(self.db, self.request(self.txid_)), (1, 0))
        self.settle(H + W)
        self.assertEqual(self.status(self.txid_), 'pending')


class Applying(MoveTestCase):
    def test_a_request_read_late_from_the_queue_gets_the_whole_window_from_then(self):
        # Review: a request kept unreadable on IPFS for longer than the window,
        # then made readable, must not open with its window already over.
        (c1, _), (c2, _) = self.citizens(2)
        ada, old, new = self.mover()
        reference = cid(77)
        self.ipfs[reference] = self.document(old, new)
        funding = self.txid()
        self.chain[funding] = {'vout': [{'value': 1, 'scriptPubKey': {'asm': 'OP_DUP', 'address': new.address}}]}
        transaction = {'txid': self.txid(), 'vin': [{'txid': funding, 'vout': 0}],
                       'vout': [{'value': 0.99, 'scriptPubKey': {'asm': 'OP_DUP', 'address': new.address}},
                                {'value': 0, 'scriptPubKey': {'asm': 'OP_RETURN ' + f'MV_{reference}'.encode().hex()}}]}
        late = H + 2 * W  # the height being processed when its document is finally read
        tracker.process_transaction(self.db, self.db, transaction, H, MINED, 'blockhash', queued=True, processing_height=late)
        txid = transaction['txid']
        self.assertEqual(self.request(txid)['opened_height'], late)
        self.vote(c1, txid, height=late + 1)
        self.vote(c2, txid, height=late + 1)
        self.settle(late + W - 1)
        self.assertEqual(self.status(txid), 'pending')
        self.settle(late + W)
        self.assertEqual(self.status(txid), 'applied')

    def test_k_approvals_after_the_window_apply_the_move(self):
        (c1, _), (c2, _) = self.citizens(2)
        ada, old, new = self.mover()
        self.db.insert('hd_wallet', user_id=ada, public_addr=A('adaweb'))
        txid = self.request_move(old, new)
        self.vote(c1, txid)
        self.vote(c2, txid)

        self.settle(H + W - 1)  # the window has not passed
        self.assertEqual(self.status(txid), 'pending')
        self.assertEqual(self.civic(ada), old.address)

        before = datetime.now(timezone.utc).replace(tzinfo=None, microsecond=0)
        self.settle(H + W)
        row = self.request(txid)
        self.assertEqual((row['status'], row['applied_height']), ('applied', H + W))
        wallet = self.db.one('SELECT * FROM civic_wallet WHERE user_id = ?', (ada,))
        self.assertEqual((wallet['public_addr'], wallet['encrypted_seed']), (new.address, 'UNSET'))
        self.assertEqual(self.db.one('SELECT public_address FROM citizen WHERE userid = ?', (ada,))['public_address'], new.address)
        retired = self.db.one('SELECT * FROM retired_addresses WHERE address = ?', (old.address,))
        self.assertEqual((retired['user_id'], retired['reason']), (ada, 'moved'))
        migration = self.db.one('SELECT * FROM civic_wallet_migrations WHERE user_id = ?', (ada,))
        self.assertEqual((migration['old_address'], migration['new_address'], migration['migration_txid'], migration['status']),
                         (old.address, new.address, txid, 'confirmed'))
        applied = self.feed('MV', txid=txid, address=old.address)
        self.assertEqual(len(applied), 1)
        self.assertEqual((applied[0]['userid'], applied[0]['blockid'], applied[0]['message']),
                         (ada, H + W, f'Move applied: {old.address} -> {new.address}'))
        profile = self.profile(ada)
        self.assertEqual((profile['wallet_open'], profile['civic_wallet_open']), (0, 0))
        # Every app token and web session of the account ends.
        self.assertEqual(self.db.all('SELECT * FROM personal_access_tokens WHERE tokenable_id = ?', (ada,)), [])
        user = self.db.one('SELECT * FROM users WHERE id = ?', (ada,))
        self.assertGreaterEqual(datetime.fromisoformat(user['session_epoch']), before)
        self.assertEqual(len(user['remember_token']), 60)
        # Other accounts keep theirs.
        self.assertEqual(len(self.db.all('SELECT * FROM personal_access_tokens')), 2)
        # The old address now acts for nobody, the new one for the account.
        self.assertIsNone(tracker.get_user_by_address(self.db, old.address))
        self.assertEqual(tracker.get_user_by_address(self.db, new.address), ada)

    def test_fewer_than_k_approvals_do_not_apply(self):
        (c1, _), = self.citizens(1)
        ada, old, new = self.mover()
        txid = self.request_move(old, new)
        self.vote(c1, txid)
        self.settle(H + W + 100)
        self.assertEqual(self.status(txid), 'pending')

    def test_k_follows_the_endorsement_threshold(self):
        voters = self.citizens(30)  # 10% of 30 citizens: 3 approvals needed
        ada, old, new = self.mover()
        txid = self.request_move(old, new)
        self.assertEqual(tracker.endorsements_required(self.db), 3)
        for address, _ in voters[:2]:
            self.vote(address, txid)
        self.settle(H + W)
        self.assertEqual(self.status(txid), 'pending')
        self.vote(voters[2][0], txid, height=H + W + 1)
        self.settle(H + W + 1)
        self.assertEqual(self.status(txid), 'applied')

    def test_approvals_must_outnumber_objections(self):
        voters = self.citizens(5)
        ada, old, new = self.mover()
        txid = self.request_move(old, new)
        for address, _ in voters[:2]:
            self.vote(address, txid)
        for address, _ in voters[2:4]:
            self.vote(address, txid, approve=False)
        self.settle(H + W)
        self.assertEqual(self.status(txid), 'pending')
        self.vote(voters[4][0], txid, height=H + W + 3)
        self.settle(H + W + 3)
        self.assertEqual(self.status(txid), 'applied')

    def test_requests_expire_after_thirty_sols(self):
        (c1, _), (c2, _) = self.citizens(2)
        ada, old, new = self.mover()
        txid = self.request_move(old, new)
        self.vote(c1, txid)
        self.settle(H + EXPIRY - 1)
        self.assertEqual(self.status(txid), 'pending')
        self.settle(H + EXPIRY)
        self.assertEqual(self.status(txid), 'expired')
        with self.assertLogs(tracker.logger, 'WARNING'):
            self.vote(c2, txid, height=H + EXPIRY + 1)
        self.settle(H + EXPIRY + 1)
        self.assertEqual(self.status(txid), 'expired')
        self.assertEqual(self.civic(ada), old.address)

    def test_a_request_is_rejected_when_the_new_address_was_taken_meanwhile(self):
        (c1, _), (c2, _) = self.citizens(2)
        ada, old, new = self.mover()
        txid = self.request_move(old, new)
        self.vote(c1, txid)
        self.vote(c2, txid)
        self.user(None, citizen_address=new.address)  # e.g. signed in with the new key before the move applied
        with self.assertLogs(tracker.logger, 'WARNING'):
            self.settle(H + W)
        self.assertEqual(self.status(txid), 'rejected')
        self.assertEqual(self.civic(ada), old.address)
        self.assertEqual(len(self.db.all('SELECT * FROM personal_access_tokens WHERE tokenable_id = ?', (ada,))), 1)

    def test_a_request_is_rejected_when_the_civic_address_changed_meanwhile(self):
        (c1, _), (c2, _) = self.citizens(2)
        ada, old, new = self.mover()
        txid = self.request_move(old, new)
        self.vote(c1, txid)
        self.vote(c2, txid)
        self.db.conn.execute('UPDATE civic_wallet SET public_addr = ? WHERE user_id = ?', (A('elsewhere'), ada))
        self.db.conn.commit()
        with self.assertLogs(tracker.logger, 'WARNING'):
            self.settle(H + W)
        self.assertEqual(self.status(txid), 'rejected')

    def test_a_request_for_an_old_address_moved_from_already_is_ignored(self):
        (c1, _), (c2, _) = self.citizens(2)
        ada, old, new = self.mover()
        txid = self.request_move(old, new)
        self.vote(c1, txid)
        self.vote(c2, txid)
        self.settle(H + W)
        with self.assertLogs(tracker.logger, 'WARNING'):
            again = self.request_move(old, Key('ada-third'), height=H + W + 10)
        self.assertIsNone(self.request(again))

    def test_a_failure_while_applying_leaves_nothing_half_done(self):
        (c1, _), (c2, _) = self.citizens(2)
        ada, old, new = self.mover()
        txid = self.request_move(old, new)
        self.vote(c1, txid)
        self.vote(c2, txid)
        saved = tracker.end_account_sessions, tracker.get_txs

        def fail(cur, userid):
            raise RuntimeError('lost the connection')

        tracker.end_account_sessions, tracker.get_txs = fail, (lambda block_hash: [])
        try:
            with self.assertLogs(tracker.logger, 'ERROR'):
                tracker.process_block_transactions(self.db, self.db, 'blockhash', H + W, MINED)
        finally:
            tracker.end_account_sessions, tracker.get_txs = saved
        self.db.commit()  # a later record's commit must not write half a move
        self.assertEqual(self.status(txid), 'pending')
        self.assertEqual(self.civic(ada), old.address)
        self.assertEqual(self.db.all('SELECT * FROM civic_wallet_migrations'), [])
        self.assertIsNone(self.db.one('SELECT 1 FROM retired_addresses WHERE address = ?', (old.address,)))
        # The next block applies it.
        self.settle(H + W + 1)
        self.assertEqual(self.status(txid), 'applied')

    def test_the_block_loop_settles_requests_after_its_transactions(self):
        (c1, _), (c2, _) = self.citizens(2)
        ada, old, new = self.mover()
        txid = self.request_move(old, new)
        self.vote(c1, txid)
        self.vote(c2, txid)
        saved = tracker.get_txs
        tracker.get_txs = lambda block_hash: []
        try:
            tracker.process_block_transactions(self.db, self.db, 'blockhash', H + W, MINED)
        finally:
            tracker.get_txs = saved
        self.assertEqual(self.status(txid), 'applied')


class OwnersMoveMadeInTheDatabaseFirst(MoveTestCase):
    """
    Rule 6: the account already uses `new`, moved there in the database with a
    confirmed civic_wallet_migrations row that no transaction confirms yet.
    """

    def setUp(self):
        super().setUp()
        self.old, self.new = Key('owner-old'), Key('owner-new')
        self.owner = self.user(self.new.address, citizen=True, ct_block=10)
        self.db.insert('civic_wallet_migrations', user_id=self.owner, old_address=self.old.address, new_address=self.new.address,
                       status='confirmed', confirmed_at='2026-11-30 10:00:00')

    def test_the_request_is_valid_and_applying_only_attaches_the_txid_and_writes_the_feed_row(self):
        (c1, _), (c2, _) = self.citizens(2)
        # The old address is retired by that very migration, and that is fine.
        self.assertTrue(tracker.is_retired_address(self.db, self.old.address))
        txid = self.request_move(self.old, self.new)
        self.assertEqual(self.status(txid), 'pending')
        self.vote(c1, txid)
        self.vote(c2, txid)
        self.settle(H + W)
        self.assertEqual(self.status(txid), 'applied')
        migrations = self.db.all('SELECT * FROM civic_wallet_migrations WHERE user_id = ?', (self.owner,))
        self.assertEqual(len(migrations), 1)
        self.assertEqual(migrations[0]['migration_txid'], txid)
        self.assertEqual(len(self.feed('MV', txid=txid, address=self.old.address)), 1)
        # Nothing else changes: same wallet, same seed, sessions kept.
        wallet = self.db.one('SELECT * FROM civic_wallet WHERE user_id = ?', (self.owner,))
        self.assertEqual((wallet['public_addr'], wallet['encrypted_seed']), (self.new.address, 'seed'))
        self.assertEqual(len(self.db.all('SELECT * FROM personal_access_tokens WHERE tokenable_id = ?', (self.owner,))), 1)
        self.assertIsNone(self.db.one('SELECT session_epoch FROM users WHERE id = ?', (self.owner,))['session_epoch'])
        self.assertIsNone(self.db.one('SELECT 1 FROM retired_addresses WHERE address = ?', (self.old.address,)))

    def test_a_migration_already_confirmed_by_a_transaction_does_not_qualify(self):
        self.db.conn.execute('UPDATE civic_wallet_migrations SET migration_txid = ?', ('d' * 64,))
        self.db.conn.commit()
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            txid = self.request_move(self.old, self.new)
        self.assertIsNone(self.request(txid))
        self.assertIn('could become a civic address', ' '.join(logs.output))

    def test_an_unconfirmed_migration_does_not_qualify(self):
        self.db.conn.execute("UPDATE civic_wallet_migrations SET status = 'pending'")
        self.db.conn.commit()
        with self.assertLogs(tracker.logger, 'WARNING'):
            txid = self.request_move(self.old, self.new)
        self.assertIsNone(self.request(txid))

    def test_the_owner_cannot_vote_on_their_own_move(self):
        txid = self.request_move(self.old, self.new)
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.vote(self.new.address, txid)
        self.assertIn('own move', ' '.join(logs.output))


if __name__ == '__main__':
    unittest.main()
