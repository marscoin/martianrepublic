<?php

use App\Includes\MarscoinECDSA;
use App\Mail\CivicMoveConfirmMail;
use App\Mail\CivicMoveDoneMail;
use App\Models\Citizen;
use App\Models\CivicMove;
use App\Models\CivicWallet;
use App\Models\HDWallet;
use App\Models\MSession;
use App\Models\Profile;
use App\Models\RetiredAddress;
use App\Models\User;
use App\Services\CivicMove\CivicMoveService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createWalletTables();
    $this->createCitizenTable();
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
    ] as $file) {
        (require database_path('migrations/'.$file))->up();
    }
    config(['app.url' => 'https://www.martianrepublic.org']);
    config(['civic.move_enabled' => true]);
    Mail::fake();
});

/** A fresh test key. Never a real user's key. */
function moveKey(): MarscoinECDSA
{
    $key = new MarscoinECDSA;
    $key->generateRandomPrivateKey();

    return $key;
}

/** A citizen whose civic address is a test key, with an app sign-in. */
function moveCitizen(string $email = 'ada.vance@example.com'): array
{
    $key = moveKey();
    $address = $key->getAddress();
    $user = User::create(['fullname' => 'Ada Vance', 'email' => $email, 'password' => Hash::make('x')]);
    Profile::create(['userid' => $user->id, 'wallet_open' => 3, 'civic_wallet_open' => 4, 'has_application' => 1]);
    CivicWallet::create(['user_id' => $user->id, 'wallet_type' => 'MARS', 'public_addr' => $address, 'encrypted_seed' => 'old-encrypted-seed']);
    (new Citizen)->forceFill(['userid' => $user->id, 'public_address' => $address, 'firstname' => 'Ada', 'lastname' => 'Vance'])->save();

    return ['user' => $user, 'key' => $key, 'address' => $address];
}

/** The JSON body the app sends, signed by both keys. */
function moveBody(array $who, MarscoinECDSA $new, ?int $t = null, array $override = []): array
{
    $t ??= time();
    $message = CivicMoveService::message($who['address'], $new->getAddress(), $t);

    return array_merge([
        'old_address' => $who['address'],
        'new_address' => $new->getAddress(),
        't' => $t,
        'sig_old' => $who['key']->signMessage($message, true),
        'sig_new' => $new->signMessage($message, true),
    ], $override);
}

function requestMove($test, array $who, array $body)
{
    return $test->actingAs($who['user'], 'sanctum')->withHeader('User-Agent', 'MartianRepublic/2.1 (iPhone; iOS 18.1)')
        ->postJson('/api/civic/move', $body);
}

/** Requests a move and returns [move, emailed token]. */
function openMove($test, array $who, ?MarscoinECDSA $new = null): array
{
    $new ??= moveKey();
    requestMove($test, $who, moveBody($who, $new))->assertOk()->assertJsonPath('status', 'awaiting_email');
    $token = null;
    Mail::assertSent(CivicMoveConfirmMail::class, function (CivicMoveConfirmMail $mail) use (&$token) {
        $token = substr($mail->url, strrpos($mail->url, '/') + 1);

        return true;
    });

    return [CivicMove::latest('id')->first(), $token];
}

