"""
Rules for counting votes, and how the tracker applies them.

Run from the repository root:
    python3 -m unittest discover -s scripts/tests -v
"""
import os
import sys
import unittest
from datetime import datetime

sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))
os.environ.setdefault('DB_PORT', '3306')

import vote_validation as rules  # noqa: E402

CID = 'Qmaow2cUCwQoYmKM37cgXLCFAtJFXz7h2xSrKCQDt6nrxw'


class Chain:
    """A tiny chain of decoded transactions."""

    def __init__(self):
        self.txs = {}
        self.n = 0

    def add(self, vin, vout):
        self.n += 1
        txid = f'{self.n:064x}'
        self.txs[txid] = {'txid': txid, 'vin': vin, 'vout': [dict(v, n=i) for i, v in enumerate(vout)]}
        return txid

    def get(self, txid):
        return self.txs.get(txid)

    def pay(self, address, value):
        return {'value': value, 'scriptPubKey': {'asm': 'OP_DUP OP_HASH160 00 OP_EQUALVERIFY OP_CHECKSIG', 'address': address}}

    def funding(self, address, value=0.5):
        """An ordinary earlier payment to a citizen's civic address."""
        return self.add([{'coinbase': '00'}], [self.pay(address, value)])

    def issuance(self, addresses, extra_outputs=()):
        """A ballot issuance: one input per participant, change back to each,
        then one 0.1 MARS ballot per participant."""
        vin = [{'txid': self.funding(address), 'vout': 0} for address in addresses]
        vout = [self.pay(address, 0.3) for address in addresses]
        vout += [self.pay(f'ballot-{self.n}-{i}', 0.1) for i in range(len(addresses))]
        vout += list(extra_outputs)
        return self.add(vin, vout)

    def vote(self, issuance, index, tag='PRY', cid=CID):
        """Spends the index-th ballot of an issuance into a vote."""
        ballots = [v['n'] for v in self.txs[issuance]['vout'] if rules.zubrins(v['value']) == rules.BALLOT_ZUBRINS]
        data = f'{tag}_{cid}'.encode().hex()
        txid = self.add([{'txid': issuance, 'vout': ballots[index]}], [{'value': 0, 'scriptPubKey': {'asm': f'OP_RETURN {data}'}}])
        return self.txs[txid]


# Each citizen's current civic address, and their user id.
CIVIC = {'Malice': 1, 'Mbob': 2, 'Mcarol': 3, 'Mdave': 4, 'Merin': 5, 'Mfrank': 6}
citizen_of = CIVIC.get


