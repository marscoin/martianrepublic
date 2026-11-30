"""
Reorganizations: the tracker reads a block only once it is
TRACKER_CONFIRMATIONS deep, checks that it builds on the last block it
processed, and stops with a CRITICAL alert when it does not.

Run from the repository root:
    python3 -m unittest discover -s scripts/tests -v
"""
import os
import sys
import unittest

sys.path.insert(0, os.path.dirname(__file__))
sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))

from test_tracker_rules import TrackerTestCase, tracker  # noqa: E402


def h(height, branch='a'):
    return f'{branch}{height:063x}'


@unittest.skipIf(tracker is None, 'tracker dependencies not installed')
class Reorganizations(TrackerTestCase):
    def setUp(self):
        super().setUp()
        self.saved_node = (tracker.node_call, tracker.get_txs)
        tracker.node_call = self.fake_node
        tracker.get_txs = lambda block_hash: []
        self.active = {height: h(height) for height in range(1, 120)}  # the node's active chain
        self.tip = 105

    def tearDown(self):
        tracker.node_call, tracker.get_txs = self.saved_node
        super().tearDown()

    def fake_node(self, method, *args):
        if method == 'getblockcount':
            return self.tip
        if method == 'getblockhash':
            return self.active[int(args[0])]
        if method == 'getblock':
            height = next(n for n, block_hash in self.active.items() if block_hash == args[0])
            return {'height': height, 'hash': args[0], 'time': 1796000000 + 120 * height, 'mediantime': 1796000000 + 120 * height - 600,
                    'previousblockhash': self.active.get(height - 1), 'confirmations': self.tip - height + 1, 'tx': []}
        raise tracker.ChainReadError(method)

    def processed(self, *heights, branch='a'):
        for height in heights:
            self.db.insert('feed_log', block=height, hash=h(height, branch))

    def log(self):
        return [row['block'] for row in self.db.all('SELECT block FROM feed_log ORDER BY id')]

    def test_a_block_is_processed_only_once_it_has_the_confirmations(self):
        self.assertEqual(tracker.TRACKER_CONFIRMATIONS, 6)
        self.processed(99)
        self.tip = 104  # block 100 has 5 confirmations
        self.assertIsNone(tracker.load_next_block(self.db))
        self.tip = 105
        self.assertEqual(tracker.load_next_block(self.db).height, 100)

    def test_a_block_by_hand_is_refused_until_it_has_the_confirmations(self):
        with self.assertLogs(tracker.logger, 'ERROR'):
            self.assertIsNone(tracker.get_specific_block_details(self.db, 101))
        self.assertEqual(tracker.get_specific_block_details(self.db, 100).height, 100)

    def test_a_block_that_does_not_build_on_the_last_one_processed_stops_the_tracker(self):
        # The tracker processed 97-99 of a branch that lost from 99 on.
        self.processed(97, 98)
        self.processed(99, branch='b')
        with self.assertRaises(tracker.ChainReorganized) as raised:
            tracker.load_next_block(self.db)
        self.assertEqual((raised.exception.height, raised.exception.stored_hash), (100, h(99, 'b')))
        self.assertEqual(tracker.fork_height(self.db, 99), 98)

    def test_the_tracker_halts_with_one_critical_alert_and_resumes_once_recovered(self):
        self.processed(97, 98)
        self.processed(99, branch='b')
        state = tracker.LoopState()
        with self.assertLogs(tracker.logger, 'CRITICAL') as logs:
            delay = tracker.tracker_step(self.db, self.db, state)
        self.assertEqual(delay, tracker.REORG_RECHECK_SECONDS)
        alert = ' '.join(logs.output)
        self.assertIn('CHAIN REORGANIZATION at height 100', alert)
        self.assertIn('agree up to height 98', alert)
        self.assertIn('docs/TRACKER.md', alert)
        self.assertEqual(self.log(), [97, 98, 99])
        self.assertEqual(self.db.all('SELECT * FROM tracker_state'), [])

        # Still halted a few minutes later: no second alert yet, nothing processed.
        with self.assertNoLogs(tracker.logger, 'CRITICAL'):
            tracker.tracker_step(self.db, self.db, state)
        self.assertEqual(self.log(), [97, 98, 99])

        # The operator removes the rows of the lost branch (docs/TRACKER.md).
        self.db.conn.execute('DELETE FROM feed_log WHERE block >= 99')
        self.db.conn.commit()
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            tracker.tracker_step(self.db, self.db, state)
        self.assertIn('resumed', ' '.join(logs.output))
        self.assertEqual(self.log(), [97, 98, 99])
        self.assertEqual(self.db.one('SELECT block, hash FROM feed_log WHERE block = 99')['hash'], h(99))
        self.assertIsNone(state.halted)


if __name__ == '__main__':
    unittest.main()