test('a signed request from the civic address waits for the emailed confirmation', function () {
    $who = moveCitizen();
    $new = moveKey();

    $response = requestMove($this, $who, moveBody($who, $new))->assertOk();

    $ref = $response->json('ref');
    expect($response->json())->toBe(['status' => 'awaiting_email', 'ref' => $ref, 'email_hint' => 'a***@e***.com']);
    expect($ref)->toMatch('/^[0-9a-f]{32}$/');

    $move = CivicMove::where('ref', $ref)->first();
    expect($move->user_id)->toBe($who['user']->id);
    expect($move->old_address)->toBe($who['address']);
    expect($move->new_address)->toBe($new->getAddress());
    expect($move->status)->toBe('awaiting_email');
    expect($move->requested_user_agent)->toBe('MartianRepublic/2.1 (iPhone; iOS 18.1)');
    expect($move->requested_ip)->toBe('127.0.0.1');
    expect($move->expires_at->timestamp)->toBeGreaterThan(now()->addHours(47)->timestamp)->toBeLessThanOrEqual(now()->addHours(48)->timestamp);

    // The raw token exists only in the email. The database keeps its hash.
    $sent = null;
    Mail::assertSent(CivicMoveConfirmMail::class, function (CivicMoveConfirmMail $mail) use (&$sent) {
        $sent = $mail;

        return $mail->hasTo('ada.vance@example.com') && count($mail->to) === 1;
    });
    Mail::assertSentCount(1);
    expect($sent->url)->toMatch('#^https://www\.martianrepublic\.org/civic/move/[0-9a-f]{64}$#');
    $token = substr($sent->url, -64);
    expect($move->token_hash)->toBe(hash('sha256', $token));
    expect($response->getContent())->not->toContain($token);
    expect(json_encode(DB::table('civic_moves')->get()))->not->toContain($token);
    expect($sent->render())->toContain($sent->url)->toContain($who['address'])->toContain($new->getAddress());

    // Nothing has moved yet.
    expect(CivicWallet::where('user_id', $who['user']->id)->value('public_addr'))->toBe($who['address']);
});

test('the link in the email ignores a forged Host header', function () {
    $who = moveCitizen();
    $this->actingAs($who['user'], 'sanctum')->withHeader('Host', 'evil.example')
        ->postJson('http://evil.example/api/civic/move', moveBody($who, moveKey()))->assertOk();

    Mail::assertSent(CivicMoveConfirmMail::class, fn ($mail) => str_starts_with($mail->url, 'https://www.martianrepublic.org/civic/move/'));
});

test('moving requires an app sign-in', function () {
    $who = moveCitizen();
    $this->postJson('/api/civic/move', moveBody($who, moveKey()))->assertStatus(401);
    expect(CivicMove::count())->toBe(0);
});

test('the old address must be the civic address of the signed-in account', function () {
    $who = moveCitizen();
    $other = moveCitizen('other@example.com');

    // Validly signed, but for another account's civic address.
    requestMove($this, $who, moveBody($other, moveKey()))->assertStatus(422)
        ->assertExactJson(['error' => 'The old address is not the civic address of this account.']);

    expect(CivicMove::count())->toBe(0);
    Mail::assertNothingSent();
});

test('a stale, future or missing timestamp is refused', function () {
    $who = moveCitizen();
    $new = moveKey();

    requestMove($this, $who, moveBody($who, $new, time() - 601))->assertStatus(422)->assertJsonStructure(['error']);
    requestMove($this, $who, moveBody($who, $new, time() + 700))->assertStatus(422)->assertJsonStructure(['error']);
    requestMove($this, $who, moveBody($who, $new, null, ['t' => 'yesterday']))->assertStatus(422)
        ->assertExactJson(['error' => 'The move request is incomplete or malformed.']);
    requestMove($this, $who, array_diff_key(moveBody($who, $new), ['t' => 1]))->assertStatus(422);

    expect(CivicMove::count())->toBe(0);
});

test('both signatures must be over the exact message', function () {
    $who = moveCitizen();
    $new = moveKey();
    $body = moveBody($who, $new);
    $stranger = moveKey();
    $message = CivicMoveService::message($who['address'], $new->getAddress(), $body['t']);

    requestMove($this, $who, array_merge($body, ['sig_old' => $stranger->signMessage($message, true)]))
        ->assertStatus(422)->assertExactJson(['error' => 'The signature from the old address does not match.']);
    requestMove($this, $who, array_merge($body, ['sig_new' => $stranger->signMessage($message, true)]))
        ->assertStatus(422)->assertExactJson(['error' => 'The signature from the new address does not match.']);
    requestMove($this, $who, array_merge($body, ['sig_new' => 'bm90IGEgc2lnbmF0dXJl']))->assertStatus(422);
    // Signatures over another moment do not count for this one.
    $other = moveBody($who, $new, $body['t'] - 1);
    requestMove($this, $who, array_merge($body, ['sig_old' => $other['sig_old'], 'sig_new' => $other['sig_new']]))->assertStatus(422);

    expect(CivicMove::count())->toBe(0);
});