class VoteRules(unittest.TestCase):
    def setUp(self):
        self.chain = Chain()

    def examine(self, tx):
        return rules.examine_vote(tx, self.chain.get, citizen_of)

    def test_a_vote_from_a_citizen_issuance_is_accepted(self):
        join = self.chain.issuance(['Malice', 'Mbob', 'Mcarol'])
        ballot, reason = self.examine(self.chain.vote(join, 1))
        self.assertIsNone(reason)
        self.assertEqual(ballot['ballot_txid'], join)
        self.assertEqual(ballot['citizens'], [1, 2, 3])
        self.assertEqual(ballot['addresses'], ['Malice', 'Mbob', 'Mcarol'])

    def test_a_bare_data_transaction_is_not_a_vote(self):
        # What anyone could publish: a data output funded by an ordinary coin.
        coin = self.chain.funding('Mallory', 0.1)
        data = f'PRY_{CID}'.encode().hex()
        txid = self.chain.add([{'txid': coin, 'vout': 0}], [{'value': 0, 'scriptPubKey': {'asm': f'OP_RETURN {data}'}}])
        ballot, reason = self.examine(self.chain.get(txid))
        self.assertIsNone(ballot)
        self.assertTrue(reason)

    def test_the_spent_output_must_be_exactly_a_ballot(self):
        join = self.chain.issuance(['Malice', 'Mbob', 'Mcarol'])
        data = f'PRY_{CID}'.encode().hex()
        # Spending a change output of a genuine issuance is not a vote.
        txid = self.chain.add([{'txid': join, 'vout': 0}], [{'value': 0, 'scriptPubKey': {'asm': f'OP_RETURN {data}'}}])
        self.assertIn('not a 0.1 MARS ballot', self.examine(self.chain.get(txid))[1])

    def test_an_issuance_with_an_outsider_issues_no_ballots(self):
        join = self.chain.issuance(['Malice', 'Mbob', 'Mallory'])
        self.assertIn("not a citizen's current civic address", self.examine(self.chain.vote(join, 0))[1])

    def test_inputs_are_counted_per_citizen_not_per_address(self):
        # Two addresses of one person (say a civic and a web-wallet address
        # that both resolved to them) do not make two participants.
        same_person = {'Malice': 1, 'Malice-web': 1, 'Mbob': 2}.get
        join = self.chain.issuance(['Malice', 'Malice-web', 'Mbob'])
        ballot, reason = rules.examine_vote(self.chain.vote(join, 0), self.chain.get, same_person)
        self.assertIsNone(ballot)
        self.assertIn('same citizen more than once', reason)

    def test_an_issuance_needs_three_distinct_participants(self):
        self.assertIn('fewer than 3', self.examine(self.chain.vote(self.chain.issuance(['Malice', 'Mbob']), 0))[1])
        self.assertIn('more than once', self.examine(self.chain.vote(self.chain.issuance(['Malice', 'Malice', 'Mbob']), 0))[1])

    def test_a_vote_has_one_input_and_one_output(self):
        join = self.chain.issuance(['Malice', 'Mbob', 'Mcarol'])
        vote = self.chain.vote(join, 0)
        with_change = dict(vote, vout=vote['vout'] + [self.chain.pay('Malice', 0.05)])
        self.assertIn('exactly one output', self.examine(with_change)[1])
        two_ballots = dict(vote, vin=vote['vin'] + [{'txid': join, 'vout': 4}])
        self.assertIn('exactly one ballot', self.examine(two_ballots)[1])

    def test_unreadable_history_is_refused_rather_than_guessed(self):
        join = self.chain.issuance(['Malice', 'Mbob', 'Mcarol'])
        vote = self.chain.vote(join, 0)
        funding = self.chain.get(join)['vin'][0]['txid']
        del self.chain.txs[funding]
        self.assertIn('cannot be attributed', self.examine(vote)[1])
        del self.chain.txs[join]
        self.assertIn('could not be read', self.examine(vote)[1])

    def test_amounts_are_compared_exactly(self):
        self.assertEqual(rules.zubrins(0.1), 10_000_000)
        self.assertEqual(rules.zubrins('0.10000000'), 10_000_000)
        self.assertEqual(rules.zubrins(0.09999999), 9_999_999)
        self.assertEqual(rules.zubrins(0.29999999999999998), 30_000_000)

    def test_voting_window(self):
        self.assertTrue(rules.voting_open(150, 100, 200))
        self.assertTrue(rules.voting_open(100, 100, 200))
        self.assertFalse(rules.voting_open(200, 100, 200))
        self.assertFalse(rules.voting_open(99, 100, 200))
        self.assertFalse(rules.voting_open(150, None, 200))
        self.assertFalse(rules.voting_open(150, 100, None))

    def test_a_citizen_is_credited_once_per_proposal(self):
        self.assertEqual(rules.issuance_allowance([1, 2, 3], []), [1, 2, 3])
        self.assertEqual(rules.issuance_allowance([1, 4, 5], {1, 2, 3}), [4, 5])
        self.assertEqual(rules.issuance_allowance([1, 2, 3], {1, 2, 3}), [])


sys.path.insert(0, os.path.dirname(__file__))
from test_tracker_rules import TrackerTestCase, tracker  # noqa: E402


