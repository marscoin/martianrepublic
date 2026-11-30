<?php

/**
 * New accounts made by a wallet sign-in are limited per network (IPv4 /24,
 * IPv6 /48) per day. On 2026-11-22, 58 accounts were made through the app
 * API in five minutes and drew the day's welcome grants.
 */

use App\Includes\MarscoinECDSA;
use App\Models\CivicWallet;
use App\Models\MSession;
use App\Models\User;
use App\Support\NetworkPrefix;
use Illuminate\Support\Facades\Hash;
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
        '2026_11_30_000004_create_civic_move_requests_tables.php',
    ] as $file) {
        (require database_path('migrations/'.$file))->up();
    }
});

function signupKey(): MarscoinECDSA
{
    $key = new MarscoinECDSA;
    $key->generateRandomPrivateKey();

    return $key;
}

function appSignIn($test, MarscoinECDSA $key, string $ip)
{
    $t = time();
    $message = 'https://martianrepublic.org/api/token?a='.$key->getAddress().'&t='.$t;

    return $test->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/api/token', ['a' => $key->getAddress(), 't' => $t, 'm' => $message, 's' => $key->signMessage($message, true)]);
}

test('networks are IPv4 /24 and IPv6 /48', function () {
    expect(NetworkPrefix::of('203.0.113.77'))->toBe('203.0.113.0/24');
    expect(NetworkPrefix::of('::ffff:203.0.113.5'))->toBe('203.0.113.0/24');
    expect(NetworkPrefix::of('2001:db8:abcd:12::1'))->toBe('2001:db8:abcd::/48');
    expect(NetworkPrefix::of('2001:db8:abcd:ffff::9'))->toBe('2001:db8:abcd::/48');
    expect(NetworkPrefix::of('garbage'))->toBe('unknown');
});

test('three new accounts a day per /24 through the app', function () {
    foreach (['198.51.100.10', '198.51.100.11', '198.51.100.12'] as $ip) {
        appSignIn($this, signupKey(), $ip)->assertOk()->assertJsonStructure(['token']);
    }
    $users = User::count();

    appSignIn($this, signupKey(), '198.51.100.200')->assertStatus(429)
        ->assertJsonPath('error', fn ($error) => str_contains($error, 'this network'));
    expect(User::count())->toBe($users);
    expect(CivicWallet::count())->toBe(3);

    // Another network, and signing in to accounts that exist, are not limited.
    appSignIn($this, signupKey(), '198.51.101.10')->assertOk();
    $known = signupKey();
    User::create(['fullname' => 'Known', 'email' => 'known@example.com', 'password' => Hash::make('x')]);
    CivicWallet::create(['user_id' => User::where('email', 'known@example.com')->value('id'), 'wallet_type' => 'MARS', 'public_addr' => $known->getAddress(), 'encrypted_seed' => '']);
    appSignIn($this, $known, '198.51.100.99')->assertOk()->assertJsonStructure(['token']);
});

test('an IPv6 /48 counts as one network', function () {
    config(['signup.wallet_accounts_per_network_per_day' => 2]);
    appSignIn($this, signupKey(), '2001:db8:abcd:1::1')->assertOk();
    appSignIn($this, signupKey(), '2001:db8:abcd:2::1')->assertOk();
    appSignIn($this, signupKey(), '2001:db8:abcd:ffff::1')->assertStatus(429);
    appSignIn($this, signupKey(), '2001:db8:abce::1')->assertOk();
});

test('the QR sign-in counts against the same limit', function () {
    config(['signup.wallet_accounts_per_network_per_day' => 1]);
    appSignIn($this, signupKey(), '198.51.100.10')->assertOk();

    $key = signupKey();
    (new MSession)->forceFill(['sid' => 'sid-new', 'v' => '', 's' => $key->getAddress(), 'created_at' => now(), 'signed_at' => now()])->save();
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.11'])->withSession([MSession::SESSION_KEY => 'sid-new'])
        ->get('/api/wauth')->assertRedirect('/login');

    $this->assertGuest();
    expect(CivicWallet::where('public_addr', $key->getAddress())->exists())->toBeFalse();
});
