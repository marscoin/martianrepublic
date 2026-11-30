<?php

/**
 * /congress/ballot/confirm marks a ballot confirmed and emails the voter only
 * when the node shows the shuffle transaction mined and belonging to them.
 */

use App\Models\Ballot;
use App\Models\CivicWallet;
use App\Models\User;
use App\Notifications\BallotReadyNotification;
use App\Services\BlockchainRpc;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

const VOTER_CIVIC = 'MVoterCivicxxxxxxxxxxxxxxxxxxxxxxx';
const VOTER_BALLOT = 'MVoterBaxxxxxxxxxxxxxxxxxxxxxxxxxx';

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createWalletTables();
    $this->createProposalTables();
    $this->createBallotTable();
    Notification::fake();
    $this->voter = User::create(['fullname' => 'Voter', 'email' => 'voter@example.com', 'password' => Hash::make('x')]);
    CivicWallet::create(['user_id' => $this->voter->id, 'wallet_type' => 'MARS', 'public_addr' => VOTER_CIVIC, 'encrypted_seed' => 'x']);
    DB::table('proposals')->insert(['id' => 7, 'title' => 'Water rights']);
});

/** A node that knows exactly these transactions (txid => verbose tx). */
function ballotNode(array $transactions): void
{
    app()->instance(BlockchainRpc::class, new class($transactions) extends BlockchainRpc
    {
        public function __construct(private array $transactions) {}

        public function call(string $method, array $params = [], int $timeout = 30): mixed
        {
            return $method === 'getrawtransaction' ? ($this->transactions[$params[0]] ?? null) : null;
        }
    });
}

function payTo(string $address): array
{
    return ['scriptPubKey' => ['address' => $address]];
}

function ballotFor(User $user, string $txid): Ballot
{
    return Ballot::create(['userid' => $user->id, 'proposalid' => 7, 'status' => 'received', 'ballot_txid' => $txid, 'hidden_target' => VOTER_BALLOT]);
}

function confirm($test, User $user)
{
    return $test->actingAsVerified($user)->postJson('/congress/ballot/confirm', ['proposal_id' => 7]);
}

test('a txid the node does not know confirms nothing and sends no email', function () {
    ballotNode([]);
    $ballot = ballotFor($this->voter, str_repeat('a', 64));

    confirm($this, $this->voter)->assertOk()->assertJson(['confirmed' => false]);

    expect($ballot->fresh()->confirmed_at)->toBeNull();
    Notification::assertNothingSent();
});

test('an unmined or unrelated transaction confirms nothing', function () {
    $txid = str_repeat('b', 64);
    ballotFor($this->voter, $txid);

    ballotNode([$txid => ['confirmations' => 0, 'vout' => [payTo(VOTER_BALLOT)], 'vin' => []]]);
    confirm($this, $this->voter)->assertJson(['confirmed' => false]);

    ballotNode([$txid => ['confirmations' => 3, 'vout' => [payTo('MSomeoneElsexxxxxxxxxxxxxxxxxxxxxx')], 'vin' => []]]);
    confirm($this, $this->voter)->assertJson(['confirmed' => false]);

    Notification::assertNothingSent();
});

test('a mined shuffle that pays the voter\'s ballot address confirms and emails once', function () {
    $txid = str_repeat('c', 64);
    $ballot = ballotFor($this->voter, $txid);
    ballotNode([$txid => ['confirmations' => 1, 'vout' => [payTo('MOtherxxxxxxxxxxxxxxxxxxxxxxxxxxxx'), payTo(VOTER_BALLOT)], 'vin' => []]]);

    confirm($this, $this->voter)->assertJson(['confirmed' => true, 'notified' => true]);
    confirm($this, $this->voter)->assertJson(['confirmed' => true, 'already' => true]);

    expect($ballot->fresh()->confirmed_at)->not->toBeNull();
    Notification::assertSentToTimes($this->voter, BallotReadyNotification::class, 1);
});

test('a mined shuffle that spends from the voter\'s civic address confirms', function () {
    $txid = str_repeat('d', 64);
    $funding = str_repeat('e', 64);
    ballotFor($this->voter, $txid)->forceFill(['hidden_target' => null])->save();
    ballotNode([
        $txid => ['confirmations' => 2, 'vout' => [payTo('MAnonxxxxxxxxxxxxxxxxxxxxxxxxxxxxx')], 'vin' => [['txid' => $funding, 'vout' => 0]]],
        $funding => ['vout' => [payTo(VOTER_CIVIC)]],
    ]);

    confirm($this, $this->voter)->assertJson(['confirmed' => true]);
});

test('the browser can store only a transaction id', function () {
    Ballot::create(['userid' => $this->voter->id, 'proposalid' => 7, 'status' => 'in_shuffle']);

    $this->actingAsVerified($this->voter)->postJson('/congress/ballot/update-tx', ['proposal_id' => 7, 'ballot_txid' => 'not-a-txid'])->assertStatus(422);
    $this->actingAsVerified($this->voter)->postJson('/congress/ballot/update-tx', ['proposal_id' => 7, 'ballot_txid' => str_repeat('f', 64)])->assertOk();
});

test('another user\'s ballot is not touched', function () {
    $txid = str_repeat('c', 64);
    $ballot = ballotFor($this->voter, $txid);
    ballotNode([$txid => ['confirmations' => 1, 'vout' => [payTo(VOTER_BALLOT)], 'vin' => []]]);
    $other = User::create(['fullname' => 'Other', 'email' => 'other@example.com', 'password' => Hash::make('x')]);

    confirm($this, $other)->assertJson(['confirmed' => false]);

    expect($ballot->fresh()->confirmed_at)->toBeNull();
});