@unittest.skipIf(tracker is None, 'tracker dependencies not installed')
class TrackerCounting(TrackerTestCase):
    """cache_vote over the tracker's own SQL (see test_tracker_rules)."""

    def setUp(self):
        super().setUp()
        self.chain = Chain()
        tracker.get_tx_details = self.chain.get
        # The website stores the window in UTC; block times arrive as local time.
        self.db.insert('proposals', id=14, user_id=99, title='A proposal', ipfs_hash=f'https://ipfs.marscoin.org/ipfs/{CID}',
                       mined='2026-11-10 00:00:00', screening_ends_at='2026-11-13 00:00:00', voting_ends_at='2026-11-27 00:00:00')
        self.during = datetime.fromtimestamp(datetime(2026, 11, 20, 12, 0).timestamp())
        for address in CIVIC:
            self.user(address, citizen=True, ct_block=10)

    @property
    def votes(self):
        return self.db.all('SELECT * FROM votes ORDER BY id')

    @property
    def credits(self):
        return self.db.all('SELECT * FROM ballot_credits ORDER BY id')

    def count(self, vote_tx, when=None, tag='PRY', cid=CID, median=None):
        tracker.cache_vote(self.db, self.db, tag, cid, vote_tx, 3600000, when or self.during, median)

    def test_counts_one_vote_per_ballot_of_a_citizen_issuance(self):
        join = self.chain.issuance(['Malice', 'Mbob', 'Mcarol'])
        for index, tag in enumerate(['PRY', 'PRN', 'PRA']):
            self.count(self.chain.vote(join, index, tag), tag=tag)
        self.assertEqual([v['vote'] for v in self.votes], ['Y', 'N', 'A'])
        self.assertEqual(len(self.credits), 3)

    def test_ignores_stuffed_votes(self):
        coin = self.chain.funding('Mallory', 0.1)
        data = f'PRY_{CID}'.encode().hex()
        for _ in range(5):
            txid = self.chain.add([{'txid': coin, 'vout': 0}], [{'value': 0, 'scriptPubKey': {'asm': f'OP_RETURN {data}'}}])
            self.count(self.chain.get(txid))
        self.assertEqual(self.votes, [])

    def test_ignores_votes_outside_the_voting_window(self):
        join = self.chain.issuance(['Malice', 'Mbob', 'Mcarol'])
        self.count(self.chain.vote(join, 0), when=datetime(2026, 11, 12, 12, 0))
        self.count(self.chain.vote(join, 1), when=datetime(2026, 11, 28, 12, 0))
        self.assertEqual(self.votes, [])
        self.count(self.chain.vote(join, 2))
        self.assertEqual(len(self.votes), 1)

    def test_the_window_is_judged_in_utc_whatever_the_server_timezone(self):
        join = self.chain.issuance(['Malice', 'Mbob', 'Mcarol'])
        from datetime import timezone
        opening = datetime(2026, 11, 13, 0, 0, tzinfo=timezone.utc).timestamp()
        self.count(self.chain.vote(join, 0), when=datetime.fromtimestamp(opening - 60))
        self.assertEqual(len(self.votes), 0)
        self.count(self.chain.vote(join, 1), when=datetime.fromtimestamp(opening + 60))
        self.assertEqual(len(self.votes), 1)

    def test_a_citizen_in_two_issuances_gains_no_extra_vote(self):
        first = self.chain.issuance(['Malice', 'Mbob', 'Mcarol'])
        second = self.chain.issuance(['Malice', 'Mdave', 'Merin'])
        for index in range(3):
            self.count(self.chain.vote(first, index))
        for index in range(3):
            self.count(self.chain.vote(second, index))
        # Five citizens took part, so five votes count, not six.
        self.assertEqual(len(self.votes), 5)
        self.assertEqual(sorted(c['address'] for c in self.credits), ['Malice', 'Mbob', 'Mcarol', 'Mdave', 'Merin'])
        self.assertEqual(sorted(c['user_id'] for c in self.credits), [1, 2, 3, 4, 5])

    def test_an_issuance_of_already_counted_citizens_adds_nothing(self):
        first = self.chain.issuance(['Malice', 'Mbob', 'Mcarol'])
        again = self.chain.issuance(['Malice', 'Mbob', 'Mcarol'])
        for index in range(3):
            self.count(self.chain.vote(first, index))
            self.count(self.chain.vote(again, index))
        self.assertEqual(len(self.votes), 3)

    def test_an_extra_ballot_sized_output_cannot_add_a_vote(self):
        # A participant whose change happens to be exactly 0.1 MARS.
        join = self.chain.issuance(['Malice', 'Mbob', 'Mcarol'], extra_outputs=[self.chain.pay('Malice', 0.1)])
        for index in range(4):
            self.count(self.chain.vote(join, index))
        self.assertEqual(len(self.votes), 3)

    def test_a_retired_citizen_address_cannot_fund_a_ballot_issuance(self):
        self.db.insert('retired_addresses', address='Mcarol', user_id=3)
        join = self.chain.issuance(['Malice', 'Mbob', 'Mcarol'])
        self.count(self.chain.vote(join, 0))
        self.assertEqual(self.votes, [])

    def test_processing_a_block_twice_counts_its_votes_once(self):
        join = self.chain.issuance(['Malice', 'Mbob', 'Mcarol'])
        vote = self.chain.vote(join, 0)
        self.count(vote)
        self.count(vote)
        self.assertEqual(len(self.votes), 1)

    def test_unknown_or_malformed_proposal_references_are_ignored(self):
        join = self.chain.issuance(['Malice', 'Mbob', 'Mcarol'])
        self.count(self.chain.vote(join, 0, cid='%'), cid='%')
        self.count(self.chain.vote(join, 1, cid='QmUnknown'), cid='QmUnknown')
        self.assertEqual(self.votes, [])

    def test_one_citizen_with_web_wallets_cannot_fill_an_issuance(self):
        # Review C1: a civic address plus two web-wallet addresses of the same
        # person used to satisfy MIN_VOTERS and yield three votes.
        self.user('Mzed', citizen=True, ct_block=10, hd=('Mzed-web1', 'Mzed-web2'))
        join = self.chain.issuance(['Mzed', 'Mzed-web1', 'Mzed-web2'])
        for index in range(3):
            self.count(self.chain.vote(join, index))
        self.assertEqual(self.votes, [])
        self.assertEqual(self.credits, [])

    def test_web_wallets_of_citizens_cannot_fund_an_issuance(self):
        alice_web = 'Malice-web'
        self.db.insert('hd_wallet', user_id=1, public_addr=alice_web)
        join = self.chain.issuance([alice_web, 'Mbob', 'Mcarol'])
        self.count(self.chain.vote(join, 0))
        self.assertEqual(self.votes, [])

    def test_a_citizen_who_moved_is_credited_once_across_old_and_new_addresses(self):
        # Credits are kept per person: alice credited through one issuance
        # gains nothing through a second one from another address of hers.
        first = self.chain.issuance(['Malice', 'Mbob', 'Mcarol'])
        for index in range(3):
            self.count(self.chain.vote(first, index))
        self.db.conn.execute("UPDATE civic_wallet SET public_addr = 'Malice-new' WHERE user_id = 1")
        self.db.conn.commit()
        second = self.chain.issuance(['Malice-new', 'Mdave', 'Merin'])
        for index in range(3):
            self.count(self.chain.vote(second, index))
        self.assertEqual(len(self.votes), 5)
        self.assertEqual(sorted(c['user_id'] for c in self.credits), [1, 2, 3, 4, 5])

    def test_credits_recorded_by_address_before_the_change_still_count_for_their_person(self):
        # A ballot_credits row from before user ids were kept.
        old = self.chain.issuance(['Malice', 'Mbob', 'Mcarol'])
        for address in ('Malice', 'Mbob', 'Mcarol'):
            self.db.insert('ballot_credits', proposal_id=14, join_txid=old, address=address)
        again = self.chain.issuance(['Malice', 'Mdave', 'Merin'])
        for index in range(3):
            self.count(self.chain.vote(again, index))
        self.assertEqual(len(self.votes), 2)

    def test_an_address_that_is_not_a_citizens_civic_address_issues_no_ballots(self):
        self.user('Mstranger')  # an account, but no citizenship
        join = self.chain.issuance(['Malice', 'Mbob', 'Mstranger'])
        self.count(self.chain.vote(join, 0))
        self.assertEqual(self.votes, [])

    def test_votes_on_a_proposal_that_is_not_mined_are_not_counted(self):
        # Review M3: the website records a proposal from a mempool transaction.
        self.db.conn.execute('UPDATE proposals SET mined = NULL WHERE id = 14')
        self.db.conn.commit()
        join = self.chain.issuance(['Malice', 'Mbob', 'Mcarol'])
        with self.assertLogs(tracker.logger, 'WARNING') as logs:
            self.count(self.chain.vote(join, 0))
        self.assertEqual(self.votes, [])
        self.assertEqual(self.credits, [])
        self.assertIn('not confirmed on the chain', ' '.join(logs.output))

    def test_the_voting_window_is_judged_by_the_blocks_median_time_not_its_own_time(self):
        # Review L1: a miner sets a block's time within wide limits; the
        # median of the last 11 blocks it cannot move.
        from datetime import timezone
        opens = datetime(2026, 11, 13, 0, 0, tzinfo=timezone.utc).timestamp()
        closes = datetime(2026, 11, 27, 0, 0, tzinfo=timezone.utc).timestamp()
        join = self.chain.issuance(['Malice', 'Mbob', 'Mcarol'])
        # Block time inside the window, median time before it opened: too early.
        with self.assertLogs(tracker.logger, 'WARNING'):
            self.count(self.chain.vote(join, 0), median=opens - 60)
        self.assertEqual(self.votes, [])
        # Block time after the close, median time before it: in time.
        late_stamp = datetime.fromtimestamp(closes + 3600)
        self.count(self.chain.vote(join, 1), when=late_stamp, median=closes - 60)
        self.assertEqual(len(self.votes), 1)
        # Median time at the close: too late, whatever the block's own time.
        with self.assertLogs(tracker.logger, 'WARNING'):
            self.count(self.chain.vote(join, 2), median=closes)
        self.assertEqual(len(self.votes), 1)

    def test_lifecycle_for_a_proposal_first_seen_on_chain(self):
        mined = datetime.fromtimestamp(datetime(2026, 11, 10, 0, 0, tzinfo=__import__('datetime').timezone.utc).timestamp())
        life = tracker.proposal_lifecycle('operational', mined)
        self.assertEqual(str(life['screening_ends_at']), '2026-11-13 00:00:00')
        self.assertEqual(str(life['voting_ends_at']), '2026-11-27 00:00:00')
        self.assertEqual(str(life['timelock_ends_at']), '2026-11-30 00:00:00')
        self.assertIsNone(tracker.proposal_lifecycle('signal', mined)['timelock_ends_at'])
        self.assertEqual(tracker.proposal_tier('law'), 'legislative')
        self.assertEqual(tracker.proposal_tier('Operational'), 'operational')
        self.assertEqual(tracker.proposal_tier('anything else'), 'signal')


if __name__ == '__main__':
    unittest.main()