test('the new address must be a different valid Marscoin address', function () {
    $who = moveCitizen();
    $new = moveKey();
    $body = moveBody($who, $new);

    // Last character changed: checksum fails.
    $broken = substr($new->getAddress(), 0, -1).(str_ends_with($new->getAddress(), 'a') ? 'b' : 'a');
    requestMove($this, $who, array_merge($body, ['new_address' => $broken]))->assertStatus(422)
        ->assertExactJson(['error' => 'The new address is not a valid Marscoin address.']);
    // A Bitcoin address is not a Marscoin address.
    requestMove($this, $who, array_merge($body, ['new_address' => '1BvBMSEYstWetqTFn5Au4m4GFg7xJaNVN2']))->assertStatus(422);
    // Moving onto itself.
    requestMove($this, $who, moveBody($who, $who['key']))->assertStatus(422)
        ->assertExactJson(['error' => 'The new address must be different from the old one.']);

    expect(CivicMove::count())->toBe(0);
});

test('a new address that belongs to another account is a conflict', function () {
    $who = moveCitizen();
    $other = User::create(['fullname' => 'B', 'email' => 'b@example.com', 'password' => 'x']);

    $civic = moveKey();
    CivicWallet::create(['user_id' => $other->id, 'wallet_type' => 'MARS', 'public_addr' => $civic->getAddress()]);
    requestMove($this, $who, moveBody($who, $civic))->assertStatus(409)
        ->assertExactJson(['error' => 'This address already belongs to another account.']);

    $hd = moveKey();
    HDWallet::create(['user_id' => $other->id, 'wallet_type' => 'MARS', 'public_addr' => $hd->getAddress(), 'encrypted_seed' => 'x']);
    requestMove($this, $who, moveBody($who, $hd))->assertStatus(409);

    $citizen = moveKey();
    (new Citizen)->forceFill(['userid' => $other->id, 'public_address' => $citizen->getAddress()])->save();
    requestMove($this, $who, moveBody($who, $citizen))->assertStatus(409);

    expect(CivicMove::count())->toBe(0);
    Mail::assertNothingSent();
});

test('an exposed address cannot become the new civic address', function () {
    $who = moveCitizen();

    // The account's own old web wallet: its encrypted seed was on the server.
    $hd = moveKey();
    HDWallet::create(['user_id' => $who['user']->id, 'wallet_type' => 'MARS', 'public_addr' => $hd->getAddress(), 'encrypted_seed' => 'x']);
    requestMove($this, $who, moveBody($who, $hd))->assertStatus(422)->assertJsonStructure(['error']);

    // An address some account has already moved away from.
    $moved = moveKey();
    DB::table('civic_wallet_migrations')->insert(['user_id' => 999, 'old_address' => $moved->getAddress(), 'new_address' => 'Mx', 'status' => 'confirmed']);
    requestMove($this, $who, moveBody($who, $moved))->assertStatus(422);

    expect(CivicMove::count())->toBe(0);
});

test('a new request replaces the older open one', function () {
    $who = moveCitizen();
    [$first, $firstToken] = openMove($this, $who);
    $second = requestMove($this, $who, moveBody($who, moveKey()))->assertOk()->json('ref');

    expect($first->fresh()->status)->toBe('cancelled');
    expect(CivicMove::where('ref', $second)->value('status'))->toBe('awaiting_email');

    // The first link no longer moves anything.
    $this->post("/civic/move/{$firstToken}/confirm")->assertOk()->assertSee('no longer open');
    expect(CivicWallet::where('user_id', $who['user']->id)->value('public_addr'))->toBe($who['address']);
});

