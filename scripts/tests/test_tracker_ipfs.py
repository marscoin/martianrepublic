"""
Reading records' documents from IPFS must never hold up the tracker: timeouts,
a size cap, a budget per block, a queue for what is over the budget, and the
tracker state the website reads before it decides a proposal.

Run from the repository root:
    python3 -m unittest discover -s scripts/tests -v
"""
import os
import sys
import unittest
from datetime import datetime, timezone

sys.path.insert(0, os.path.dirname(__file__))
sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))

from test_tracker_rules import MINED, A, TrackerTestCase, tracker  # noqa: E402

CID = 'Qmaow2cUCwQoYmKM37cgXLCFAtJFXz7h2xSrKCQDt6nrxw'


class FakeResponse:
    def __init__(self, status=200, chunks=(b'{}',), headers=None, clock=None, seconds_per_chunk=0):
        self.status_code = status
        self.chunks = chunks
        self.headers = headers or {}
        self.clock = clock
        self.seconds_per_chunk = seconds_per_chunk
        self.read = 0
        self.closed = False

    def iter_content(self, chunk_size=1):
        for chunk in self.chunks:
            if self.clock is not None:
                self.clock[0] += self.seconds_per_chunk
            self.read += len(chunk)
            yield chunk

    def close(self):
        self.closed = True


@unittest.skipIf(tracker is None, 'tracker dependencies not installed')
class Fetching(unittest.TestCase):
    """fetch_ipfs_data against a fake gateway."""

    def setUp(self):
        self.saved = (tracker.requests.get, tracker.time.monotonic)
        self.calls = []
        self.clock = [1000.0]
        tracker.time.monotonic = lambda: self.clock[0]

    def tearDown(self):
        tracker.requests.get, tracker.time.monotonic = self.saved
        tracker.reset_ipfs_state()

    def gateway(self, response=None, error=None):
        def get(url, **kwargs):
            self.calls.append((url, kwargs))
            if error:
                raise error
            return response
        tracker.requests.get = get

    def test_a_document_is_read_with_timeouts_as_a_stream(self):
        self.gateway(FakeResponse(chunks=(b'{"data": ', b'{"post": "hi"}}')))
        self.assertEqual(tracker.fetch_ipfs_data(CID), {'data': {'post': 'hi'}})
        url, kwargs = self.calls[0]
        self.assertEqual(url, 'https://ipfs.marscoin.org/ipfs/' + CID)
        self.assertTrue(kwargs['stream'])
        self.assertEqual(kwargs['timeout'], (tracker.IPFS_CONNECT_TIMEOUT, tracker.IPFS_READ_TIMEOUT))

    def test_a_document_larger_than_the_cap_is_invalid_and_not_read_to_the_end(self):
        response = FakeResponse(chunks=[b'x' * 8192] * 100)
        self.gateway(response)
        with self.assertLogs(tracker.logger, 'ERROR'):
            self.assertIsNone(tracker.fetch_ipfs_data(CID))
        self.assertLessEqual(response.read, tracker.IPFS_MAX_BYTES + 8192)
        self.assertTrue(response.closed)

    def test_a_declared_length_over_the_cap_is_invalid_before_reading(self):
        response = FakeResponse(chunks=[b'x'], headers={'Content-Length': str(tracker.IPFS_MAX_BYTES + 1)})
        self.gateway(response)
        with self.assertLogs(tracker.logger, 'ERROR'):
            self.assertIsNone(tracker.fetch_ipfs_data(CID))
        self.assertEqual(response.read, 0)

    def test_a_slow_trickle_is_cut_off_at_the_overall_deadline(self):
        self.gateway(FakeResponse(chunks=[b' '] * 1000, clock=self.clock, seconds_per_chunk=1))
        with self.assertRaises(tracker.IpfsUnavailable):
            tracker.fetch_ipfs_data(CID)

    def test_gateway_errors_and_timeouts_are_unavailable_not_invalid(self):
        for status in (403, 404, 410, 429, 502, 504):
            self.gateway(FakeResponse(status=status))
            with self.assertRaises(tracker.IpfsUnavailable):
                tracker.fetch_ipfs_data(CID)
        self.gateway(error=tracker.requests.Timeout())
        with self.assertRaises(tracker.IpfsUnavailable):
            tracker.fetch_ipfs_data(CID)
        self.gateway(error=tracker.requests.ConnectionError())
        with self.assertRaises(tracker.IpfsUnavailable):
            tracker.fetch_ipfs_data(CID)

    def test_documents_that_are_not_json_objects_are_invalid(self):
        for body in (b'not json', b'[1, 2]', b'"text"', b'\xff\xfe'):
            self.gateway(FakeResponse(chunks=(body,)))
            with self.assertLogs(tracker.logger, 'ERROR'):
                self.assertIsNone(tracker.fetch_ipfs_data(CID))

    def test_a_reference_that_is_not_a_cid_is_never_requested(self):
        self.gateway(FakeResponse())
        self.assertIsNone(tracker.fetch_ipfs_data('../../etc/passwd'))
        self.assertIsNone(tracker.fetch_ipfs_data('Qm' + 'x' * 200))
        self.assertEqual(self.calls, [])

    def test_a_cid_that_failed_is_not_requested_again_for_a_while(self):
        self.gateway(FakeResponse(status=504))
        with self.assertLogs(tracker.logger, 'WARNING'):
            for _ in range(2):
                with self.assertRaises(tracker.IpfsUnavailable):
                    tracker.ipfs_document(CID)
        self.assertEqual(len(self.calls), 1)
        self.clock[0] += tracker.IPFS_FAILED_SECONDS + 1
        with self.assertLogs(tracker.logger, 'ERROR'), self.assertRaises(tracker.IpfsUnavailable):
            tracker.ipfs_document(CID)
        self.assertEqual(len(self.calls), 2)

    def test_an_invalid_document_is_never_requested_again(self):
        self.gateway(FakeResponse(chunks=(b'not json',)))
        with self.assertLogs(tracker.logger, 'WARNING'):
            tracker.ipfs_document(CID)
            self.clock[0] += 10 ** 9
            tracker.ipfs_document(CID)
        self.assertEqual(len(self.calls), 1)


