<?php

/**
 * The website must not move, wipe or re-create a civic identity on its own:
 * that happens only through the app's move, confirmed by email. And a
 * confirmed or refused move ends the account's web sessions.
 */

use App\Includes\MarscoinECDSA;
use App\Models\Citizen;
use App\Models\CivicMove;
use App\Models\CivicWallet;
use App\Models\Feed;
use App\Models\HDWallet;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createWalletTables();
    $this->createCitizenTable();
    $this->createFeedTable();
    foreach ([
        '2025_01_26_202544_create_personal_access_tokens_table.php',
        '2026_03_31_000001_create_civic_wallet_migrations_table.php',
        '2026_11_30_000001_create_civic_moves_table.php',
        '2026_11_30_000002_add_session_epoch_to_users_table.php',
    ] as $file) {
        (require database_path('migrations/'.$file))->up();
    }
    Mail::fake();
    Http::fake();

    // Probes inside the real "web" middleware group (the test base class
    // re-registers web.php without it).
    Route::middleware('web')->get('/__probe/me', fn () => response()->json(['user' => Auth::guard('web')->id()]));
    Route::middleware('web')->post('/__probe/login/{id}', function ($id) {
        Auth::guard('web')->login(User::findOrFail($id));

        return response()->json(['ok' => true]);
    });
});

function hardenedCitizen(string $email = 'ada@example.com', bool $withCivic = true): array
{
    $key = new MarscoinECDSA;
    $key->generateRandomPrivateKey();
    $address = $key->getAddress();
    $user = User::create(['fullname' => 'Ada Vance', 'email' => $email, 'password' => Hash::make('x')]);
    Profile::create(['userid' => $user->id, 'openchallenge' => 0, 'wallet_open' => 0, 'civic_wallet_open' => 0]);
    $civic = $withCivic ? CivicWallet::create(['user_id' => $user->id, 'wallet_type' => 'MARS', 'public_addr' => $address, 'encrypted_seed' => 'old-encrypted-seed-value']) : null;
    (new Citizen)->forceFill(['userid' => $user->id, 'public_address' => $withCivic ? $address : null, 'firstname' => 'Ada'])->save();

    return ['user' => $user, 'address' => $address, 'civic' => $civic];
}

/** An open move with a known emailed token. */
function hardenedMove(array $who): string
{
    $token = bin2hex(random_bytes(32));
    $new = new MarscoinECDSA;
    $new->generateRandomPrivateKey();
    CivicMove::create([
        'user_id' => $who['user']->id, 'old_address' => $who['address'], 'new_address' => $new->getAddress(),
        'ref' => bin2hex(random_bytes(16)), 'token_hash' => hash('sha256', $token),
        'status' => 'awaiting_email', 'expires_at' => now()->addHours(48),
    ]);

    return $token;
}

function probeMe($test): ?int
{
    // A fresh guard per request, as in production.
    app('auth')->forgetGuards();

    return $test->getJson('/__probe/me')->json('user');
}

// ---------------------------------------------------------------------------
// The website migration is retired.
// ---------------------------------------------------------------------------

