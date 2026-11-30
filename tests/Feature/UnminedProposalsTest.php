<?php

/**
 * php artisan proposals:unmined: proposals with mined NULL whose
 * transaction is in a block after all. Read only.
 */

use App\Services\BlockchainRpc;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

const UNMINED_CID = 'Qmaow2cUCwQoYmKM37cgXLCFAtJFXz7h2xSrKCQDt6nrxw';

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createProposalTables();
    Schema::connection('sqlite')->table('proposals', function ($table) {
        $table->string('public_address', 128)->nullable();
    });
    $record = 'OP_RETURN '.bin2hex('PR_'.UNMINED_CID);
    $this->app->instance(BlockchainRpc::class, new class($record) extends BlockchainRpc
    {
        public function __construct(private string $record) {}

        public function call(string $method, array $params = [], int $timeout = 30): mixed
        {
            $txs = [
                str_repeat('a', 64) => ['confirmations' => 40, 'blockhash' => str_repeat('b', 64), 'blocktime' => 1795000000,
                    'vout' => [['scriptPubKey' => ['asm' => $this->record]]]],
                str_repeat('c', 64) => ['confirmations' => 0, 'vout' => []],
            ];

            return match ($method) {
                'getrawtransaction' => $txs[$params[0]] ?? null,
                'getblockheader' => ['height' => 3460001],
                default => null,
            };
        }
    });
    foreach ([[8, 'a'], [11, 'c'], [14, 'd']] as [$id, $tx]) {
        DB::table('proposals')->insert(['id' => $id, 'title' => "P{$id}", 'status' => 'screening', 'txid' => str_repeat($tx, 64),
            'ipfs_hash' => 'https://ipfs.marscoin.org/ipfs/'.UNMINED_CID]);
    }
    DB::table('proposals')->insert(['id' => 20, 'title' => 'Mined', 'status' => 'voting', 'txid' => str_repeat('a', 64), 'mined' => now()]);
});

test('it lists unmined proposals whose transaction is in a block, with the block', function () {
    $this->artisan('proposals:unmined')
        ->expectsTable(
            ['proposal', 'author', 'status', 'txid', 'transaction', 'block', 'block time (UTC)', 'carries PR_<cid>'],
            [[8, '-', 'screening', str_repeat('a', 64), 'on chain', 3460001, '2026-11-18 11:06:40', 'yes']],
        )
        ->expectsOutputToContain('3 proposals with mined NULL; 1 of them have their transaction in a block.')
        ->assertSuccessful();
});

test('with --all it lists the others too, and it changes nothing', function () {
    $before = DB::table('proposals')->get()->toArray();

    $this->artisan('proposals:unmined', ['--all' => true])
        ->expectsOutputToContain('in the mempool')
        ->expectsOutputToContain('unknown to the node')
        ->assertSuccessful();

    expect(DB::table('proposals')->get()->toArray())->toEqual($before);
});