@unittest.skipIf(tracker is None, 'tracker dependencies not installed')
class BlockBudget(TrackerTestCase):
    """A block may spend only so much on IPFS; the rest waits in chain_record_queue."""

    def setUp(self):
        super().setUp()
        self.saved_limits = (tracker.IPFS_FETCHES_PER_BLOCK, tracker.IPFS_MOVE_FETCHES_PER_BLOCK, tracker.get_txs, tracker.node_call)
        tracker.IPFS_FETCHES_PER_BLOCK = 2
        tracker.IPFS_MOVE_FETCHES_PER_BLOCK = 1
        self.chain = {}
        tracker.get_tx_details = self.chain.get
        self.block = []
        tracker.get_txs = lambda block_hash: list(self.block)
        tracker.node_call = self.fake_node
        self.fetched = []
        documents = self.ipfs

        def fetch(cid):
            self.fetched.append(cid)
            return documents.get(cid)
        tracker.fetch_ipfs_data = fetch

    def tearDown(self):
        tracker.IPFS_FETCHES_PER_BLOCK, tracker.IPFS_MOVE_FETCHES_PER_BLOCK, tracker.get_txs, tracker.node_call = self.saved_limits
        super().tearDown()

    def fake_node(self, method, *args):
        if method == 'getblockheader':
            return {'hash': args[0], 'height': 100, 'time': int(MINED.timestamp()), 'mediantime': int(MINED.timestamp()) - 600,
                    'confirmations': 10}
        return None

    def send(self, record, sender):
        """A transaction carrying `record`, spending a coin of `sender`, in the block."""
        funding = self.txid()
        self.chain[funding] = {'vout': [{'value': 1, 'scriptPubKey': {'asm': 'OP_DUP', 'address': sender}}]}
        txid = self.txid()
        self.chain[txid] = {'txid': txid, 'vin': [{'txid': funding, 'vout': 0}],
                            'vout': [{'value': 0.9, 'scriptPubKey': {'asm': 'OP_DUP', 'address': sender}},
                                     {'value': 0, 'scriptPubKey': {'asm': 'OP_RETURN ' + record.encode().hex()}}]}
        self.block.append(txid)
        return txid

    def queue(self):
        return self.db.all('SELECT txid, record, reason, status FROM chain_record_queue ORDER BY id')

    def test_records_over_the_blocks_budget_are_queued_and_read_later(self):
        poster = self.user(A('poster'))
        sent = []
        for n in range(4):
            self.ipfs[f'QmPost{n}'] = {'data': {'post': f'post {n}'}}
            sent.append(self.send(f'SP_QmPost{n}', A('poster')))
        with self.assertLogs(tracker.logger, 'WARNING'):
            tracker.process_block_transactions(self.db, self.db, 'blockhash', 100, MINED)
        self.assertEqual(len(self.feed('SP', userid=poster)), 2)
        self.assertEqual([(row['txid'], row['reason'], row['status']) for row in self.queue()],
                         [(sent[2], 'deferred', 'pending'), (sent[3], 'deferred', 'pending')])

        tracker.drain_record_queue(self.db, self.db)
        self.assertEqual(len(self.feed('SP', userid=poster)), 4)
        self.assertEqual([row['status'] for row in self.queue()], ['done', 'done'])
        self.assertEqual({row['blockid'] for row in self.feed('SP')}, {100})

    def test_the_queue_has_a_budget_of_its_own(self):
        self.user(A('poster'))
        for n in range(5):
            self.ipfs[f'QmPost{n}'] = {'data': {'post': f'post {n}'}}
            self.send(f'SP_QmPost{n}', A('poster'))
        with self.assertLogs(tracker.logger, 'WARNING'):
            tracker.process_block_transactions(self.db, self.db, 'blockhash', 100, MINED)
        tracker.drain_record_queue(self.db, self.db, fetches=2)
        self.assertEqual([row['status'] for row in self.queue()], ['done', 'done', 'pending'])

    def test_one_sender_cannot_use_the_whole_budget_of_a_block(self):
        tracker.IPFS_FETCHES_PER_BLOCK = 20
        saved = tracker.IPFS_FETCHES_PER_SENDER
        tracker.IPFS_FETCHES_PER_SENDER = 3
        try:
            spammer = self.user(A('spammer'))
            poster = self.user(A('poster'))
            for n in range(1, 6):
                self.ipfs[f'QmJunk{n}'] = {'data': {'post': f'junk {n}'}}
                self.send(f'SP_QmJunk{n}', A('spammer'))
            self.ipfs['QmPost'] = {'data': {'post': 'post'}}
            self.send('SP_QmPost', A('poster'))
            with self.assertLogs(tracker.logger, 'WARNING'):
                tracker.process_block_transactions(self.db, self.db, 'blockhash', 100, MINED)
            self.assertEqual(len(self.feed('SP', userid=spammer)), 3)
            self.assertEqual(len(self.feed('SP', userid=poster)), 1)
            self.assertEqual(len(self.queue()), 2)
            # The queue gives the same sender the same share, and goes on past it.
            self.ipfs['QmLate'] = {'data': {'post': 'late'}}
            tracker.IPFS_FETCHES_PER_SENDER = 1
            tracker.drain_record_queue(self.db, self.db)
            self.assertEqual([row['status'] for row in self.queue()], ['done', 'pending'])
        finally:
            tracker.IPFS_FETCHES_PER_SENDER = saved

    def test_the_queue_takes_senders_in_turn(self):
        # One sender's backlog must not keep another's record waiting.
        tracker.IPFS_FETCHES_PER_BLOCK = 0  # everything waits in the queue
        self.user(A('spammer'))
        poster = self.user(A('poster'))
        for n in range(1, 9):
            self.ipfs[f'QmJunk{n}'] = {'data': {'post': f'junk {n}'}}
            self.send(f'SP_QmJunk{n}', A('spammer'))
        self.ipfs['QmPost'] = {'data': {'post': 'post'}}
        self.send('SP_QmPost', A('poster'))
        with self.assertLogs(tracker.logger, 'WARNING'):
            tracker.process_block_transactions(self.db, self.db, 'blockhash', 100, MINED)
        self.assertEqual({row['sender'] for row in self.db.all('SELECT sender FROM chain_record_queue')}, {A('spammer'), A('poster')})
        tracker.drain_record_queue(self.db, self.db, fetches=2)
        self.assertEqual(len(self.feed('SP', userid=poster)), 1)

    def test_move_requests_cannot_crowd_accounts_records_out_of_a_run(self):
        saved = tracker.QUEUE_SENDERS_PER_RUN
        tracker.QUEUE_SENDERS_PER_RUN = 2
        try:
            poster = self.user(A('poster'))
            for n in range(1, 4):
                self.db.insert('chain_record_queue', txid='e' * 63 + str(n), height=50, block_hash='blockhash', record=f'MV_{CID[:-1]}{n}',
                               sender=A(f'stranger{n}'), reason='deferred', attempts=0, next_attempt_at='2000-01-01 00:00:00', status='pending')
            self.ipfs['QmPost'] = {'data': {'post': 'post'}}
            tracker.IPFS_FETCHES_PER_BLOCK = 0
            with self.assertLogs(tracker.logger, 'WARNING'):
                self.send('SP_QmPost', A('poster'))
                tracker.process_block_transactions(self.db, self.db, 'blockhash', 100, MINED)
            rows = tracker.due_queued_records(self.db)
            self.assertIn('SP_QmPost', [row['record'] for row in rows])
            self.assertEqual([row['record'][:3] for row in tracker.fair_order(rows)][0], 'SP_')
        finally:
            tracker.QUEUE_SENDERS_PER_RUN = saved

    def test_each_sender_has_a_share_of_the_seconds_too(self):
        budget = tracker.FetchBudget(50, 60, 3, sender_fetches=5, sender_seconds=10)
        budget.spend(sender='Mslow')
        budget.took(10.5, 'Mslow')
        with self.assertRaises(tracker.SenderShareSpent):
            budget.spend(sender='Mslow')
        budget.spend(sender='Mother')

    def test_an_endorsement_from_a_web_wallet_address_is_not_read(self):
        self.user(A('cit'), citizen=True, ct_block=10, hd=[A('citweb')])
        self.user(A('applicant'))
        self.send(f'ED_{CID}', A('citweb'))
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            tracker.process_block_transactions(self.db, self.db, 'blockhash', 100, MINED)
        self.assertEqual(self.fetched, [])
        self.assertEqual(self.feed('ED'), [])
        self.assertIn("not the endorser's current civic address", ' '.join(logs.output))

    def test_move_requests_have_a_smaller_share_and_wait_behind_accounts_records(self):
        self.user(A('poster'))
        # Addresses no account knows, as a move request's sender is.
        strangers = [A(f'stranger{n}') for n in range(1, 4)]
        is_address = tracker.message_signature.is_marscoin_address
        tracker.message_signature.is_marscoin_address = lambda address: True
        try:
            for n, stranger in enumerate(strangers, 1):
                self.send(f'MV_{CID[:-1]}{n}', stranger)
            self.ipfs['QmPost'] = {'data': {'post': 'post'}}
            post = self.send('SP_QmPost', A('poster'))
            with self.assertLogs(tracker.logger, 'WARNING'):
                tracker.process_block_transactions(self.db, self.db, 'blockhash', 100, MINED)
        finally:
            tracker.message_signature.is_marscoin_address = is_address
        # One move request was read; the post still was, within the block's budget.
        self.assertEqual(len([cid for cid in self.fetched if cid.startswith(CID[:-1])]), 1)
        self.assertEqual(len(self.feed('SP')), 1)
        self.assertEqual([row['record'][:3] for row in self.queue()], ['MV_', 'MV_'])
        self.assertNotIn(post, [row['txid'] for row in self.queue()])

    def test_a_move_request_from_an_accounts_address_is_not_read_at_all(self):
        self.user(A('citizen'), citizen=True, ct_block=10, hd=[A('citizenweb')])
        for sender in (A('citizen'), A('citizenweb')):
            self.send(f'MV_{CID}', sender)
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            tracker.process_block_transactions(self.db, self.db, 'blockhash', 100, MINED)
        self.assertEqual(self.fetched, [])
        self.assertIn('could become a civic address', ' '.join(logs.output))

    def test_a_queued_record_whose_block_left_the_chain_is_dropped(self):
        self.user(A('poster'))
        tracker.IPFS_FETCHES_PER_BLOCK = 0
        self.ipfs['QmPost'] = {'data': {'post': 'post'}}
        self.send('SP_QmPost', A('poster'))
        with self.assertLogs(tracker.logger, 'WARNING'):
            tracker.process_block_transactions(self.db, self.db, 'blockhash', 100, MINED)
        tracker.node_call = lambda method, *args: {'confirmations': -1, 'time': 0} if method == 'getblockheader' else None
        tracker.drain_record_queue(self.db, self.db)
        self.assertEqual([row['status'] for row in self.queue()], ['dropped'])
        self.assertEqual(self.feed('SP'), [])


