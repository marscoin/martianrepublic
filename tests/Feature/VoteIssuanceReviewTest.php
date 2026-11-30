<?php

/**
 * php artisan votes:review-issuances: counted votes whose ballot issuance
 * fails the one-citizen-one-vote rule. Read only.
 */

use App\Console\Commands\ReviewVoteIssuancesCommand;
use App\Services\BlockchainRpc;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createWalletTables();
    $this->createCitizenTable();
    $this->createProposalTables();
    $this->createFeedTable();
    Schema::connection('sqlite')->table('votes', function ($table) {
        $table->string('ballot_txid', 64)->nullable();
        $table->integer('ballot_vout')->nullable();
        $table->integer('block')->nullable();
    });
    foreach ([
        '2026_03_31_000001_create_civic_wallet_migrations_table.php',
        '2026_11_30_000001_create_civic_moves_table.php',
        '2026_11_30_000003_create_retired_addresses_table.php',
    ] as $file) {
        (require database_path('migrations/'.$file))->up();
    }

    // A chain of transactions the fake node answers from.
    $this->chain = new class extends BlockchainRpc
    {
        public array $txs = [];

        private int $n = 0;

        public function __construct() {}

        public function call(string $method, array $params = [], int $timeout = 30): mixed
        {
            return $method === 'getrawtransaction' ? ($this->txs[$params[0]] ?? null) : null;
        }

        public function issuance(array $addresses): string
        {
            $vin = [];
            foreach ($addresses as $address) {
                $funding = $this->add([], [['value' => 1, 'scriptPubKey' => ['address' => $address]]]);
                $vin[] = ['txid' => $funding, 'vout' => 0];
            }

            return $this->add($vin, [['value' => 0.1, 'scriptPubKey' => ['address' => 'Mballot']]]);
        }

        private function add(array $vin, array $vout): string
        {
            $txid = str_pad(dechex(++$this->n), 64, '0', STR_PAD_LEFT);
            $this->txs[$txid] = ['txid' => $txid, 'vin' => $vin, 'vout' => $vout];

            return $txid;
        }
    };
    $this->app->instance(BlockchainRpc::class, $this->chain);
});

function reviewCitizen(int $userId, string $civic, array $web = []): void
{
    DB::table('civic_wallet')->insert(['user_id' => $userId, 'public_addr' => $civic]);
    foreach ($web as $address) {
        DB::table('hd_wallet')->insert(['user_id' => $userId, 'public_addr' => $address]);
    }
    DB::table('feed')->insert(['userid' => $userId, 'tag' => 'CT', 'address' => $civic, 'mined' => now()]);
}

function reviewVote(string $ballotTxid, int $id): void
{
    DB::table('votes')->insert(['id' => $id, 'proposal_id' => 14, 'vote' => 'Y', 'txid' => "vote{$id}", 'ballot_txid' => $ballotTxid, 'block' => 100 + $id]);
}

test('it lists votes whose issuance one citizen filled with web-wallet addresses', function () {
    reviewCitizen(1, 'Malice', ['Malice-web1', 'Malice-web2']);
    reviewCitizen(2, 'Mbob');
    reviewCitizen(3, 'Mcarol');
    $fair = $this->chain->issuance(['Malice', 'Mbob', 'Mcarol']);
    $stuffed = $this->chain->issuance(['Malice', 'Malice-web1', 'Malice-web2']);
    reviewVote($fair, 1);
    reviewVote($stuffed, 2);
    reviewVote($stuffed, 3);

    $this->artisan('votes:review-issuances')
        ->expectsOutputToContain("Malice-web1 is not a citizen's current civic address (it is an address of user 1)")
        ->expectsOutputToContain('3 votes with a ballot in 2 issuances checked; 2 would not count under the new rule.')
        ->assertSuccessful();
});

test('it reports retired addresses, non-citizens and too few participants', function () {
    reviewCitizen(1, 'Malice');
    reviewCitizen(2, 'Mbob');
    DB::table('civic_wallet')->insert(['user_id' => 3, 'public_addr' => 'Mcarol']); // no citizenship
    DB::table('retired_addresses')->insert(['address' => 'Mbob', 'user_id' => 2]);

    $command = app(ReviewVoteIssuancesCommand::class);
    expect($command->examineIssuance($this->chain, $this->chain->issuance(['Malice', 'Mbob', 'Mdave'])))->toBe('Mbob is retired');
    expect($command->examineIssuance($this->chain, $this->chain->issuance(['Malice', 'Mcarol', 'Mdave'])))->toBe('user 3 is not a citizen');
    expect($command->examineIssuance($this->chain, $this->chain->issuance(['Malice', 'Mcarol'])))->toBe('fewer than 3 participants');
    expect($command->examineIssuance($this->chain, str_repeat('e', 64)))->toBe('the issuance could not be read from the node');
});

test('it changes nothing', function () {
    reviewCitizen(1, 'Malice', ['Malice-web1', 'Malice-web2']);
    reviewVote($this->chain->issuance(['Malice', 'Malice-web1', 'Malice-web2']), 1);
    $before = DB::table('votes')->get()->toArray();

    $this->artisan('votes:review-issuances', ['--all' => true])->assertSuccessful();

    expect(DB::table('votes')->get()->toArray())->toEqual($before);
});
