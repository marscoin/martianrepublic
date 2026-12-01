<?php

/**
 * Citizen-approved civic identity moves, read back for the app
 * (MarsWallet docs/CIVIC_MOVE_SPEC.md): the requests a citizen may act on,
 * one request by its transaction, and the citizen's to-do list. The tracker
 * writes these tables; the API only reads them.
 */

use App\Includes\MarscoinECDSA;
use App\Models\Ballot;
use App\Models\Citizen;
use App\Models\CivicWallet;
use App\Models\Feed;
use App\Models\MSession;
use App\Models\Profile;
use App\Models\RetiredAddress;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createWalletTables();
    $this->createCitizenTable();
    $this->createFeedTable();
    $this->createProposalTables();
    $this->createBallotTable();
    Schema::table('proposals', function ($table) {
        $table->timestamp('screening_ends_at')->nullable();
        $table->timestamp('voting_ends_at')->nullable();
    });
    foreach ([
        '2025_01_26_202544_create_personal_access_tokens_table.php',
        '2025_01_26_202544_create_mars_sessions_table.php',
        '2026_11_20_000001_add_s_to_mars_sessions_table.php',
        '2026_11_30_000005_add_expiry_to_mars_sessions_table.php',
        '2026_11_30_000007_add_browser_to_mars_sessions_table.php',
        '2026_03_31_000001_create_civic_wallet_migrations_table.php',
        '2026_11_30_000001_create_civic_moves_table.php',
        '2026_11_30_000002_add_session_epoch_to_users_table.php',
        '2026_11_30_000003_create_retired_addresses_table.php',
        '2026_11_30_000004_create_civic_move_requests_tables.php',
        '2026_11_30_000008_create_application_rejections_table.php',
    ] as $file) {
        (require database_path('migrations/'.$file))->up();
    }
    Carbon::setTestNow(Carbon::parse('2026-11-30 12:00:00', 'UTC'));
});

afterEach(fn () => Carbon::setTestNow());

function moveAddress(): string
{
    static $n = 0;
    $n++;

    return 'M'.str_pad(strtr(base_convert((string) $n, 10, 36), '0lIO', 'abcd'), 33, 'x', STR_PAD_LEFT);
}

/** An account with a civic address; a citizen unless told otherwise. */
function mover(string $first, array $options = []): array
{
    $address = $options['address'] ?? moveAddress();
    $user = User::create(['fullname' => $first.' Example', 'email' => strtolower($first).rand(1000, 99999).'@example.com', 'password' => Hash::make('x')]);
    Profile::create(['userid' => $user->id, 'citizen' => ($options['citizen'] ?? true) ? 1 : 0, 'general_public' => 1, 'endorse_cnt' => $options['endorse_cnt'] ?? 0]);
    CivicWallet::create(['user_id' => $user->id, 'wallet_type' => 'MARS', 'public_addr' => $address, 'encrypted_seed' => 'secret-encrypted-seed']);
    (new Citizen)->forceFill([
        'userid' => $user->id, 'public_address' => $address, 'firstname' => $first, 'lastname' => 'Example',
        'displayname' => $options['displayname'] ?? null, 'avatar_link' => $options['avatar'] ?? null,
    ])->save();

    return ['user' => $user, 'address' => $address];
}

function openRequest(array $subject, array $columns = []): object
{
    $id = DB::table('civic_move_requests')->insertGetId(array_merge([
        'txid' => bin2hex(random_bytes(32)), 'cid' => 'Qm'.str_repeat('x', 44), 'user_id' => $subject['user']->id,
        'old_address' => $subject['address'], 'new_address' => moveAddress(), 'note' => 'New phone.',
        'opened_height' => 1000, 'opened_at' => '2026-11-30 10:00:00', 'status' => 'pending',
        'created_at' => now(), 'updated_at' => now(),
    ], $columns));

    return DB::table('civic_move_requests')->find($id);
}