test('an account without a usable email goes to manual review', function () {
    Log::spy();
    $key = moveKey();
    $address = $key->getAddress();
    $user = User::create(['fullname' => 'UserWithoutWallet', 'email' => $address.'@martianrepublic.org', 'password' => 'x']);
    CivicWallet::create(['user_id' => $user->id, 'wallet_type' => 'MARS', 'public_addr' => $address]);
    $who = ['user' => $user, 'key' => $key, 'address' => $address];

    $response = requestMove($this, $who, moveBody($who, moveKey()))->assertOk();

    expect($response->json())->toBe(['status' => 'manual_review', 'ref' => $response->json('ref')]);
    $move = CivicMove::first();
    expect($move->status)->toBe('manual_review');
    expect($move->token_hash)->toBeNull();
    Mail::assertNothingSent();
    Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'manual review') && str_contains($message, $move->ref));
    $this->getJson("/api/civic/move/{$move->ref}")->assertExactJson(['status' => 'manual_review', 'new_address' => $move->new_address]);
});

test('opening the emailed link shows the request and moves nothing', function () {
    $who = moveCitizen();
    $new = moveKey();
    [$move, $token] = openMove($this, $who, $new);

    $page = $this->get("/civic/move/{$token}")->assertOk();
    $page->assertSee($who['address'])->assertSee($new->getAddress())
        ->assertSee('Confirm move')->assertSee("This wasn't me", false)
        ->assertSee("/civic/move/{$token}/confirm", false)->assertSee("/civic/move/{$token}/cancel", false)
        ->assertSee('MartianRepublic/2.1')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    expect($page->headers->get('Cache-Control'))->toContain('no-store');

    // Prefetching it any number of times changes nothing.
    $this->get("/civic/move/{$token}")->assertOk();
    expect($move->fresh()->status)->toBe('awaiting_email');
    expect(CivicWallet::where('user_id', $who['user']->id)->first()->only(['public_addr', 'encrypted_seed']))
        ->toBe(['public_addr' => $who['address'], 'encrypted_seed' => 'old-encrypted-seed']);
    expect(DB::table('civic_wallet_migrations')->count())->toBe(0);
});

test('an unknown or malformed link is not found', function () {
    $this->get('/civic/move/'.str_repeat('ab', 32))->assertNotFound()->assertSee('This link is not valid');
    $this->post('/civic/move/'.str_repeat('ab', 32).'/confirm')->assertNotFound();
    $this->post('/civic/move/'.str_repeat('ab', 32).'/cancel')->assertNotFound();
    $this->get('/civic/move/not-a-token')->assertNotFound();
});

test('confirming moves the civic identity and ends every app sign-in', function () {
    $who = moveCitizen();
    $bystander = moveCitizen('bystander@example.com');
    $who['user']->createToken('authToken');
    $who['user']->createToken('authToken');
    $bystander['user']->createToken('authToken');
    $new = moveKey();
    [$move, $token] = openMove($this, $who, $new);

    $this->post("/civic/move/{$token}/confirm")->assertOk()->assertSee('Your civic identity has moved');

    $uid = $who['user']->id;
    $wallet = CivicWallet::where('user_id', $uid)->first();
    expect($wallet->public_addr)->toBe($new->getAddress());
    expect($wallet->encrypted_seed)->toBe('UNSET');
    expect(Citizen::where('userid', $uid)->value('public_address'))->toBe($new->getAddress());
    expect(Profile::where('userid', $uid)->first()->only(['wallet_open', 'civic_wallet_open']))->toBe(['wallet_open' => 0, 'civic_wallet_open' => 0]);

    $migration = DB::table('civic_wallet_migrations')->where('user_id', $uid)->first();
    expect($migration->old_address)->toBe($who['address']);
    expect($migration->new_address)->toBe($new->getAddress());
    expect($migration->status)->toBe('confirmed');
    expect($migration->old_encrypted_seed)->toBeNull();
    expect($migration->migration_txid)->toBeNull();
    expect($migration->confirmed_at)->not->toBeNull();

    $move->refresh();
    expect($move->status)->toBe('confirmed');
    expect($move->confirmed_at)->not->toBeNull();

    expect($who['user']->tokens()->count())->toBe(0);
    expect($bystander['user']->tokens()->count())->toBe(1);
    expect(CivicWallet::where('user_id', $bystander['user']->id)->value('public_addr'))->toBe($bystander['address']);

    Mail::assertSent(CivicMoveDoneMail::class, fn ($mail) => $mail->hasTo('ada.vance@example.com'));
    $this->getJson("/api/civic/move/{$move->ref}")->assertExactJson(['status' => 'confirmed', 'new_address' => $new->getAddress()]);
});