@unittest.skipIf(tracker is None, 'tracker dependencies not installed')
class TrackerState(TrackerTestCase):
    """What the website reads before it decides a proposal."""

    def setUp(self):
        super().setUp()
        self.saved_node = tracker.node_call
        tracker.node_call = self.fake_node

    def tearDown(self):
        tracker.node_call = self.saved_node
        super().tearDown()

    @staticmethod
    def details(height):
        return {'height': height, 'hash': f'{height:064x}', 'time': 1796000000 + 120 * height,
                'mediantime': 1796000000 + 120 * height - 600, 'previousblockhash': f'{height - 1:064x}', 'confirmations': 10}

    def fake_node(self, method, *args):
        if method == 'getblockhash':
            return f'{int(args[0]):064x}'
        if method == 'getblock':
            return self.details(int(args[0], 16))
        return None

    def test_each_processed_block_records_its_height_and_the_settled_median_time(self):
        block = tracker.Block(self.details(500))
        tracker.record_block_processed(self.db, self.db, block)
        state = self.db.one('SELECT * FROM tracker_state')
        utc = lambda t: datetime.fromtimestamp(t, tz=timezone.utc).replace(tzinfo=None).isoformat(sep=' ')
        self.assertEqual((state['id'], state['height'], state['block_hash']), (1, 500, f'{500:064x}'))
        self.assertEqual(state['median_time'], utc(self.details(500)['mediantime']))
        self.assertEqual(state['settled_height'], 500 - tracker.TRACKER_SETTLE_BLOCKS)
        self.assertEqual(state['settled_median_time'], utc(self.details(500 - tracker.TRACKER_SETTLE_BLOCKS)['mediantime']))
        tracker.record_block_processed(self.db, self.db, tracker.Block(self.details(501)))
        self.assertEqual([row['height'] for row in self.db.all('SELECT * FROM tracker_state')], [501])
        self.assertEqual([row['block'] for row in self.db.all('SELECT * FROM feed_log ORDER BY id')], [500, 501])


if __name__ == '__main__':
    unittest.main()