function moveVote(object $request, array $voter, bool $approve = true): void
{
    DB::table('civic_move_votes')->insert([
        'request_id' => $request->id, 'voter_user_id' => $voter['user']->id, 'voter_address' => $voter['address'],
        'approve' => $approve, 'txid' => bin2hex(random_bytes(32)), 'height' => 1001, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

// ---------------------------------------------------------------------------
// GET /api/civic/move-requests
// ---------------------------------------------------------------------------

test('the move requests a citizen may act on need a sign-in', function () {
    $this->getJson('/api/civic/move-requests')->assertStatus(401);
});

test('a citizen sees open requests of others, newest first, in the app\'s shape', function () {
    $me = mover('Yanina');
    $ada = mover('Ada', ['displayname' => 'Ada of Jezero', 'avatar' => 'https://ipfs.marscoin.org/ipfs/QmAda']);
    $bob = mover('Bob', ['avatar' => 'http://insecure.example/bob.png']);
    $carol = mover('Carol');
    $older = openRequest($ada, ['opened_height' => 900]);
    $newer = openRequest($bob, ['opened_height' => 1100, 'status' => 'contested', 'note' => null]);
    moveVote($older, $me);
    moveVote($older, $carol, false);
    moveVote($newer, $carol);

    $response = $this->actingAs($me['user'], 'sanctum')->getJson('/api/civic/move-requests')->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
    expect($response->json())->toBe([
        [
            'txid' => $newer->txid,
            'user' => ['id' => $bob['user']->id, 'name' => 'Bob Example', 'avatar' => null],
            'old' => $bob['address'], 'new' => $newer->new_address, 'note' => '',
            'requested_at' => '2026-11-30T10:00:00Z', 'approvals' => 1, 'objections' => 0, 'needed' => 2,
            'window_ends_at' => '2026-12-01T10:36:00Z', 'status' => 'contested', 'my_vote' => null,
        ],
        [
            'txid' => $older->txid,
            'user' => ['id' => $ada['user']->id, 'name' => 'Ada of Jezero', 'avatar' => 'https://ipfs.marscoin.org/ipfs/QmAda'],
            'old' => $ada['address'], 'new' => $older->new_address, 'note' => 'New phone.',
            'requested_at' => '2026-11-30T10:00:00Z', 'approvals' => 1, 'objections' => 1, 'needed' => 2,
            'window_ends_at' => '2026-12-01T10:36:00Z', 'status' => 'pending', 'my_vote' => 'approve',
        ],
    ]);
});

test('a citizen does not see their own request, nor closed ones', function () {
    $me = mover('Yanina');
    $ada = mover('Ada');
    openRequest($me);
    foreach (['applied', 'rejected', 'expired'] as $status) {
        openRequest($ada, ['status' => $status]);
    }
    $open = openRequest($ada);

    $this->actingAs($me['user'], 'sanctum')->getJson('/api/civic/move-requests')
        ->assertOk()->assertJsonCount(1)->assertJsonPath('0.txid', $open->txid);
});

test('only citizens may act on move requests', function () {
    $resident = mover('Resident', ['citizen' => false]);
    openRequest(mover('Ada'));

    $this->actingAs($resident['user'], 'sanctum')->getJson('/api/civic/move-requests')->assertOk()->assertExactJson([]);
});

test('my_vote is the signed-in citizen\'s own vote, never another\'s', function () {
    $me = mover('Yanina');
    $other = mover('Olga');
    $request = openRequest(mover('Ada'));
    moveVote($request, $other, false);

    $this->actingAs($me['user'], 'sanctum')->getJson('/api/civic/move-requests')->assertJsonPath('0.my_vote', null);
    $this->actingAs($other['user'], 'sanctum')->getJson('/api/civic/move-requests')->assertJsonPath('0.my_vote', 'object');
});

test('votes are counted as the tracker counts them', function () {
    $me = mover('Yanina');
    $ada = mover('Ada');
    $request = openRequest($ada);
    moveVote($request, mover('Counted'));
    $retired = mover('Retired');
    moveVote($request, $retired);
    RetiredAddress::create(['address' => $retired['address'], 'user_id' => $retired['user']->id, 'reason' => 'key stolen', 'retired_at' => now()]);
    moveVote($request, mover('Resident', ['citizen' => false]));
    $moved = mover('Moved');
    moveVote($request, $moved);
    CivicWallet::where('user_id', $moved['user']->id)->update(['public_addr' => moveAddress()]);
    Citizen::where('userid', $moved['user']->id)->update(['public_address' => null]);
    moveVote($request, $ada);  // the subject (the tracker never records it; never counted either)
    $chainCitizen = mover('Chain', ['citizen' => false]);
    (new Feed)->forceFill(['userid' => $chainCitizen['user']->id, 'tag' => 'CT', 'txid' => 'ct', 'mined' => now()])->save();
    moveVote($request, $chainCitizen, false);

    $this->actingAs($me['user'], 'sanctum')->getJson('/api/civic/move-requests')
        ->assertJsonPath('0.approvals', 1)->assertJsonPath('0.objections', 1);
});

test('the approvals needed follow the endorsement threshold', function () {
    $me = mover('Yanina');
    openRequest(mover('Ada'));
    foreach (range(1, 40) as $i) {
        Profile::create(['userid' => 1000 + $i, 'citizen' => 1]);
    }
    // 42 citizens: 10% is 4.
    $this->actingAs($me['user'], 'sanctum')->getJson('/api/civic/move-requests')->assertJsonPath('0.needed', 4);
    foreach (range(41, 80) as $i) {
        Profile::create(['userid' => 1000 + $i, 'citizen' => 1]);
    }
    $this->actingAs($me['user'], 'sanctum')->getJson('/api/civic/move-requests')->assertJsonPath('0.needed', 5);
});

test('the move requests list is rate limited per account', function () {
    $me = mover('Yanina');
    for ($i = 0; $i < 30; $i++) {
        $this->actingAs($me['user'], 'sanctum')->getJson('/api/civic/move-requests')->assertOk();
    }
    $this->actingAs($me['user'], 'sanctum')->getJson('/api/civic/move-requests')->assertStatus(429);
});

// ---------------------------------------------------------------------------
// GET /api/civic/move-requests/{txid}
// ---------------------------------------------------------------------------

test('one request is public, in any state, without anyone\'s vote', function () {
    $ada = mover('Ada', ['displayname' => 'Ada of Jezero']);
    $voter = mover('Yanina');
    $request = openRequest($ada, ['status' => 'applied', 'applied_height' => 1720, 'applied_at' => '2026-12-01 11:00:00']);
    moveVote($request, $voter);

    foreach ([null, $voter['user']] as $who) {
        $response = ($who ? $this->actingAs($who, 'sanctum') : $this)->getJson("/api/civic/move-requests/{$request->txid}")->assertOk();
        expect($response->headers->get('Cache-Control'))->toContain('no-store');
        expect($response->json())->toBe([
            'txid' => $request->txid,
            'user' => ['id' => $ada['user']->id, 'name' => 'Ada of Jezero', 'avatar' => null],
            'old' => $ada['address'], 'new' => $request->new_address, 'note' => 'New phone.',
            'requested_at' => '2026-11-30T10:00:00Z', 'approvals' => 1, 'objections' => 0, 'needed' => 2,
            'window_ends_at' => '2026-12-01T10:36:00Z', 'status' => 'applied',
        ]);
        expect($response->getContent())->not->toContain('secret-encrypted-seed')->not->toContain($ada['user']->email);
    }
});

test('an unknown or malformed transaction id is not found', function () {
    $request = openRequest(mover('Ada'));
    foreach ([str_repeat('e', 64), strtoupper($request->txid), substr($request->txid, 1), $request->txid.'0', 'nonsense', '1%20OR%201=1'] as $txid) {
        $this->getJson("/api/civic/move-requests/{$txid}")->assertNotFound();
    }
});

test('one request is rate limited per address', function () {
    $request = openRequest(mover('Ada'));
    for ($i = 0; $i < 60; $i++) {
        $this->getJson("/api/civic/move-requests/{$request->txid}")->assertOk();
    }
    $this->getJson("/api/civic/move-requests/{$request->txid}")->assertStatus(429);
});

// ---------------------------------------------------------------------------
// GET /api/civic/todo
// ---------------------------------------------------------------------------

function proposal(string $title, array $columns = []): int
{
    return DB::table('proposals')->insertGetId(array_merge([
        'title' => $title, 'status' => 'voting', 'mined' => '2026-11-20 00:00:00',
        'screening_ends_at' => '2026-11-23 00:00:00', 'voting_ends_at' => '2026-12-04 00:00:00',
        'created_at' => now(), 'updated_at' => now(),
    ], $columns));
}

/** An applicant whose GP record is mined; with a photo unless told otherwise. */
function applicantFor(string $first, array $options = []): array
{
    $who = mover($first, ['citizen' => false] + $options + ['avatar' => 'https://ipfs.marscoin.org/ipfs/Qm'.$first]);
    (new Feed)->forceFill(['userid' => $who['user']->id, 'address' => $who['address'], 'tag' => 'GP', 'txid' => 'gp'.$who['user']->id,
        'mined' => $options['applied'] ?? '2026-11-29 00:00:00'])->save();

    return $who;
}

test('the to-do list needs a sign-in', function () {
    $this->getJson('/api/civic/todo')->assertStatus(401);
});

test('a citizen\'s to-do: moves to answer, proposals to vote on, applicants to endorse, most urgent first', function () {
    $me = mover('Yanina');
    $ada = mover('Ada', ['displayname' => 'Ada of Jezero']);
    $move = openRequest($ada);
    $answered = openRequest(mover('Bob'));
    moveVote($answered, $me, false);
    openRequest($me);  // my own

    $soon = proposal('Open the greenhouse', ['voting_ends_at' => '2026-12-02 00:00:00']);
    $later = proposal('Build a road', ['voting_ends_at' => '2026-12-10 00:00:00']);
    $voted = proposal('Already voted');
    Ballot::create(['userid' => $me['user']->id, 'proposalid' => $voted, 'status' => 'used']);
    $received = proposal('Ballot received, not cast');
    Ballot::create(['userid' => $me['user']->id, 'proposalid' => $received, 'status' => 'received']);
    proposal('Still in screening', ['screening_ends_at' => '2026-12-01 00:00:00']);
    proposal('Closed', ['status' => 'passed', 'voting_ends_at' => '2026-11-29 00:00:00']);
    proposal('Never mined', ['mined' => null]);

    $applicant = applicantFor('Cyrus', ['endorse_cnt' => 1]);
    $endorsed = applicantFor('Dana');
    (new Feed)->forceFill(['userid' => $me['user']->id, 'address' => $me['address'], 'tag' => 'ED', 'message' => $endorsed['address'], 'txid' => 'ed1', 'mined' => now()])->save();
    $retired = applicantFor('Eve');
    RetiredAddress::create(['address' => $retired['address'], 'reason' => 'key stolen', 'retired_at' => now()]);
    $alreadyCitizen = applicantFor('Fay');
    (new Feed)->forceFill(['userid' => $alreadyCitizen['user']->id, 'tag' => 'CT', 'txid' => 'ct-fay', 'mined' => now()])->save();
    mover('Gus', ['citizen' => false]);  // never applied on chain

    $response = $this->actingAs($me['user'], 'sanctum')->getJson('/api/civic/todo')->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
    expect($response->json())->toBe([
        ['kind' => 'approve-move', 'title' => 'Ada of Jezero asks to move their civic identity',
            'detail' => 'Approve only if you have confirmed with them directly. 0 of 2 approvals so far.',
            'due_at' => '2026-12-01T10:36:00Z', 'ref' => $move->txid],
        ['kind' => 'vote', 'title' => 'Vote: Open the greenhouse', 'detail' => 'Voting is open on this proposal.',
            'due_at' => '2026-12-02T00:00:00Z', 'ref' => (string) $soon],
        ['kind' => 'vote', 'title' => 'Vote: Ballot received, not cast', 'detail' => 'Voting is open on this proposal.',
            'due_at' => '2026-12-04T00:00:00Z', 'ref' => (string) $received],
        ['kind' => 'vote', 'title' => 'Vote: Build a road', 'detail' => 'Voting is open on this proposal.',
            'due_at' => '2026-12-10T00:00:00Z', 'ref' => (string) $later],
        ['kind' => 'endorse', 'title' => 'Endorse Cyrus Example', 'detail' => 'Applied for citizenship. 1 of 2 endorsements so far.',
            'due_at' => null, 'ref' => $applicant['address']],
    ]);
});

test('an applicant without a photo is not listed to endorse', function () {
    $me = mover('Yanina');
    $withPhoto = applicantFor('Cyrus');
    applicantFor('Dana', ['avatar' => null]);
    applicantFor('Eve', ['avatar' => '']);

    $items = $this->actingAs($me['user'], 'sanctum')->getJson('/api/civic/todo')->assertOk()->json();

    expect(collect($items)->pluck('ref')->all())->toBe([$withPhoto['address']]);
});

test('test accounts are not listed to endorse', function (array $options) {
    $me = mover('Yanina');
    $real = applicantFor('Cyrus');
    applicantFor('Dana', $options);

    $items = $this->actingAs($me['user'], 'sanctum')->getJson('/api/civic/todo')->assertOk()->json();

    expect(collect($items)->pluck('ref')->all())->toBe([$real['address']]);
})->with([
    'display name' => [['displayname' => 'Test New']],
    'inside a word, upper case' => [['displayname' => 'MobileTEST']],
]);

test('test in the first or account name also keeps an applicant off the to-do', function () {
    $me = mover('Yanina');
    $real = applicantFor('Cyrus');
    applicantFor('Testa');
    $account = applicantFor('Dana');
    User::where('id', $account['user']->id)->update(['fullname' => 'qa test']);

    $items = $this->actingAs($me['user'], 'sanctum')->getJson('/api/civic/todo')->assertOk()->json();

    expect(collect($items)->pluck('ref')->all())->toBe([$real['address']]);
});

test('an applicant whose video was sent back is not listed to endorse until they record it again', function () {
    $me = mover('Yanina');
    $ada = applicantFor('Ada');
    $bob = applicantFor('Bob');
    foreach ([$ada, $bob] as $who) {
        Citizen::where('userid', $who['user']->id)->update(['liveness_link' => null]);
        DB::table('application_rejections')->insert([
            'applicant_user_id' => $who['user']->id, 'field' => 'liveness_link', 'reason' => 'Video is missing or incomplete',
            'reporter_user_id' => $me['user']->id, 'created_at' => now(),
        ]);
    }
    Citizen::where('userid', $bob['user']->id)->update(['liveness_link' => 'https://ipfs.marscoin.org/ipfs/QmNewVideo']);

    $items = $this->actingAs($me['user'], 'sanctum')->getJson('/api/civic/todo')->assertOk()->json();

    expect(collect($items)->pluck('ref')->all())->toBe([$bob['address']]);
});

test('the to-do list is sorted by due time: the move after the vote when the vote closes first', function () {
    $me = mover('Yanina');
    proposal('Closes tonight', ['voting_ends_at' => '2026-11-30 20:00:00']);
    openRequest(mover('Ada'));

    expect(collect($this->actingAs($me['user'], 'sanctum')->getJson('/api/civic/todo')->json())->pluck('kind')->all())
        ->toBe(['vote', 'approve-move']);
});

test('a move whose window has passed is due when it expires', function () {
    $me = mover('Yanina');
    openRequest(mover('Ada'), ['opened_at' => '2026-11-20 00:00:00']);

    $this->actingAs($me['user'], 'sanctum')->getJson('/api/civic/todo')
        ->assertJsonPath('0.due_at', Carbon::parse('2026-11-20 00:00:00', 'UTC')->addSeconds(21600 * 123)->toIso8601ZuluString());
});

test('the to-do list holds at most ten items', function () {
    $me = mover('Yanina');
    foreach (range(1, 12) as $i) {
        proposal("Proposal {$i}");
        applicantFor("Applicant{$i}");
    }

    $items = $this->actingAs($me['user'], 'sanctum')->getJson('/api/civic/todo')->assertOk()->json();
    expect($items)->toHaveCount(10);
    expect(collect($items)->pluck('kind')->unique()->values()->all())->toBe(['vote']);
});

test('a resident who is not a citizen has nothing to approve, vote on or endorse', function () {
    $resident = mover('Resident', ['citizen' => false]);
    openRequest(mover('Ada'));
    proposal('Open the greenhouse');
    applicantFor('Cyrus');

    $this->actingAs($resident['user'], 'sanctum')->getJson('/api/civic/todo')->assertOk()->assertExactJson([]);
});

test('the to-do list is rate limited per account', function () {
    $me = mover('Yanina');
    for ($i = 0; $i < 30; $i++) {
        $this->actingAs($me['user'], 'sanctum')->getJson('/api/civic/todo')->assertOk();
    }
    $this->actingAs($me['user'], 'sanctum')->getJson('/api/civic/todo')->assertStatus(429);
});

// ---------------------------------------------------------------------------
// The public feed, and sign-in with an awaited new address
// ---------------------------------------------------------------------------

test('the feed includes move requests, approvals and objections', function () {
    $ada = mover('Ada');
    $voter = mover('Yanina');
    $request = openRequest($ada);
    foreach ([
        [$request->new_address, $ada, 'MV', "Move requested: {$ada['address']} -> {$request->new_address}", $request->txid],
        [$voter['address'], $voter, 'MA', $request->txid, str_repeat('a', 64)],
        [$voter['address'], $voter, 'MX', $request->txid, str_repeat('b', 64)],
        [$ada['address'], $ada, 'MV', "Move applied: {$ada['address']} -> {$request->new_address}", $request->txid],
    ] as $i => [$address, $who, $tag, $message, $txid]) {
        (new Feed)->forceFill(['address' => $address, 'userid' => $who['user']->id, 'tag' => $tag, 'message' => $message, 'txid' => $txid,
            'blockid' => 1000 + $i, 'mined' => Carbon::parse('2026-11-30 10:00:00')->addMinutes($i)])->save();
    }

    $rows = collect($this->getJson('/api/feed')->assertOk()->json('data'));

    expect($rows->pluck('tag')->all())->toBe(['MV', 'MX', 'MA', 'MV']);
    expect($rows->firstWhere('tag', 'MA'))->toMatchArray(['message' => $request->txid, 'blockid' => 1001, 'userid' => $voter['user']->id]);
});

test('the new address of an open move cannot become an account of its own on sign-in', function () {
    $ada = mover('Ada');
    $key = new MarscoinECDSA;
    $key->generateRandomPrivateKey();
    $request = openRequest($ada, ['new_address' => $key->getAddress()]);
    $users = User::count();
    $signIn = function () use ($key) {
        $t = time();
        $message = 'https://martianrepublic.org/api/token?a='.$key->getAddress().'&t='.$t;

        return $this->postJson('/api/token', ['a' => $key->getAddress(), 't' => $t, 'm' => $message, 's' => $key->signMessage($message, true)]);
    };
    Carbon::setTestNow();

    $signIn()->assertStatus(403)->assertJsonPath('error', fn ($error) => str_contains($error, 'waiting for a civic identity move'));
    (new MSession)->forceFill(['sid' => 'sid-awaited', 'v' => '', 's' => $key->getAddress(), 'created_at' => now(), 'signed_at' => now()])->save();
    $this->withSession([MSession::SESSION_KEY => 'sid-awaited'])->get('/api/wauth')->assertRedirect('/login');
    expect(session('errors')->first())->toBe('This address is waiting for a civic identity move to be approved. Sign in with your current civic wallet until then.');
    expect(User::count())->toBe($users);
    expect(CivicWallet::where('public_addr', $key->getAddress())->exists())->toBeFalse();

    // Once the tracker has applied the move, the new address signs in to the moved account.
    DB::table('civic_move_requests')->where('id', $request->id)->update(['status' => 'applied']);
    CivicWallet::where('user_id', $ada['user']->id)->update(['public_addr' => $key->getAddress()]);
    $signIn()->assertOk()->assertJsonStructure(['token']);
    expect($ada['user']->tokens()->count())->toBe(1);
    expect(User::count())->toBe($users);
});

test('a closed request no longer holds its new address', function () {
    $key = new MarscoinECDSA;
    $key->generateRandomPrivateKey();
    openRequest(mover('Ada'), ['new_address' => $key->getAddress(), 'status' => 'expired']);
    Carbon::setTestNow();
    $t = time();
    $message = 'https://martianrepublic.org/api/token?a='.$key->getAddress().'&t='.$t;

    $this->postJson('/api/token', ['a' => $key->getAddress(), 't' => $t, 'm' => $message, 's' => $key->signMessage($message, true)])
        ->assertOk()->assertJsonStructure(['token']);
});
