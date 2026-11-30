"""
A failed lookup must never drop or misattribute a record: a node failure
abandons the block (read again later, never recorded as processed), an IPFS
document that cannot be read now waits in chain_record_queue, and only a
document that is not what its record says is dropped.

Run from the repository root:
    python3 -m unittest discover -s scripts/tests -v
"""
import os
import sys
import unittest
from datetime import datetime

sys.path.insert(0, os.path.dirname(__file__))
sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))

from test_tracker_rules import MINED, A, TrackerTestCase, tracker  # noqa: E402
from test_vote_validation import CID, Chain  # noqa: E402


@unittest.skipIf(tracker is None, 'tracker dependencies not installed')
class FailureTestCase(TrackerTestCase):
    def setUp(self):
        super().setUp()
        self.saved_node = (tracker.get_txs, tracker.node_call, tracker.load_next_block)
        self.chain = {}
        self.broken = set()  # txids the node fails to answer for
        tracker.get_tx_details = self.lookup
        self.block = []
        tracker.get_txs = lambda block_hash: list(self.block)
        tracker.node_call = self.fake_node
        self.unavailable = set()  # CIDs IPFS cannot serve now
        documents = self.ipfs

        def fetch(cid):
            if cid in self.unavailable:
                raise tracker.IpfsUnavailable('gateway answered 504')
            return documents.get(cid)
        tracker.fetch_ipfs_data = fetch

    def tearDown(self):
        tracker.get_txs, tracker.node_call, tracker.load_next_block = self.saved_node
        super().tearDown()

    def lookup(self, txid):
        if txid in self.broken:
            raise tracker.ChainReadError(f'transaction {txid} could not be read')
        transaction = self.chain.get(txid)
        if transaction is None:
            raise tracker.ChainReadError(f'transaction {txid} could not be read')
        return transaction

    def fake_node(self, method, *args):
        if method == 'getblockheader':
            return {'hash': args[0], 'height': 100, 'time': int(MINED.timestamp()), 'mediantime': int(MINED.timestamp()) - 600, 'confirmations': 10}
        if method == 'getblockhash':
            return f'{int(args[0]):064x}'
        if method == 'getblock':
            height = int(args[0], 16)
            return {'height': height, 'hash': args[0], 'time': int(MINED.timestamp()), 'mediantime': int(MINED.timestamp()) - 600,
                    'previousblockhash': f'{height - 1:064x}', 'confirmations': 10, 'tx': list(self.block)}
        raise tracker.ChainReadError(f'unexpected call {method}')

    def send(self, record, sender):
        funding = self.txid()
        self.chain[funding] = {'txid': funding, 'vin': [], 'vout': [{'value': 1, 'scriptPubKey': {'asm': 'OP_DUP', 'address': sender}}]}
        txid = self.txid()
        self.chain[txid] = {'txid': txid, 'vin': [{'txid': funding, 'vout': 0}],
                            'vout': [{'value': 0.9, 'scriptPubKey': {'asm': 'OP_DUP', 'address': sender}},
                                     {'value': 0, 'scriptPubKey': {'asm': 'OP_RETURN ' + record.encode().hex()}}]}
        self.block.append(txid)
        return txid, funding

    def process_block(self, height=100):
        tracker.load_next_block = lambda cur: tracker.Block(self.fake_node('getblock', f'{height:064x}'))
        return tracker.process_next_block(self.db, self.db)

    def queue(self):
        return self.db.all('SELECT * FROM chain_record_queue ORDER BY id')

    def feed_log(self):
        return self.db.all('SELECT * FROM feed_log')