test('a link confirms only once', function () {
    $who = moveCitizen();
    [$move, $token] = openMove($this, $who);

    $this->post("/civic/move/{$token}/confirm")->assertOk()->assertSee('Your civic identity has moved');
    $who['user']->createToken('authToken');
    $this->post("/civic/move/{$token}/confirm")->assertOk()->assertSee('already confirmed');

    expect(DB::table('civic_wallet_migrations')->count())->toBe(1);
    expect($who['user']->tokens()->count())->toBe(1);
    Mail::assertSent(CivicMoveDoneMail::class, 1);
});

test("this wasn't me cancels the request and ends every app sign-in", function () {
    Log::spy();
    $who = moveCitizen();
    $who['user']->createToken('authToken');
    [$move, $token] = openMove($this, $who);

    $this->post("/civic/move/{$token}/cancel")->assertOk()->assertSee('not', false)->assertSee('hello@marscoinfoundation.org');

    expect($move->fresh()->status)->toBe('cancelled');
    expect($move->fresh()->cancelled_at)->not->toBeNull();
    expect($who['user']->tokens()->count())->toBe(0);
    expect(CivicWallet::where('user_id', $who['user']->id)->value('public_addr'))->toBe($who['address']);
    Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, $move->ref));

    // A cancelled request cannot be confirmed afterwards.
    $this->post("/civic/move/{$token}/confirm")->assertOk()->assertSee('no longer open');
    expect(CivicWallet::where('user_id', $who['user']->id)->value('public_addr'))->toBe($who['address']);
    expect(DB::table('civic_wallet_migrations')->count())->toBe(0);
    $this->getJson("/api/civic/move/{$move->ref}")->assertJsonPath('status', 'cancelled');
});

test('an unanswered request expires after 48 hours', function () {
    $who = moveCitizen();
    [$move, $token] = openMove($this, $who);

    $this->travel(47)->hours();
    $this->getJson("/api/civic/move/{$move->ref}")->assertJsonPath('status', 'awaiting_email');

    $this->travel(2)->hours();
    $this->getJson("/api/civic/move/{$move->ref}")->assertJsonPath('status', 'expired');
    $this->get("/civic/move/{$token}")->assertOk()->assertSee('expired')->assertDontSee('Confirm move');
    $this->post("/civic/move/{$token}/confirm")->assertOk()->assertSee('expired');

    expect($move->fresh()->status)->toBe('expired');
    expect(CivicWallet::where('user_id', $who['user']->id)->value('public_addr'))->toBe($who['address']);
    expect(DB::table('civic_wallet_migrations')->count())->toBe(0);

    // Saying "this wasn't me" still counts after expiry.
    $who['user']->createToken('authToken');
    $this->post("/civic/move/{$token}/cancel")->assertOk();
    expect($move->fresh()->status)->toBe('cancelled');
    expect($who['user']->tokens()->count())->toBe(0);
});

test('confirming fails safely if the new address was taken in the meantime', function () {
    $who = moveCitizen();
    $new = moveKey();
    [$move, $token] = openMove($this, $who, $new);
    $other = User::create(['fullname' => 'B', 'email' => 'b@example.com', 'password' => 'x']);
    CivicWallet::create(['user_id' => $other->id, 'wallet_type' => 'MARS', 'public_addr' => $new->getAddress()]);

    $this->post("/civic/move/{$token}/confirm")->assertOk()->assertSee('could not be completed');

    expect(CivicWallet::where('user_id', $who['user']->id)->value('public_addr'))->toBe($who['address']);
    expect($move->fresh()->status)->toBe('cancelled');
    expect(DB::table('civic_wallet_migrations')->count())->toBe(0);
});

