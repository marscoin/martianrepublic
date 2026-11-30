<?php

/**
 * The website records an address as the user's wallet only with a signature
 * by the address's key over a one-time challenge for that user and session.
 */

use App\Includes\MarscoinECDSA;
use App\Models\CivicWallet;
use App\Models\Feed;
use App\Models\HDWallet;
use App\Models\Profile;
use App\Models\RetiredAddress;
use App\Models\User;
use App\Services\TwoFactorSession;
use App\Services\WalletKeyProof;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createWalletTables();
    $this->createCitizenTable();
    $this->createFeedTable();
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
        '2026_11_30_000006_create_wallet_key_proofs_table.php',
    ] as $file) {
        (require database_path('migrations/'.$file))->up();
    }
});

afterEach(fn () => Carbon::setTestNow());

function proofKey(): MarscoinECDSA
{
    $key = new MarscoinECDSA;
    $key->generateRandomPrivateKey();

    return $key;
}

function registrant(string $email = 'ada@example.com'): User
{
    $user = User::create(['fullname' => 'Ada', 'email' => $email, 'password' => Hash::make('x')]);
    Profile::create(['userid' => $user->id, 'wallet_open' => 0, 'civic_wallet_open' => 0]);

    return $user;
}

function challengeFor($test, User $user, string $address): string
{
    return $test->actingAsVerified($user)->postJson('/wallet/key-challenge', ['address' => $address])->assertOk()->json('message');
}

function register($test, User $user, string $address, ?string $signature, array $form = [])
{
    return $test->actingAsVerified($user)->postJson('/wallet/createwallet', $form + [
        'public_addr' => $address, 'password' => 'encrypted-seed', 'wallet_name' => 'MARS', 'key_signature' => $signature,
    ]);
}

test('a signed challenge registers the civic wallet and records the proof', function () {
    $ada = registrant();
    $key = proofKey();

    $message = challengeFor($this, $ada, $key->getAddress());
    expect($message)->toContain("account: {$ada->id}")->toContain('address: '.$key->getAddress())->toContain('domain: martianrepublic.org');

    register($this, $ada, $key->getAddress(), $key->signMessage($message, true))->assertOk();

    expect(CivicWallet::where('user_id', $ada->id)->value('public_addr'))->toBe($key->getAddress());
    expect(DB::table('wallet_key_proofs')->where('user_id', $ada->id)->value('method'))->toBe(WalletKeyProof::BY_WEBSITE_SIGNATURE);
});

test('no wallet is recorded without a valid signature', function (string $case) {
    $ada = registrant();
    $key = proofKey();
    $message = challengeFor($this, $ada, $key->getAddress());

    $signature = match ($case) {
        'none' => null,
        'garbage' => base64_encode(random_bytes(65)),
        'other key' => proofKey()->signMessage($message, true),
        'other message' => $key->signMessage(str_replace('nonce: ', 'nonce: 0', $message), true),
    };
    register($this, $ada, $key->getAddress(), $signature)->assertForbidden();

    expect(CivicWallet::count() + HDWallet::count())->toBe(0);
})->with(['none', 'garbage', 'other key', 'other message']);

test('a challenge is used once, for one address, one user, and briefly', function () {
    $ada = registrant();
    $bob = registrant('bob@example.com');
    $key = proofKey();

    // Used once.
    $signature = $key->signMessage(challengeFor($this, $ada, $key->getAddress()), true);
    register($this, $ada, $key->getAddress(), $signature)->assertOk();
    CivicWallet::query()->delete();
    register($this, $ada, $key->getAddress(), $signature)->assertForbidden();

    // Issued for another address.
    $other = proofKey();
    $signature = $other->signMessage(challengeFor($this, $ada, $key->getAddress()), true);
    register($this, $ada, $other->getAddress(), $signature)->assertForbidden();

    // Issued to another user in this browser session.
    $signature = $key->signMessage(challengeFor($this, $bob, $key->getAddress()), true);
    register($this, $ada, $key->getAddress(), $signature)->assertForbidden();

    // Expired.
    $signature = $key->signMessage(challengeFor($this, $ada, $key->getAddress()), true);
    Carbon::setTestNow(now()->addSeconds(WalletKeyProof::CHALLENGE_SECONDS + 1));
    register($this, $ada, $key->getAddress(), $signature)->assertForbidden();

    // Another browser session never had the challenge.
    Carbon::setTestNow();
    $signature = $key->signMessage(challengeFor($this, $ada, $key->getAddress()), true);
    session()->forget(WalletKeyProof::SESSION_KEY);
    register($this, $ada, $key->getAddress(), $signature)->assertForbidden();

    expect(CivicWallet::count())->toBe(0);
});