class NodeFailures(FailureTestCase):
    def test_a_block_whose_transactions_cannot_be_listed_is_not_recorded_as_processed(self):
        def fail(block_hash):
            raise tracker.ChainReadError('getblock failed')
        tracker.get_txs = fail
        with self.assertRaises(tracker.ChainReadError):
            self.process_block()
        self.assertEqual(self.feed_log(), [])
        self.assertEqual(self.db.all('SELECT * FROM tracker_state'), [])

    def test_a_transaction_that_cannot_be_read_abandons_the_block_before_any_record_is_written(self):
        self.user(A('poster'))
        self.ipfs['QmPost'] = {'data': {'post': 'Hello'}}
        self.send('SP_QmPost', A('poster'))
        unreadable, _ = self.send('SP_QmPost', A('poster'))
        self.broken.add(unreadable)
        with self.assertRaises(tracker.ChainReadError):
            self.process_block()
        self.assertEqual(self.feed('SP'), [])
        self.assertEqual(self.feed_log(), [])

        self.broken.clear()  # the node answers again: the block is read in full
        self.process_block()
        self.assertEqual(len(self.feed('SP')), 2)
        self.assertEqual([row['block'] for row in self.feed_log()], [100])

    def test_an_input_that_cannot_be_looked_up_abandons_the_block_rather_than_misattributing(self):
        self.user(A('poster'))
        self.ipfs['QmPost'] = {'data': {'post': 'Hello'}}
        _, funding = self.send('SP_QmPost', A('poster'))
        self.broken.add(funding)
        with self.assertRaises(tracker.ChainReadError):
            self.process_block()
        self.assertEqual(self.feed('SP'), [])
        self.assertEqual(self.feed_log(), [])

    def test_a_vote_whose_issuance_cannot_be_read_is_counted_once_the_node_answers(self):
        chain = Chain()
        self.chain = chain.txs
        for address in ('Malice', 'Mbob', 'Mcarol'):
            self.user(address, citizen=True, ct_block=10)
        self.db.insert('proposals', id=14, user_id=99, ipfs_hash=f'https://ipfs.marscoin.org/ipfs/{CID}', mined='2026-11-01 00:00:00',
                       screening_ends_at='2026-11-13 00:00:00', voting_ends_at='2026-12-27 00:00:00')
        join = chain.issuance(['Malice', 'Mbob', 'Mcarol'])
        self.block.append(chain.vote(join, 0)['txid'])
        self.broken.add(join)
        with self.assertRaises(tracker.ChainReadError):
            self.process_block()
        self.assertEqual(self.db.all('SELECT * FROM votes'), [])
        self.broken.clear()
        self.process_block()
        self.assertEqual(len(self.db.all('SELECT * FROM votes')), 1)

    def test_a_block_is_judged_by_its_median_time_for_votes(self):
        chain = Chain()
        self.chain = chain.txs
        for address in ('Malice', 'Mbob', 'Mcarol'):
            self.user(address, citizen=True, ct_block=10)
        # Voting closed 5 minutes before this block's own time, 5 minutes
        # after its median time (fake_node: median = time - 600 s).
        closes = tracker.utc_datetime(int(MINED.timestamp()) - 300)
        self.db.insert('proposals', id=14, user_id=99, ipfs_hash=f'https://ipfs.marscoin.org/ipfs/{CID}', mined='2026-11-01 00:00:00',
                       screening_ends_at='2026-11-13 00:00:00', voting_ends_at=closes.isoformat(sep=' '))
        join = chain.issuance(['Malice', 'Mbob', 'Mcarol'])
        self.block.append(chain.vote(join, 0)['txid'])
        self.process_block()
        self.assertEqual(len(self.db.all('SELECT * FROM votes')), 1)

    def test_the_pause_after_node_failures_grows_and_is_capped(self):
        self.assertEqual([tracker.chain_retry_delay(n) for n in (1, 2, 3, 4)], [5, 10, 20, 40])
        self.assertEqual(tracker.chain_retry_delay(50), tracker.CHAIN_RETRY_MAX_SECONDS)