test('the status endpoint answers only status and new address, without sign-in', function () {
    $who = moveCitizen();
    $new = moveKey();
    [$move] = openMove($this, $who, $new);

    $this->getJson("/api/civic/move/{$move->ref}")->assertOk()
        ->assertExactJson(['status' => 'awaiting_email', 'new_address' => $new->getAddress()]);
    $this->getJson('/api/civic/move/'.str_repeat('0', 32))->assertNotFound()->assertJsonStructure(['error']);
    $this->getJson('/api/civic/move/nonsense')->assertNotFound();
});

test('move requests are limited per account', function () {
    $who = moveCitizen();
    for ($i = 0; $i < 5; $i++) {
        requestMove($this, $who, moveBody($who, $who['key']))->assertStatus(422);
    }
    requestMove($this, $who, moveBody($who, moveKey()))->assertStatus(429)->assertJsonStructure(['error']);
});

test('the app sign-in refuses an address the account moved away from', function () {
    $who = moveCitizen();
    $new = moveKey();
    [, $token] = openMove($this, $who, $new);
    $this->post("/civic/move/{$token}/confirm")->assertOk();
    $users = User::count();

    $t = time();
    $signIn = fn (MarscoinECDSA $key) => $this->postJson('/api/token', [
        'a' => $key->getAddress(), 't' => $t,
        'm' => 'https://martianrepublic.org/api/token?a='.$key->getAddress().'&t='.$t,
        's' => $key->signMessage('https://martianrepublic.org/api/token?a='.$key->getAddress().'&t='.$t, true),
    ]);

    $signIn($who['key'])->assertStatus(403)->assertExactJson(['error' => 'This civic address has moved to a new wallet.', 'moved_to' => $new->getAddress()]);
    expect(User::count())->toBe($users);
    expect(CivicWallet::where('public_addr', $who['address'])->exists())->toBeFalse();

    // The new address signs in to the same account.
    $signIn($new)->assertOk()->assertJsonStructure(['token']);
    expect($who['user']->tokens()->count())->toBe(1);

    // Addresses moved by the older web migration are refused as well.
    $legacy = moveKey();
    DB::table('civic_wallet_migrations')->insert(['user_id' => 77, 'old_address' => $legacy->getAddress(), 'new_address' => 'Mx', 'status' => 'confirmed']);
    $signIn($legacy)->assertStatus(403)->assertJson(['moved_to' => null]);
    expect(User::count())->toBe($users);
});

test('the browser sign-in refuses an address the account moved away from', function () {
    $who = moveCitizen();
    [, $token] = openMove($this, $who);
    $this->post("/civic/move/{$token}/confirm")->assertOk();
    $users = User::count();
    (new MSession)->forceFill(['sid' => 'sid-1', 'v' => '', 's' => $who['address'], 'created_at' => now(), 'signed_at' => now()])->save();

    $this->withSession([MSession::SESSION_KEY => 'sid-1'])->get('/api/wauth')->assertRedirect('/login');
    expect(session('errors')->first())->toBe('This civic address has moved to a new wallet.');

    expect(User::count())->toBe($users);
    expect(Citizen::where('public_address', $who['address'])->exists())->toBeFalse();
});

test('the app and browser sign-in refuse a retired address', function () {
    $who = moveCitizen();
    RetiredAddress::create(['address' => $who['address'], 'user_id' => $who['user']->id, 'reason' => 'key exposed', 'retired_at' => now()]);
    $users = User::count();

    $t = time();
    $message = 'https://martianrepublic.org/api/token?a='.$who['address'].'&t='.$t;
    $this->postJson('/api/token', ['a' => $who['address'], 't' => $t, 'm' => $message, 's' => $who['key']->signMessage($message, true)])
        ->assertStatus(403)->assertExactJson(['error' => 'This address has been retired and can no longer sign in.']);

    (new MSession)->forceFill(['sid' => 'sid-retired', 'v' => '', 's' => $who['address'], 'created_at' => now(), 'signed_at' => now()])->save();
    $this->withSession([MSession::SESSION_KEY => 'sid-retired'])->get('/api/wauth')->assertRedirect('/login');
    expect(session('errors')->first())->toBe('This address has been retired and can no longer sign in.');

    expect(User::count())->toBe($users);
    expect($who['user']->tokens()->count())->toBe(0);
});