test('an address registered to another account is refused', function (string $table) {
    $owner = registrant('owner@example.com');
    $ada = registrant();
    $key = proofKey();
    $model = $table === 'civic' ? CivicWallet::class : HDWallet::class;
    $model::create(['user_id' => $owner->id, 'wallet_type' => 'MARS', 'public_addr' => $key->getAddress(), 'encrypted_seed' => 'owner-seed']);

    register($this, $ada, $key->getAddress(), $key->signMessage(challengeFor($this, $ada, $key->getAddress()), true))->assertStatus(409);

    expect($model::where('public_addr', $key->getAddress())->value('user_id'))->toBe($owner->id);
    expect($model::where('public_addr', $key->getAddress())->value('encrypted_seed'))->toBe('owner-seed');
})->with(['civic', 'hd']);

test('an imported wallet is recorded only with its key', function () {
    $ada = registrant();
    CivicWallet::create(['user_id' => $ada->id, 'wallet_type' => 'MARS', 'public_addr' => proofKey()->getAddress(), 'encrypted_seed' => 'x']);
    $key = proofKey();

    register($this, $ada, $key->getAddress(), null, ['wallet_name' => 'Imported', 'password' => ''])->assertForbidden();
    register($this, $ada, $key->getAddress(), $key->signMessage(challengeFor($this, $ada, $key->getAddress()), true), ['wallet_name' => 'Imported', 'password' => ''])->assertOk();

    expect(HDWallet::where('user_id', $ada->id)->first())->public_addr->toBe($key->getAddress())->wallet_type->toBe('Imported');
});

test('a new backup of one of the user\'s own wallets replaces its encrypted seed', function () {
    $ada = registrant();
    $key = proofKey();
    $civic = CivicWallet::create(['user_id' => $ada->id, 'wallet_type' => 'MARS', 'public_addr' => $key->getAddress(), 'encrypted_seed' => 'legacy-seed']);

    register($this, $ada, $key->getAddress(), $key->signMessage(challengeFor($this, $ada, $key->getAddress()), true), ['password' => 'stronger-seed', 'wallet_name' => 'Upgraded'])->assertOk();

    expect(CivicWallet::count())->toBe(1);
    expect(HDWallet::count())->toBe(0);
    expect($civic->fresh()->encrypted_seed)->toBe('stronger-seed');
    expect(Profile::where('userid', $ada->id)->value('civic_wallet_open'))->toBe($civic->id);
});

test('a retired address does not become a civic wallet', function () {
    $ada = registrant();
    $key = proofKey();
    RetiredAddress::create(['address' => $key->getAddress(), 'user_id' => 1, 'reason' => 'key exposed', 'retired_at' => now()]);

    register($this, $ada, $key->getAddress(), $key->signMessage(challengeFor($this, $ada, $key->getAddress()), true))->assertStatus(409);

    expect(CivicWallet::count())->toBe(0);
});

test('the challenge needs a valid address and a verified session', function () {
    $ada = registrant();

    $this->actingAsVerified($ada)->postJson('/wallet/key-challenge', ['address' => 'not-an-address'])->assertStatus(422);
    session()->forget(TwoFactorSession::KEY);
    $this->actingAs($ada)->postJson('/wallet/key-challenge', ['address' => proofKey()->getAddress()])->assertForbidden();
});