class SingleSender(FailureTestCase):
    def test_a_record_in_a_transaction_two_addresses_signed_is_dropped(self):
        # Review L3: a co-signer could attach a record credited to another participant.
        self.user(A('poster'))
        self.user(A('cosigner'))
        self.ipfs['QmPost'] = {'data': {'post': 'Hello'}}
        txid, _ = self.send('SP_QmPost', A('poster'))
        other = self.txid()
        self.chain[other] = {'txid': other, 'vin': [], 'vout': [{'value': 5, 'scriptPubKey': {'asm': 'OP_DUP', 'address': A('cosigner')}}]}
        self.chain[txid]['vin'].append({'txid': other, 'vout': 0})
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.process_block()
        self.assertIn('spends coins of 2 addresses', ' '.join(logs.output))
        self.assertEqual(self.feed('SP'), [])

    def test_two_coins_of_the_same_address_are_one_sender(self):
        poster = self.user(A('poster'))
        self.ipfs['QmPost'] = {'data': {'post': 'Hello'}}
        txid, funding = self.send('SP_QmPost', A('poster'))
        self.chain[funding]['vout'].append({'value': 2, 'scriptPubKey': {'asm': 'OP_DUP', 'address': A('poster')}})
        self.chain[txid]['vin'].append({'txid': funding, 'vout': 1})
        self.process_block()
        self.assertEqual(len(self.feed('SP', userid=poster)), 1)


class UnreadableDocuments(FailureTestCase):
    def test_a_record_whose_document_is_unavailable_waits_in_the_queue(self):
        poster = self.user(A('poster'))
        self.ipfs['QmPost'] = {'data': {'post': 'Hello'}}
        self.unavailable.add('QmPost')
        txid, _ = self.send('SP_QmPost', A('poster'))
        with self.assertLogs(tracker.logger, 'WARNING'):
            self.process_block()
        self.assertEqual(self.feed('SP'), [])
        self.assertEqual([(row['txid'], row['reason'], row['status']) for row in self.queue()], [(txid, 'unavailable', 'pending')])
        self.assertEqual([row['block'] for row in self.feed_log()], [100])

        self.unavailable.clear()
        tracker.reset_ipfs_state()  # the failed-CID pause has passed
        tracker.drain_record_queue(self.db, self.db)
        self.assertEqual(len(self.feed('SP', userid=poster)), 1)
        self.assertEqual(self.queue()[0]['status'], 'done')

    def test_a_document_still_unavailable_is_tried_again_later_and_given_up_after_many_attempts(self):
        self.user(A('poster'))
        self.unavailable.add('QmPost')
        self.send('SP_QmPost', A('poster'))
        with self.assertLogs(tracker.logger, 'WARNING'):
            self.process_block()
        with self.assertLogs(tracker.logger, 'WARNING'):
            tracker.drain_record_queue(self.db, self.db)
        row = self.queue()[0]
        self.assertEqual((row['status'], row['attempts']), ('pending', 1))
        self.assertGreater(row['next_attempt_at'], tracker.utc_now().isoformat(sep=' '))
        # Not due yet: nothing is read.
        tracker.drain_record_queue(self.db, self.db)
        self.assertEqual(self.queue()[0]['attempts'], 1)

        self.db.conn.execute('UPDATE chain_record_queue SET attempts = ?, next_attempt_at = ?', (tracker.IPFS_RETRY_ATTEMPTS - 1, '2000-01-01 00:00:00'))
        self.db.conn.commit()
        tracker.reset_ipfs_state()
        with self.assertLogs(tracker.logger, 'ERROR'):
            tracker.drain_record_queue(self.db, self.db)
        self.assertEqual(self.queue()[0]['status'], 'failed')
        self.assertEqual(self.feed('SP'), [])

    def test_retries_back_off(self):
        delays = [tracker.retry_delay(n) for n in range(1, 10)]
        self.assertEqual(delays[:3], [300, 600, 1200])
        self.assertEqual(max(delays), tracker.IPFS_RETRY_MAX_SECONDS)

    def test_an_invalid_document_is_dropped_not_queued(self):
        self.user(A('poster'))
        self.send('SP_QmNotThere', A('poster'))  # fetch_ipfs_data answers None: not a JSON object
        self.process_block()
        self.assertEqual(self.feed('SP'), [])
        self.assertEqual(self.queue(), [])


