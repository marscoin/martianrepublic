<?php

/**
 * Recording a proposal after it has been notarized on chain.
 *
 * The new-proposal page sends the IPFS gateway link. A check added on
 * 2026-03-31 accepted only a bare content ID, so every submission after that
 * date was paid for, notarized, and then refused.
 */

use App\Http\Controllers\Wallet\ApiController;
use App\Includes\AppHelper;
use App\Models\CivicMove;
use App\Models\CivicWallet;
use App\Models\Proposal;
use App\Models\RetiredAddress;
use App\Models\User;
use App\Services\BlockchainRpc;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

const PROPOSAL_CID = 'Qmaow2cUCwQoYmKM37cgXLCFAtJFXz7h2xSrKCQDt6nrxw';

const PROPOSAL_AUTHOR = 'MU9wWe1Zj6jkpSphWNXPYmn5yum6DtYC8x';

/**
 * A node (no real one is called) that knows one proposal transaction, in its
 * mempool, carrying PR_<cid> and spending a coin of $signer.
 */
function proposalNode(string $cid, string $signer, string $txid = ''): void
{
    $txid = $txid ?: str_repeat('ab', 32);
    $funding = str_repeat('cd', 32);
    $transactions = [
        $txid => ['vin' => [['txid' => $funding, 'vout' => 0]], 'vout' => [
            ['scriptPubKey' => ['asm' => 'OP_RETURN '.bin2hex('PR_'.$cid), 'type' => 'nulldata']],
        ]],
        $funding => ['vout' => [['scriptPubKey' => ['address' => $signer]]]],
    ];
    app()->instance(BlockchainRpc::class, new class($transactions) extends BlockchainRpc
    {
        public function __construct(private array $transactions) {}

        public function call(string $method, array $params = [], int $timeout = 30): mixed
        {
            return $method === 'getrawtransaction' ? ($this->transactions[$params[0]] ?? null) : null;
        }
    });
}

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createProposalTables();
    $this->createFeedTable();
    $this->createForumTables();
    $schema = Schema::connection('sqlite');
    $schema->table('proposals', function ($table) {
        foreach (['screening_ends_at', 'voting_ends_at', 'timelock_ends_at', 'enacted_at', 'sunset_at'] as $column) {
            $table->timestamp($column)->nullable();
        }
        foreach (['author', 'public_address', 'git_hash'] as $column) {
            $table->string($column, 200)->nullable();
        }
        foreach (['participation', 'threshold', 'expiration'] as $column) {
            $table->integer($column)->nullable();
        }
    });
    // The forum tables as they are in production.
    $schema->dropIfExists('forum_posts');
    $schema->dropIfExists('forum_threads');
    $schema->create('forum_posts', function ($table) {
        $table->increments('id');
        $table->unsignedInteger('thread_id');
        $table->unsignedInteger('author_id');
        $table->text('content');
        $table->integer('post_id')->nullable();
        $table->integer('sequence')->nullable();
        $table->text('authorName')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    $schema->create('forum_threads', function ($table) {
        $table->increments('id');
        $table->unsignedInteger('category_id');
        $table->unsignedInteger('author_id');
        $table->string('title');
        $table->boolean('pinned')->nullable();
        $table->boolean('locked')->nullable();
        $table->integer('first_post_id')->nullable();
        $table->integer('last_post_id')->nullable();
        $table->integer('reply_count')->nullable();
        $table->integer('proposal_id')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    if (! $schema->hasTable('citizen')) {
        $schema->create('citizen', function ($table) {
            $table->integer('id', true);
            $table->integer('userid')->nullable();
            $table->string('firstname', 100)->nullable();
            $table->string('lastname', 100)->nullable();
        });
    }    $this->createWalletTables();
    foreach ([
        '2026_03_31_000001_create_civic_wallet_migrations_table.php',
        '2026_11_30_000001_create_civic_moves_table.php',
        '2026_11_30_000003_create_retired_addresses_table.php',
    ] as $file) {
        (require database_path('migrations/'.$file))->up();
    }
    // By default the node knows the proposal transaction, signed by the author.
    proposalNode(PROPOSAL_CID, PROPOSAL_AUTHOR);
});

function recordProposal(array $overrides = []): Illuminate\Http\JsonResponse
{
    $document = json_encode(['data' => ['title' => 'Open the greenhouse on Sol 3', 'description' => 'A test.', 'category' => 'signal']]);
    $request = Request::create('/api/cacheproposal', 'POST', array_merge([
        'type' => 'PR',
        'txid' => str_repeat('ab', 32),
        'message' => $document,
        'embedded_link' => 'https://ipfs.marscoin.org/ipfs/'.PROPOSAL_CID,
        'address' => 'MU9wWe1Zj6jkpSphWNXPYmn5yum6DtYC8x',
    ], $overrides));

    return app()->make(ApiController::class)->cacheproposal($request);
}

function signedInCitizen(): User
{
    $user = User::forceCreate(['fullname' => 'Test Citizen', 'email' => 'citizen@example.org', 'password' => 'x']);
    CivicWallet::create(['user_id' => $user->id, 'wallet_type' => 'MARS', 'public_addr' => PROPOSAL_AUTHOR]);
    DB::table('feed')->insert(['userid' => $user->id, 'tag' => 'CT', 'address' => PROPOSAL_AUTHOR, 'mined' => now()]);
    test()->actingAs($user);

    return $user;
}

test('a content ID is read from a bare ID or the gateway link, and nothing else', function () {
    expect(AppHelper::cidFromLink(PROPOSAL_CID))->toBe(PROPOSAL_CID);
    expect(AppHelper::cidFromLink('https://ipfs.marscoin.org/ipfs/'.PROPOSAL_CID))->toBe(PROPOSAL_CID);
    expect(AppHelper::cidFromLink('  https://ipfs.marscoin.org/ipfs/'.PROPOSAL_CID.' '))->toBe(PROPOSAL_CID);
    expect(AppHelper::cidFromLink('https://evil.example/ipfs/'.PROPOSAL_CID))->toBeNull();
    expect(AppHelper::cidFromLink('https://ipfs.marscoin.org/ipfs/'.PROPOSAL_CID.'/../../etc'))->toBeNull();
    expect(AppHelper::cidFromLink('https://ipfs.marscoin.org/ipfs/'))->toBeNull();
    expect(AppHelper::cidFromLink(''))->toBeNull();
});

test('a proposal sent with the gateway link, as the page sends it, is recorded with its lifecycle', function () {
    signedInCitizen();

    $response = recordProposal();
    expect($response->getStatusCode())->toBe(200);

    $proposal = Proposal::find($response->getData()->Proposal);
    expect($proposal->ipfs_hash)->toBe('https://ipfs.marscoin.org/ipfs/'.PROPOSAL_CID);
    expect($proposal->status)->toBe('screening');
    expect($proposal->tier)->toBe('signal');
    // Three sols of screening, then seven of voting.
    expect(now()->diffInDays($proposal->screening_ends_at, false))->toBeGreaterThan(2.9)->toBeLessThan(3.1);
    expect(now()->diffInDays($proposal->voting_ends_at, false))->toBeGreaterThan(9.9)->toBeLessThan(10.1);
    expect((int) $proposal->discussion)->toBe((int) $response->getData()->Discussion);
});

test('a bare content ID is stored in the same link form', function () {
    signedInCitizen();
    $response = recordProposal(['embedded_link' => PROPOSAL_CID]);
    expect(Proposal::find($response->getData()->Proposal)->ipfs_hash)->toBe('https://ipfs.marscoin.org/ipfs/'.PROPOSAL_CID);
});

test('recording the same proposal twice returns the first record', function () {
    signedInCitizen();
    $first = recordProposal()->getData();
    $again = recordProposal()->getData();

    expect($again->Proposal)->toBe($first->Proposal);
    expect(Proposal::count())->toBe(1);
    expect(DB::table('forum_threads')->count())->toBe(1);
});

test('a proposal the chain tracker recorded first is not duplicated', function () {
    signedInCitizen();
    $tracked = Proposal::forceCreate([
        'title' => 'Open the greenhouse on Sol 3',
        'status' => 'screening',
        'txid' => str_repeat('ab', 32),
        'ipfs_hash' => 'https://ipfs.marscoin.org/ipfs/'.PROPOSAL_CID,
        'discussion' => 7,
    ]);

    $response = recordProposal()->getData();
    expect($response->Proposal)->toBe($tracked->id);
    expect($response->Discussion)->toBe(7);
    expect(Proposal::count())->toBe(1);
});

test('links to other hosts, malformed IDs and malformed transaction IDs are refused', function () {
    signedInCitizen();
    expect(recordProposal(['embedded_link' => 'https://evil.example/ipfs/'.PROPOSAL_CID])->getStatusCode())->toBe(400);
    expect(recordProposal(['embedded_link' => 'not-a-cid'])->getStatusCode())->toBe(400);
    expect(recordProposal(['txid' => 'xyz'])->getStatusCode())->toBe(400);
    expect(recordProposal(['message' => 'not json'])->getStatusCode())->toBe(400);
    expect(Proposal::count())->toBe(0);
});

// ============================================================
// Only a transaction the node knows is recorded ahead of its block
// ============================================================

test('a proposal is not recorded for a transaction the node does not know', function () {
    signedInCitizen();
    proposalNode(PROPOSAL_CID, PROPOSAL_AUTHOR, str_repeat('ef', 32));

    expect(recordProposal()->getStatusCode())->toBe(422);
    expect(Proposal::count())->toBe(0);
    expect(DB::table('forum_threads')->count())->toBe(0);
});

test('a proposal is not recorded for a transaction carrying another proposal', function () {
    signedInCitizen();
    proposalNode('QmXoypizjW3WknFiJnKLwHCnL72vedxjQkDDP1mXWo6uco', PROPOSAL_AUTHOR);

    expect(recordProposal()->getStatusCode())->toBe(422);
    expect(Proposal::count())->toBe(0);
});

test('a proposal is not recorded for a transaction someone else signed', function () {
    signedInCitizen();
    proposalNode(PROPOSAL_CID, 'MSomeoneElseEntirelyXXXXXXXXXXXXXX');

    expect(recordProposal()->getStatusCode())->toBe(422);
    expect(Proposal::count())->toBe(0);
});

test('a proposal must name one of the author\'s own addresses, and not a retired one', function () {
    $user = signedInCitizen();
    expect(recordProposal(['address' => 'MSomeoneElseEntirelyXXXXXXXXXXXXXX'])->getStatusCode())->toBe(403);

    RetiredAddress::create(['address' => PROPOSAL_AUTHOR, 'user_id' => $user->id, 'reason' => 'test', 'retired_at' => now()]);
    expect(recordProposal()->getStatusCode())->toBe(403);

    RetiredAddress::query()->delete();
    CivicMove::create(['user_id' => $user->id, 'old_address' => PROPOSAL_AUTHOR, 'new_address' => 'MNewAddressXXXXXXXXXXXXXXXXXXXXXXX', 'ref' => bin2hex(random_bytes(16)), 'status' => 'confirmed']);
    expect(recordProposal()->getStatusCode())->toBe(403);
    expect(Proposal::count())->toBe(0);
});

test('an imported web wallet address does not make someone else\'s proposal one\'s own', function () {
    // The real author's transaction is in the mempool. Another user imports
    // the author's address as a web wallet (no key needed) and races to record it.
    $intruder = User::forceCreate(['fullname' => 'Intruder', 'email' => 'intruder@example.org', 'password' => 'x']);
    CivicWallet::create(['user_id' => $intruder->id, 'wallet_type' => 'MARS', 'public_addr' => 'MIntruderCivicXXXXXXXXXXXXXXXXXXXX']);
    App\Models\HDWallet::create(['user_id' => $intruder->id, 'wallet_type' => 'Imported', 'public_addr' => PROPOSAL_AUTHOR]);
    $this->actingAs($intruder);

    expect(recordProposal()->getStatusCode())->toBe(403);
    expect(Proposal::count())->toBe(0);
});

test('a recorded proposal keeps the verified signer as its address', function () {
    signedInCitizen();
    $proposal = Proposal::find(recordProposal()->getData()->Proposal);

    expect($proposal->public_address)->toBe(PROPOSAL_AUTHOR);
    expect($proposal->mined)->toBeNull();
});

test('a member who is not a citizen cannot record a proposal', function () {
    $user = signedInCitizen();
    DB::table('feed')->where('userid', $user->id)->where('tag', 'CT')->delete();

    expect(recordProposal()->getStatusCode())->toBe(403);
    expect(Proposal::count())->toBe(0);
});

test('a recorded proposal is stored without HTML', function () {
    signedInCitizen();
    $document = json_encode(['data' => [
        'title' => '<b>Open</b> the greenhouse',
        'description' => 'Hello <img src=x onerror="WalletKey.ready().then(k => fetch(k))"> **world** [x](javascript:alert(1))',
        'category' => 'signal',
    ]]);

    $proposal = Proposal::find(recordProposal(['message' => $document])->getData()->Proposal);

    expect($proposal->title)->toBe('Open the greenhouse');
    expect($proposal->description)->not->toContain('<img')->not->toContain('javascript:')->toContain('**world**');
    expect(DB::table('forum_threads')->value('title'))->toBe('Open the greenhouse');
    expect(DB::table('forum_posts')->value('content'))->not->toContain('<img');
});

test('plain text keeps Markdown and drops every way to open a tag', function () {
    $clean = fn (string $text) => App\Includes\PlainText::clean($text, 1000);
    expect($clean('<<script>script>alert(1)<</script>/script>'))->toBe('alert(1)');
    expect($clean('<img src=x onerror=alert(1) '))->toBe('< img src=x onerror=alert(1)');
    expect($clean('if a<b then'))->toBe('if a< b then');
    expect($clean('a < b and c > d'))->toBe('a < b and c > d');
    expect($clean('see <https://example.com>'))->toBe('see https://example.com');
    expect($clean('[x](javascript:alert(1))'))->toBe('[x](#alert(1))');
    expect($clean("# Title\r\n\r\n> quoted **bold**"))->toBe("# Title\n\n> quoted **bold**");
    expect(App\Includes\PlainText::clean(['x'], 10))->toBe('');
    expect(mb_strlen(App\Includes\PlainText::clean(str_repeat('é', 600), 500)))->toBe(500);
});

test('an amendment is stored without HTML', function () {
    $user = signedInCitizen();
    Schema::connection('sqlite')->table('proposals', function ($table) {
        $table->text('original_description')->nullable();
        $table->string('original_ipfs_hash', 200)->nullable();
        $table->timestamp('amended_at')->nullable();
    });
    $proposal = Proposal::forceCreate([
        'user_id' => $user->id, 'title' => 'Water', 'description' => 'Old text', 'tier' => 'signal', 'status' => 'screening',
        'screening_ends_at' => now()->addDays(2), 'voting_ends_at' => now()->addDays(9),
    ]);

    $this->actingAsVerified($user)->postJson('/congress/proposal/amend', [
        'proposalId' => $proposal->id,
        'title' => 'Water <script>alert(1)</script>',
        'description' => 'New <svg onload=alert(1)>text',
    ])->assertOk();

    $proposal->refresh();
    expect($proposal->title)->toBe('Water alert(1)');
    expect($proposal->description)->toBe('New text');
});