test('an app sign-in records the proof for the account', function () {
    $key = proofKey();
    $t = time();
    $message = 'https://martianrepublic.org/api/token?a='.$key->getAddress().'&t='.$t;

    $this->postJson('/api/token', ['a' => $key->getAddress(), 't' => $t, 'm' => $message, 's' => $key->signMessage($message, true)])->assertOk();

    $user = CivicWallet::where('public_addr', $key->getAddress())->first()->user;
    expect(DB::table('wallet_key_proofs')->where('user_id', $user->id)->where('address', $key->getAddress())->value('method'))->toBe(WalletKeyProof::BY_APP_SIGN_IN);
});

test('the website wallet script signs challenges the server accepts', function () {
    $node = trim((string) shell_exec('command -v node 2>/dev/null'));
    if ($node === '') {
        $this->markTestSkipped('node is not installed');
    }
    $ada = registrant();
    $mnemonic = 'legal winner thank year wave sausage worth useful legal winner thank yellow';

    // The address the wallet pages derive (m/44'/2'/0'/0/0), and a signature
    // over the server's challenge, both from public/assets/wallet/js/key-proof.js.
    $script = <<<'JS'
global.self = global; global.window = global;
global.my_bundle = require(process.argv[2]);
require(process.argv[3]);
const [mnemonic, message] = [process.argv[4], process.argv[5] || ''];
const address = window.MarsKeyProof.addressOf(mnemonic);
console.log(JSON.stringify({ address, signature: message ? window.MarsKeyProof.signMessage(mnemonic, message, address) : null }));
JS;
    $file = tempnam(sys_get_temp_dir(), 'kp').'.js';
    file_put_contents($file, $script);
    $run = fn (string $message = '') => json_decode((string) shell_exec(implode(' ', array_map('escapeshellarg', [
        $node, $file, public_path('assets/wallet/js/dist/my_bundle.js'), public_path('assets/wallet/js/key-proof.js'), $mnemonic, $message,
    ])).' 2>/dev/null'), true);

    try {
        $address = $run()['address'];
        $signed = $run(challengeFor($this, $ada, $address));
    } finally {
        @unlink($file);
    }

    expect($signed['address'])->toBe($address);
    register($this, $ada, $address, $signed['signature'])->assertOk();
    expect(CivicWallet::where('user_id', $ada->id)->value('public_addr'))->toBe($address);
});

test('the review command lists civic wallets that never proved their key, and changes nothing', function () {
    $proven = registrant('proven@example.com');
    $mined = registrant('mined@example.com');
    $legacyQr = registrant('qr@example.com');
    $unproven = registrant('unproven@example.com');
    $addresses = [];
    foreach ([$proven, $mined, $legacyQr, $unproven] as $user) {
        $addresses[$user->id] = proofKey()->getAddress();
        CivicWallet::create(['user_id' => $user->id, 'wallet_type' => 'MARS', 'public_addr' => $addresses[$user->id], 'encrypted_seed' => 'x']);
    }
    WalletKeyProof::record($addresses[$proven->id], $proven->id, WalletKeyProof::BY_QR_SIGN_IN);
    Feed::create(['userid' => $mined->id, 'address' => $addresses[$mined->id], 'tag' => 'GP', 'txid' => str_repeat('a', 64), 'mined' => now()]);
    DB::table('mars_sessions')->insert(['sid' => 'legacy', 'v' => '', 's' => $addresses[$legacyQr->id]]);
    $before = [CivicWallet::count(), DB::table('wallet_key_proofs')->count(), DB::table('mars_sessions')->count()];

    $this->artisan('civic:unproven-wallets')
        ->expectsOutputToContain($addresses[$unproven->id])
        ->doesntExpectOutputToContain($addresses[$proven->id])
        ->doesntExpectOutputToContain($addresses[$mined->id])
        ->doesntExpectOutputToContain('unproven@example.com')
        ->expectsOutputToContain('4 civic wallets, 1 without evidence of key possession.')
        ->assertSuccessful();
    $this->artisan('civic:unproven-wallets --all')->expectsOutputToContain($addresses[$proven->id])->assertSuccessful();

    expect([CivicWallet::count(), DB::table('wallet_key_proofs')->count(), DB::table('mars_sessions')->count()])->toBe($before);
});
