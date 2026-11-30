<?php

/**
 * /api/mars-utxo-multi, /api/mars-txhistory and /api/broadcast make the node
 * scan its UTXO set or relay a transaction: they take only well-formed input,
 * are rate limited, and do not return internal error messages.
 */

use App\Models\User;
use App\Services\BlockchainRpc;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->user = User::create(['fullname' => 'A', 'email' => 'a@example.com', 'password' => Hash::make('x')]);
    Http::preventStrayRequests();
});

function chainAddress(int $n): string
{
    // Base 9 digits written as 9,1..8: unique, and valid base58.
    return 'M'.str_pad(strtr(base_convert((string) $n, 10, 9), '0', '9'), 33, 'x', STR_PAD_LEFT);
}

/** A node that answers as told and remembers what it was asked. */
function fakeChainNode(array|Throwable $utxos = ['inputs' => [['txId' => 'a']]], array $broadcast = ['txid' => null, 'error' => 'node refused']): object
{
    $node = new class($utxos, $broadcast) extends BlockchainRpc
    {
        public array $asked = [];

        public function __construct(private array|Throwable $utxos, private array $answer) {}

        public function getUtxosForTx(array|string $addresses, float $amount, ?string $receiver = null, ?string $changeAddress = null): array
        {
            $this->asked[] = $addresses;
            if ($this->utxos instanceof Throwable) {
                throw $this->utxos;
            }

            return $this->utxos;
        }

        public function broadcast(string $rawTxHex): array
        {
            $this->asked[] = $rawTxHex;

            return $this->answer;
        }
    };
    app()->instance(BlockchainRpc::class, $node);

    return $node;
}

function utxoQuery(array $addresses, array $extra = []): string
{
    return '/api/mars-utxo-multi?'.http_build_query($extra + ['addresses' => $addresses, 'receiver_address' => chainAddress(999), 'amount' => '1.5']);
}

test('UTXO selection takes at most 100 well-formed addresses', function () {
    $node = fakeChainNode();
    $many = array_map('chainAddress', range(1, 101));

    $this->actingAsVerified($this->user)->getJson(utxoQuery($many))->assertStatus(400);
    $this->actingAsVerified($this->user)->getJson(utxoQuery([chainAddress(1), 'M") OR combo(pk']))->assertStatus(400);
    $this->actingAsVerified($this->user)->getJson(utxoQuery([chainAddress(1)], ['receiver_address' => 'nope']))->assertStatus(400);
    $this->actingAsVerified($this->user)->getJson(utxoQuery([chainAddress(1)], ['amount' => '-1']))->assertStatus(400);
    expect($node->asked)->toBe([]);

    $this->actingAsVerified($this->user)->getJson(utxoQuery(array_map('chainAddress', range(1, 100))))->assertOk();
    expect($node->asked[0])->toHaveCount(100);
});

test('errors are logged, not returned', function () {
    fakeChainNode(new RuntimeException('cannot read /root/.marscoin/marscoin.conf'));
    $this->actingAsVerified($this->user)->getJson(utxoQuery([chainAddress(1)]))
        ->assertStatus(500)->assertExactJson(['error' => 'UTXO selection failed. Please try again.']);

    Http::fake(['*' => Http::response(['error' => 'down'], 500)]);
    Process::fake(fn () => throw new RuntimeException('exec /usr/local/bin/marscoin-cli failed'));
    $this->actingAsVerified($this->user)->getJson('/api/mars-txhistory?address='.chainAddress(1))
        ->assertStatus(500)->assertExactJson(['error' => 'Transaction history unavailable']);
    $this->actingAsVerified($this->user)->getJson('/api/mars-txhistory?address=bad')->assertStatus(400);
});

test('broadcast takes only a hex transaction and returns the node\'s reason, not its internals', function () {
    $node = fakeChainNode(broadcast: ['txid' => null, 'error' => "error code: -26\nerror message:\ntxn-mempool-conflict"]);
    $this->actingAsVerified($this->user)->postJson('/api/broadcast', ['rawtx' => 'zz'])->assertStatus(400);
    $this->actingAsVerified($this->user)->postJson('/api/broadcast', ['rawtx' => ['0100']])->assertStatus(400);
    expect($node->asked)->toBe([]);

    $this->actingAsVerified($this->user)->postJson('/api/broadcast', ['rawtx' => '0100'])->assertStatus(500)->assertExactJson(['error' => 'txn-mempool-conflict']);

    fakeChainNode(broadcast: ['txid' => null, 'error' => 'error: Could not connect to the server 127.0.0.1:9332 (error code 1 - "EOF reached")']);
    $this->actingAsVerified($this->user)->postJson('/api/broadcast', ['rawtx' => '0100'])->assertStatus(500)->assertExactJson(['error' => 'Broadcast failed']);

    fakeChainNode(broadcast: ['txid' => str_repeat('a', 64)]);
    $this->actingAsVerified($this->user)->postJson('/api/broadcast', ['rawtx' => '0100'])->assertOk()->assertExactJson(['txid' => str_repeat('a', 64)]);
});

test('the three calls are rate limited per user', function (string $method, string $path, int $limit) {
    fakeChainNode(broadcast: ['txid' => str_repeat('a', 64)]);
    Http::fake(['*' => Http::response(['txs' => []], 200)]);
    $call = fn () => $method === 'post'
        ? $this->actingAsVerified($this->user)->postJson($path, ['rawtx' => '0100'])
        : $this->actingAsVerified($this->user)->getJson($path);

    for ($i = 0; $i < $limit; $i++) {
        expect($call()->status())->not->toBe(429);
    }
    $call()->assertStatus(429);
})->with([
    'utxos' => ['get', '/api/mars-utxo-multi?addresses[]=MAxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx&receiver_address=MBxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx&amount=1', 20],
    'history' => ['get', '/api/mars-txhistory?address=MAxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx', 120],
    'broadcast' => ['post', '/api/broadcast', 10],
]);