class Applications(FailureTestCase):
    def application(self):
        self.ipfs['QmApp'] = {'data': {'firstName': 'Ada', 'lastName': 'Vance', 'displayName': 'ada', 'bio': 'Hi',
                                       'photo': 'https://ipfs.marscoin.org/ipfs/QmPhotoaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'video': 'https://ipfs.marscoin.org/ipfs/QmVideoaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'}}

    def applicant(self):
        ada = self.user(A('ada'))
        self.db.conn.execute('UPDATE profile SET general_public = 0 WHERE userid = ?', (ada,))
        self.db.conn.commit()
        return ada

    def test_an_application_whose_document_is_unavailable_changes_nothing_until_it_is_read(self):
        ada = self.applicant()
        self.application()
        self.unavailable.add('QmApp')
        self.send('GP_QmApp', A('ada'))
        with self.assertLogs(tracker.logger, 'WARNING'):
            self.process_block()
        self.assertEqual(self.feed('GP'), [])
        self.assertEqual(self.profile(ada)['general_public'], 0)
        self.assertEqual(self.db.one('SELECT firstname FROM citizen WHERE userid = ?', (ada,))['firstname'], 'First')

        self.unavailable.clear()
        tracker.reset_ipfs_state()
        tracker.drain_record_queue(self.db, self.db)
        self.assertEqual(len(self.feed('GP', userid=ada)), 1)
        self.assertEqual(self.profile(ada)['general_public'], 1)
        self.assertEqual(self.db.one('SELECT firstname FROM citizen WHERE userid = ?', (ada,))['firstname'], 'Ada')

    def test_an_application_whose_document_is_not_an_application_is_dropped(self):
        ada = self.applicant()
        self.send('GP_QmNotThere', A('ada'))
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.process_block()
        self.assertEqual(self.feed('GP'), [])
        self.assertEqual(self.profile(ada)['general_public'], 0)
        self.assertEqual(self.queue(), [])
        self.assertIn('not an application', ' '.join(logs.output))


if __name__ == '__main__':
    unittest.main()


@unittest.skipIf(tracker is None, 'tracker dependencies not installed')
class NoRecordStopsTheTracker(FailureTestCase):
    """Whatever a record holds, it can at most be skipped: the block goes on and is recorded."""

    def test_database_errors_are_told_apart_by_what_they_are_about(self):
        err = tracker.MySQLdb.err
        record_level = [err.ProgrammingError('nan can not be used with MySQL'), err.OperationalError(1241, 'Operand should contain 1 column(s)'),
                        err.DataError(1406, 'Data too long'), err.IntegrityError(1062, 'Duplicate entry'), err.InternalError(1105, 'Unknown'),
                        ValueError('bad record'), RecursionError()]
        block_level = [err.OperationalError(2013, 'Lost connection'), err.OperationalError(2006, 'gone away'), err.InterfaceError(0, ''),
                       err.OperationalError(1213, 'Deadlock'), err.OperationalError(1205, 'Lock wait timeout'),
                       err.OperationalError(1054, "Unknown column 'user_id'"), err.ProgrammingError(1146, "Table doesn't exist"),
                       tracker.ChainReadError('node')]
        self.assertEqual([tracker.is_block_error(e) for e in record_level], [False] * len(record_level))
        self.assertEqual([tracker.is_block_error(e) for e in block_level], [True] * len(block_level))

    def test_a_document_nested_too_deeply_is_skipped(self):
        poster = self.user(A('poster'))
        self.ipfs['QmPost'] = {'data': {'post': 'Hello'}}

        def fetch(cid):
            if cid == 'QmDeep':
                raise RecursionError('maximum recursion depth exceeded')
            return self.ipfs.get(cid)
        tracker.fetch_ipfs_data = fetch
        self.send('SP_QmDeep', A('poster'))
        self.send('SP_QmPost', A('poster'))
        with self.assertLogs(tracker.logger, 'ERROR'):
            self.process_block()
        self.assertEqual(len(self.feed('SP', userid=poster)), 1)
        self.assertEqual([row['block'] for row in self.feed_log()], [100])

    def test_the_real_fetch_reads_deep_nesting_as_an_invalid_document(self):
        saved = tracker.json.loads

        class Response:
            status_code, headers = 200, {}

            def iter_content(self, chunk_size=1):
                yield b'[[[]]]'

            def close(self):
                pass

        def deep(text):
            raise RecursionError('maximum recursion depth exceeded while decoding a JSON array')
        tracker.json.loads = deep
        get = tracker.requests.get
        tracker.requests.get = lambda url, **kwargs: Response()
        try:
            with self.assertLogs(tracker.logger, 'ERROR'):
                self.assertIsNone(self.saved[0]('Qmaow2cUCwQoYmKM37cgXLCFAtJFXz7h2xSrKCQDt6nrxw'))
        finally:
            tracker.json.loads = saved
            tracker.requests.get = get

    def test_a_post_that_is_not_text_is_dropped(self):
        self.user(A('poster'))
        self.ipfs['QmList'] = {'data': {'post': ['a', 'b']}}
        self.ipfs['QmNaN'] = {'data': {'post': float('nan')}}
        self.send('SP_QmList', A('poster'))
        self.send('SP_QmNaN', A('poster'))
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.process_block()
        self.assertEqual(' '.join(logs.output).count('its post is not text'), 2)
        self.assertEqual(self.feed('SP'), [])
        self.assertEqual([row['block'] for row in self.feed_log()], [100])

    def test_a_record_the_database_refuses_is_skipped_and_the_block_goes_on(self):
        poster = self.user(A('poster'))
        self.ipfs['QmBad'] = {'data': {'post': 'refused'}}
        self.ipfs['QmGood'] = {'data': {'post': 'fine'}}
        self.send('SP_QmBad', A('poster'))
        self.send('SP_QmGood', A('poster'))
        execute = self.db.execute

        def refusing(query, params=()):
            if 'INSERT INTO feed' in query and 'refused' in params:
                raise tracker.MySQLdb.err.OperationalError(1241, 'Operand should contain 1 column(s)')
            return execute(query, params)
        self.db.execute = refusing
        with self.assertLogs(tracker.logger, 'ERROR') as logs:
            self.process_block()
        self.assertIn('skipped: OperationalError', ' '.join(logs.output))
        self.assertEqual([row['message'] for row in self.feed('SP', userid=poster)], ['fine'])
        self.assertEqual([row['block'] for row in self.feed_log()], [100])

    def test_a_queued_record_the_database_refuses_does_not_hold_up_the_queue(self):
        self.user(A('poster'))
        for name in ('QmBad', 'QmGood'):
            self.ipfs[name] = {'data': {'post': name}}
            self.unavailable.add(name)
            self.send(f'SP_{name}', A('poster'))
        with self.assertLogs(tracker.logger, 'WARNING'):
            self.process_block()
        self.unavailable.clear()
        tracker.reset_ipfs_state()
        execute = self.db.execute

        def refusing(query, params=()):
            if 'INSERT INTO feed' in query and 'QmBad' in params:
                raise tracker.MySQLdb.err.DataError(1406, "Data too long for column 'message'")
            return execute(query, params)
        self.db.execute = refusing
        with self.assertLogs(tracker.logger, 'ERROR'):
            tracker.drain_record_queue(self.db, self.db)
        self.assertEqual([(row['record'], row['status']) for row in self.queue()], [('SP_QmBad', 'failed'), ('SP_QmGood', 'done')])
        self.assertEqual([row['message'] for row in self.feed('SP')], ['QmGood'])