test('the website migration refuses to start or confirm a move', function () {
    $who = hardenedCitizen();
    $uid = $who['user']->id;
    $newAddress = 'MBQv7UQwYkcUuWt6aZQe8Wd2n6sZq3cm8u';

    $this->postJson('/api/wallet/migrate/initiate', ['old_address' => $who['address'], 'new_address' => $newAddress])->assertStatus(401);

    $this->actingAsVerified($who['user'])
        ->postJson('/api/wallet/migrate/initiate', ['old_address' => $who['address'], 'new_address' => $newAddress])
        ->assertStatus(403)
        ->assertJsonPath('error', fn ($error) => str_contains($error, 'Move to a new wallet'))
        ->assertJsonPath('message', fn ($message) => str_contains($message, 'Move to a new wallet'));

    // A migration started before this change cannot be completed either.
    $id = DB::table('civic_wallet_migrations')->insertGetId([
        'user_id' => $uid, 'old_address' => $who['address'], 'new_address' => $newAddress, 'status' => 'pending',
        'old_encrypted_seed' => 'seed', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->actingAsVerified($who['user'])
        ->postJson('/api/wallet/migrate/confirm', ['migration_id' => $id, 'txid' => str_repeat('a', 64), 'encrypted_seed' => 'new-seed'])
        ->assertStatus(403);

    expect(CivicWallet::where('user_id', $uid)->first()->only(['public_addr', 'encrypted_seed']))->toBe(['public_addr' => $who['address'], 'encrypted_seed' => 'old-encrypted-seed-value']);
    expect(Citizen::where('userid', $uid)->value('public_address'))->toBe($who['address']);
    expect(DB::table('civic_wallet_migrations')->where('id', $id)->value('status'))->toBe('pending');
    expect(HDWallet::count())->toBe(0);
});

test('the migrate page explains the move happens in the app', function () {
    $who = hardenedCitizen();
    DB::table('civic_wallet_migrations')->insert([
        'user_id' => $who['user']->id, 'old_address' => 'MLVcSocnecoZqXuk8Hy7DXvXHmnSwcBj4J', 'new_address' => $who['address'],
        'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->actingAsVerified($who['user'])->get('/wallet/migrate')->assertOk()
        ->assertSee('Move to a new wallet')->assertSee($who['address'])->assertSee('confirmed')
        ->assertDontSee('/api/wallet/migrate/initiate')->assertDontSee('old-encrypted-seed-value');
});

// ---------------------------------------------------------------------------
// Civic reset and civic wallet creation on the website.
// ---------------------------------------------------------------------------

test('a civic reset is refused once the account has any civic history', function (string $history) {
    $who = hardenedCitizen();
    $uid = $who['user']->id;
    match ($history) {
        'activity' => (new Feed)->forceFill(['userid' => $uid, 'tag' => 'GP', 'txid' => 'abc'])->save(),
        'migration' => DB::table('civic_wallet_migrations')->insert(['user_id' => $uid, 'old_address' => 'Mold', 'new_address' => $who['address'], 'status' => 'confirmed']),
        'move' => CivicMove::create(['user_id' => $uid, 'old_address' => $who['address'], 'new_address' => 'Mnew', 'ref' => str_repeat('c', 32), 'status' => 'expired']),
    };

    $this->actingAsVerified($who['user'])
        ->postJson('/wallet/forget', ['hdwallet_id' => $who['civic']->id, 'civic_reset' => 1])
        ->assertStatus(403)->assertJsonStructure(['error']);

    expect(CivicWallet::where('user_id', $uid)->value('public_addr'))->toBe($who['address']);
    expect(Citizen::where('userid', $uid)->exists())->toBeTrue();
})->with(['activity', 'migration', 'move']);

test('an account without civic history can still reset its civic wallet', function () {
    $who = hardenedCitizen();

    $this->actingAsVerified($who['user'])
        ->postJson('/wallet/forget', ['hdwallet_id' => $who['civic']->id, 'civic_reset' => 1])
        ->assertOk();

    expect(CivicWallet::where('user_id', $who['user']->id)->exists())->toBeFalse();
});

/** The form fields for registering the key's address, signed over a fresh challenge. */
function signedWalletForm(User $user, MarscoinECDSA $key): array
{
    $challenge = app(\App\Services\WalletKeyProof::class)->issue($user, $key->getAddress());

    return ['public_addr' => $key->getAddress(), 'password' => 'enc', 'wallet_name' => 'MARS', 'key_signature' => $key->signMessage($challenge['message'], true)];
}

test('a civic wallet is not re-created for an account that had one', function () {
    $who = hardenedCitizen(withCivic: false);
    $uid = $who['user']->id;
    DB::table('civic_wallet_migrations')->insert(['user_id' => $uid, 'old_address' => 'Mold', 'new_address' => 'Mnew', 'status' => 'confirmed']);
    $key = new MarscoinECDSA;
    $key->generateRandomPrivateKey();

    $this->actingAsVerified($who['user'])->post('/wallet/createwallet', signedWalletForm($who['user'], $key))
        ->assertRedirect('/wallet/migrate')->assertSessionHas('civic_notice');
    $this->actingAsVerified($who['user'])->postJson('/wallet/createwallet', signedWalletForm($who['user'], $key))->assertStatus(403)
        ->assertJsonPath('error', fn ($error) => str_contains($error, 'Move to a new wallet'));

    expect(CivicWallet::where('user_id', $uid)->exists())->toBeFalse();
    expect(HDWallet::where('user_id', $uid)->exists())->toBeFalse();
});

test('an account with a civic wallet gets an ordinary wallet, never a second civic one', function () {
    $who = hardenedCitizen();

    $key = new MarscoinECDSA;
    $key->generateRandomPrivateKey();
    $this->actingAsVerified($who['user'])->post('/wallet/createwallet', signedWalletForm($who['user'], $key));

    expect(CivicWallet::where('user_id', $who['user']->id)->value('public_addr'))->toBe($who['address']);
    expect(HDWallet::where('user_id', $who['user']->id)->value('public_addr'))->toBe($key->getAddress());
});

// ---------------------------------------------------------------------------
// Web sessions end when a move is confirmed or refused.
// ---------------------------------------------------------------------------

test('web sessions keep working while the account has no session epoch', function () {
    $who = hardenedCitizen();

    // A session from before this check existed: no recorded sign-in time.
    $this->actingAs($who['user'])->getJson('/__probe/me')->assertExactJson(['user' => $who['user']->id]);
});

test('every web sign-in records when it happened', function () {
    $who = hardenedCitizen();

    $this->postJson('/__probe/login/'.$who['user']->id)->assertOk();

    expect(session('auth_since'))->toBe(now()->getTimestamp());
});

test('a confirmed move ends web sessions signed in before it', function () {
    $who = hardenedCitizen();
    $who['user']->forceFill(['remember_token' => 'old-remember-token'])->save();
    $this->postJson('/__probe/login/'.$who['user']->id)->assertOk();
    expect(probeMe($this))->toBe($who['user']->id);

    $token = hardenedMove($who);
    $this->post("/civic/move/{$token}/confirm")->assertOk()->assertSee('Your civic identity has moved');

    $user = $who['user']->fresh();
    expect($user->session_epoch)->not->toBeNull();
    expect($user->remember_token)->not->toBe('old-remember-token');
    expect(probeMe($this))->toBeNull();

    // Signing in again afterwards works.
    $this->travel(1)->seconds();
    $this->postJson('/__probe/login/'.$who['user']->id)->assertOk();
    expect(probeMe($this))->toBe($who['user']->id);
});

test("this wasn't me ends web sessions too", function () {
    $who = hardenedCitizen();
    $this->postJson('/__probe/login/'.$who['user']->id)->assertOk();
    expect(probeMe($this))->toBe($who['user']->id);

    $token = hardenedMove($who);
    $this->post("/civic/move/{$token}/cancel")->assertOk();

    expect($who['user']->fresh()->session_epoch)->not->toBeNull();
    expect(probeMe($this))->toBeNull();
});

test('a session is ended only if it began before the epoch', function () {
    $who = hardenedCitizen();
    $who['user']->forceFill(['session_epoch' => now()->subMinutes(10)])->save();
    $user = $who['user']->fresh();

    $this->actingAs($user)->withSession(['auth_since' => now()->subMinutes(5)->getTimestamp()])
        ->getJson('/__probe/me')->assertExactJson(['user' => $user->id]);

    $this->actingAs($user)->withSession(['auth_since' => now()->subMinutes(20)->getTimestamp()])
        ->getJson('/__probe/me')->assertStatus(401);
});

test('a session without a sign-in time ends once the account has an epoch', function () {
    $who = hardenedCitizen();
    $who['user']->forceFill(['session_epoch' => now()->subMinutes(10)])->save();

    $this->actingAs($who['user']->fresh())->get('/__probe/me')->assertRedirect('/login');
});
