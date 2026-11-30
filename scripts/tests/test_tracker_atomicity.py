"""
A block is written as one transaction with its feed_log row, a record that
fails is undone on its own, processing a block again (by hand) changes
nothing twice and does not move feed_log, and only one tracker runs.

Run from the repository root:
    python3 -m unittest discover -s scripts/tests -v
"""
import os
import sys
import unittest

sys.path.insert(0, os.path.dirname(__file__))
sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))

from test_tracker_failures import FailureTestCase  # noqa: E402
from test_tracker_rules import A, tracker  # noqa: E402

PROPOSAL_CID = 'Qmaow2cUCwQoYmKM37cgXLCFAtJFXz7h2xSrKCQDt6nrxw'


@unittest.skipIf(tracker is None, 'tracker dependencies not installed')
class OneTransactionPerBlock(FailureTestCase):
    def step(self, height=100):
        tracker.load_next_block = lambda cur: tracker.Block(self.fake_node('getblock', f'{height:064x}'))
        return tracker.tracker_step(self.db, self.db, tracker.LoopState())

    def test_each_turn_reads_in_a_fresh_transaction(self):
        # The connection does not autocommit: without this, an idle turn's
        # reads would pin a snapshot of the registry until the next block.
        calls = []
        execute, rollback = self.db.execute, self.db.rollback
        self.db.execute = lambda query, params=(): (calls.append('execute'), execute(query, params))[1]
        self.db.rollback = lambda: (calls.append('rollback'), rollback())[1]
        tracker.load_next_block = lambda cur: (cur.execute('SELECT 1'), None)[1]
        with self.assertLogs(tracker.logger, 'INFO'):
            tracker.tracker_step(self.db, self.db, tracker.LoopState())
        self.assertEqual(calls[0], 'rollback')

    def test_a_block_that_fails_after_some_records_keeps_none_of_them(self):
        self.user(A('poster'))
        self.ipfs['QmPost'] = {'data': {'post': 'Hello'}}
        self.send('SP_QmPost', A('poster'))
        _, funding = self.send('SP_QmPost', A('poster'))
        # The second record's input cannot be looked up once the first is written.
        def flaky(txid):
            if txid == funding and self.feed('SP'):
                raise tracker.ChainReadError('the node went away')
            return self.lookup(txid)
        tracker.get_tx_details = flaky
        with self.assertLogs(tracker.logger, 'ERROR'):
            self.step()
        self.assertEqual(self.feed('SP'), [])
        self.assertEqual(self.feed_log(), [])

    def test_a_failure_while_recording_the_block_keeps_none_of_its_records(self):
        self.user(A('poster'))
        self.ipfs['QmPost'] = {'data': {'post': 'Hello'}}
        self.send('SP_QmPost', A('poster'))
        saved = tracker.record_tracker_state

        def fail(cur, block):
            raise tracker.ChainReadError('settled block could not be read')
        tracker.record_tracker_state = fail
        try:
            with self.assertLogs(tracker.logger, 'ERROR'):
                self.step()
        finally:
            tracker.record_tracker_state = saved
        self.assertEqual(self.feed('SP'), [])
        self.assertEqual(self.feed_log(), [])
        self.step()
        self.assertEqual(len(self.feed('SP')), 1)
        self.assertEqual([row['block'] for row in self.feed_log()], [100])

    def test_a_record_that_fails_halfway_is_undone_and_the_others_stand(self):
        author = self.user(A('author'), citizen=True, ct_block=10)
        self.ipfs[PROPOSAL_CID] = {'data': {'title': 'Water', 'description': 'Text', 'category': 'poll'}}
        self.ipfs['QmPost'] = {'data': {'post': 'Hello'}}
        self.send(f'PR_{PROPOSAL_CID}', A('author'))
        self.send('SP_QmPost', A('author'))
        saved = tracker.proposal_lifecycle

        def fail(tier, mined):
            raise ValueError('the proposal row could not be written')
        tracker.proposal_lifecycle = fail  # fails after the forum thread was written
        try:
            with self.assertLogs(tracker.logger, 'ERROR') as logs:
                self.process_block()
        finally:
            tracker.proposal_lifecycle = saved
        self.assertIn('skipped', ' '.join(logs.output))
        self.assertEqual(self.db.all('SELECT * FROM forum_threads'), [])
        self.assertEqual(self.db.all('SELECT * FROM proposals'), [])
        self.assertEqual(self.feed('PR'), [])
        self.assertEqual(len(self.feed('SP', userid=author)), 1)
        self.assertEqual([row['block'] for row in self.feed_log()], [100])