test('email hints hide the address', function () {
    expect(CivicMoveService::emailHint('lennart@gmail.com'))->toBe('l***@g***.com');
    expect(CivicMoveService::emailHint('x@mail.example.co.uk'))->toBe('x***@m***.uk');
});

test('placeholder emails from app sign-up are not usable', function () {
    $user = new User(['email' => 'MLVcSocnecoZqXuk8Hy7DXvXHmnSwcBj4J@martianrepublic.org']);
    expect(CivicMoveService::usableEmail($user))->toBeNull();
    expect(CivicMoveService::usableEmail(new User(['email' => 'not-an-email'])))->toBeNull();
    expect(CivicMoveService::usableEmail(new User(['email' => 'ada@example.com'])))->toBe('ada@example.com');
});

test('moving is switched off unless enabled', function () {
    config(['civic.move_enabled' => false]);
    $who = moveCitizen();
    $response = requestMove($this, $who, moveBody($who, moveKey()));
    $response->assertStatus(503)->assertJson(['error' => 'Moving a civic identity is not available yet.']);
    expect(CivicMove::count())->toBe(0);
});

// ============================================================
// What the app needs to know about where an identity lives now
// ============================================================

test('the moved-away refusal names the account\'s current civic address after several moves', function () {
    $who = moveCitizen();
    $first = moveKey();
    $second = moveKey();
    DB::table('civic_wallet_migrations')->insert(['user_id' => $who['user']->id, 'old_address' => $who['address'], 'new_address' => $first->getAddress(), 'status' => 'confirmed', 'confirmed_at' => now()->subDay()]);
    CivicMove::create(['user_id' => $who['user']->id, 'old_address' => $first->getAddress(), 'new_address' => $second->getAddress(), 'ref' => bin2hex(random_bytes(16)), 'status' => 'confirmed', 'confirmed_at' => now()]);
    CivicWallet::where('user_id', $who['user']->id)->update(['public_addr' => $second->getAddress()]);

    expect(CivicMove::movedTo($who['address']))->toBe($second->getAddress());
    expect(CivicMove::movedTo($first->getAddress()))->toBe($second->getAddress());
    expect(CivicMove::movedTo($second->getAddress()))->toBeNull();
    // A move still waiting for its email names nothing.
    $open = moveKey();
    CivicMove::create(['user_id' => $who['user']->id, 'old_address' => $open->getAddress(), 'new_address' => 'Mx', 'ref' => bin2hex(random_bytes(16)), 'status' => 'awaiting_email']);
    expect(CivicMove::movedTo($open->getAddress()))->toBeNull();
});

test('the app can ask for the account\'s current civic address', function () {
    $who = moveCitizen();

    $this->actingAs($who['user'], 'sanctum')->getJson('/api/civic/identity')
        ->assertOk()
        ->assertExactJson(['civic_address' => $who['address']])
        ->assertHeader('Cache-Control', 'no-store, private');

    // After a confirmed move it answers with the new address.
    $new = moveKey();
    [, $token] = openMove($this, $who, $new);
    $this->post("/civic/move/{$token}/confirm")->assertOk();
    $this->actingAs($who['user']->fresh(), 'sanctum')->getJson('/api/civic/identity')
        ->assertOk()->assertExactJson(['civic_address' => $new->getAddress()]);
});

test('the identity answer is null for an account without a civic wallet', function () {
    $user = User::create(['fullname' => 'No Wallet', 'email' => 'nowallet@example.com', 'password' => Hash::make('x')]);

    $this->actingAs($user, 'sanctum')->getJson('/api/civic/identity')->assertOk()->assertExactJson(['civic_address' => null]);
});

test('the identity endpoint needs a sign-in and is rate limited', function () {
    $this->getJson('/api/civic/identity')->assertStatus(401);

    $who = moveCitizen();
    for ($i = 0; $i < 30; $i++) {
        $this->actingAs($who['user'], 'sanctum')->getJson('/api/civic/identity')->assertOk();
    }
    $this->actingAs($who['user'], 'sanctum')->getJson('/api/civic/identity')->assertStatus(429);
});