@unittest.skipIf(tracker is None, 'tracker dependencies not installed')
class ProcessingByHand(FailureTestCase):
    def setUp(self):
        super().setUp()
        self.saved_specific = tracker.get_specific_block_details
        tracker.get_specific_block_details = lambda cur, height: tracker.Block(self.fake_node('getblock', f'{height:064x}'))

    def tearDown(self):
        tracker.get_specific_block_details = self.saved_specific
        super().tearDown()

    def test_a_block_processed_by_hand_does_not_move_feed_log(self):
        self.user(A('poster'))
        self.ipfs['QmPost'] = {'data': {'post': 'Hello'}}
        self.send('SP_QmPost', A('poster'))
        self.db.insert('feed_log', block=50, hash='h50')
        tracker.process_block_by_hand(self.db, self.db, 100)
        self.assertEqual(len(self.feed('SP')), 1)
        self.assertEqual([row['block'] for row in self.feed_log()], [50])
        self.assertEqual(self.db.all('SELECT * FROM tracker_state'), [])

    def test_processing_a_block_again_counts_nothing_twice(self):
        ada = self.user(A('ada'))
        author = self.user(A('author'), citizen=True, ct_block=10)
        self.ipfs['QmApp'] = {'data': {'firstName': 'Ada', 'lastName': 'Vance', 'photo': 'https://ipfs.marscoin.org/ipfs/QmPhotoaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'video': 'https://ipfs.marscoin.org/ipfs/QmVideoaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'}}
        self.ipfs[PROPOSAL_CID] = {'data': {'title': 'Water', 'description': 'Text', 'category': 'poll'}}
        self.send('GP_QmApp', A('ada'))
        self.send(f'PR_{PROPOSAL_CID}', A('author'))
        self.process_block()
        tracker.process_block_by_hand(self.db, self.db, 100)
        tracker.process_block_by_hand(self.db, self.db, 100)
        self.assertEqual(len(self.feed('GP', userid=ada)), 1)
        self.assertEqual(self.db.one('SELECT general_public_count FROM population WHERE block = 100')['general_public_count'], 1)
        self.assertEqual(len(self.db.all('SELECT * FROM forum_threads WHERE author_id = ?', (author,))), 1)
        self.assertEqual(len(self.db.all('SELECT * FROM proposals')), 1)


class FakeLockCursor:
    def __init__(self, acquired):
        self.acquired = acquired
        self.queries = []

    def execute(self, query, params=()):
        self.queries.append((query, params))

    def fetchone(self):
        return {'acquired': self.acquired}


@unittest.skipIf(tracker is None, 'tracker dependencies not installed')
class OneTracker(unittest.TestCase):
    def setUp(self):
        self.saved = tracker.db_connect
        self.closed = []

    def tearDown(self):
        tracker.db_connect = self.saved

    def connections(self, acquired):
        test = self

        class Connection:
            def close(self):
                test.closed.append(self)
        cursor = FakeLockCursor(acquired)
        tracker.db_connect = lambda: (Connection(), cursor)
        return cursor

    def test_the_tracker_takes_a_named_database_lock(self):
        cursor = self.connections(1)
        db, cur = tracker.connect_with_lock(wait=False)
        self.assertIs(cur, cursor)
        self.assertEqual(cursor.queries, [("SELECT GET_LOCK(%s, 0) AS acquired", (tracker.TRACKER_LOCK,))])

    def test_a_second_tracker_does_not_run(self):
        self.connections(0)
        with self.assertLogs(tracker.logger, 'CRITICAL') as logs:
            self.assertEqual(tracker.connect_with_lock(wait=False), (None, None))
        self.assertIn('Another tracker holds the database lock', ' '.join(logs.output))
        self.assertEqual(len(self.closed), 1)


if __name__ == '__main__':
    unittest.main()
