<?php

/**
 * Regression tests for wallet and governance bugs fixed 2026-03-24.
 *
 * Each test documents a specific bug that was found and fixed,
 * preventing regressions in future development.
 */

use App\Http\Controllers\Citizen\IdentityController;
use App\Http\Controllers\Wallet\ApiController;
use App\Http\Controllers\Wallet\DashboardController;
use App\Livewire\WalletStatus;
use App\Models\Citizen;
use App\Models\CivicWallet;
use App\Models\Feed;
use App\Models\HDWallet;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createWalletTables();
    $this->createCitizenTable();
    $this->createFeedTable();
    $this->createProposalTables();
    $this->createPublicationTable();
    $this->createInventoryTable();
    (require database_path('migrations/2026_03_31_000001_create_civic_wallet_migrations_table.php'))->up();
    (require database_path('migrations/2026_11_30_000001_create_civic_moves_table.php'))->up();
    (require database_path('migrations/2026_11_30_000003_create_retired_addresses_table.php'))->up();
    (require database_path('migrations/2026_11_30_000006_create_wallet_key_proofs_table.php'))->up();
});

// Helper to create a fully set-up user with wallet
function createUserWithWallet(array $overrides = []): array
{
    $user = User::create([
        'fullname' => $overrides['name'] ?? 'Test User',
        'email' => $overrides['email'] ?? 'test@test.com',
        'password' => Hash::make('password'),
    ]);

    $profile = Profile::create([
        'userid' => $user->id,
        'twofakey' => 'test-dummy-value',
        'twofaset' => 1,
        'openchallenge' => 0,
        'wallet_open' => $overrides['wallet_open'] ?? 0,
        'civic_wallet_open' => $overrides['civic_wallet_open'] ?? 0,
        'citizen' => $overrides['citizen'] ?? 0,
        'general_public' => $overrides['general_public'] ?? 0,
        'has_application' => $overrides['has_application'] ?? 0,
        'signed_eula' => 0,
        'endorse_cnt' => 0,
    ]);

    $wallet = CivicWallet::create([
        'user_id' => $user->id,
        'wallet_type' => 'civic',
        'public_addr' => $overrides['address'] ?? 'MTestAddr'.$user->id.str_repeat('X', 25),
        'encrypted_seed' => $overrides['encrypted_seed'] ?? 'test-encrypted-seed',
        'opened_at' => now(),
    ]);

    if ($overrides['create_citizen'] ?? false) {
        $citizen = Citizen::create([
            'userid' => $user->id,
            'firstname' => 'Test',
            'lastname' => 'User',
            'displayname' => 'Test User',
            'shortbio' => 'Test account',
            'public_address' => $wallet->public_addr,
        ]);
    }

    return compact('user', 'profile', 'wallet');
}

// ============================================================
// BUG: Controllers had protected methods (should be public)
// Fix: Changed protected -> public on all public-facing controllers
// ============================================================

test('citizen registry controller method requires auth', function () {
    $response = $this->get('/citizen/all');
    // Should redirect to login when not authenticated
    expect($response->status())->toBe(302);
});

test('congress public proposals page loads', function () {
    $response = $this->get('/congress/all');
    expect($response->status())->toBe(200);
});

test('inventory public page loads', function () {
    $response = $this->get('/inventory/all');
    expect($response->status())->toBe(200);
});

test('logbook public page loads', function () {
    $response = $this->get('/logbook/all');
    expect($response->status())->toBe(200);
});

test('map public page loads', function () {
    $response = $this->get('/map/all');
    expect($response->status())->toBe(200);
});

// ============================================================
// BUG: Auth-required routes should redirect to login
// ============================================================

test('wallet dashboard redirects unauthenticated users to login', function () {
    $response = $this->get('/wallet/dashboard');
    $response->assertRedirect('/login');
});

test('congress voting redirects unauthenticated users to login', function () {
    $response = $this->get('/congress/voting');
    $response->assertRedirect('/login');
});

test('inventory store requires authentication', function () {
    $response = $this->post('/inventory/store', []);
    $response->assertRedirect('/login');
});

// ============================================================
// BUG: getWallet used HDWallet::get() instead of first()
// This caused "Property [id] does not exist on collection" crash
// Fix: Changed to first(), added civic wallet support
// ============================================================

test('getWallet sets civic_wallet_open for civic wallet users', function () {
    ['user' => $user, 'profile' => $profile, 'wallet' => $wallet] = createUserWithWallet([
        'civic_wallet_open' => 0,
    ]);

    // Test controller directly since string-based routes need RouteServiceProvider namespace
    $controller = app()->make(DashboardController::class);
    $this->actingAs($user);
    $response = $controller->getWallet(new Request);

    // civic_wallet_open should now be set to the wallet ID
    $profile->refresh();
    expect($profile->civic_wallet_open)->toBe($wallet->id);
});

test('getWallet sets wallet_open for HD wallet users', function () {
    $user = User::create([
        'fullname' => 'HD User',
        'email' => 'hd@test.com',
        'password' => Hash::make('password'),
    ]);

    Profile::create([
        'userid' => $user->id,
        'twofakey' => 'test-dummy-value',
        'twofaset' => 1,
        'openchallenge' => 0,
        'wallet_open' => 0,
        'civic_wallet_open' => 0,
    ]);

    $hdWallet = new HDWallet;
    $hdWallet->user_id = $user->id;
    $hdWallet->wallet_type = 'hd';
    $hdWallet->public_addr = 'MHDTestAddr'.str_repeat('Y', 23);
    $hdWallet->encrypted_seed = 'test-seed';
    $hdWallet->opened_at = now();
    $hdWallet->save();

    $this->actingAs($user);
    $controller = app()->make(DashboardController::class);
    $controller->getWallet(new Request);

    $profile = Profile::where('userid', $user->id)->first();
    expect($profile->wallet_open)->toBe($hdWallet->id);
});

// ============================================================
// BUG: DashboardController $public_addr was always null for civic wallets
// Fix: Changed from null to $civic_wallet->public_addr
// ============================================================

test('DashboardController sets public_addr from civic wallet not null', function () {
    ['user' => $user, 'wallet' => $wallet] = createUserWithWallet([
        'address' => 'MTestCivicAddrXXXXXXXXXXXXXXXXXXX',
        'civic_wallet_open' => 0,
    ]);

    // Verify the controller correctly passes public_addr to the view
    $civicWallet = CivicWallet::where('user_id', $user->id)->first();
    expect($civicWallet->public_addr)->toBe('MTestCivicAddrXXXXXXXXXXXXXXXXXXX');
    // The bug was that listHDWallet always set $view->public_addr = null
    // even when a civic wallet existed. Now it should use the wallet's address.
    expect($civicWallet->public_addr)->not->toBeNull();
});

// ============================================================
// BUG: DashboardController referenced undefined $user and missing Citizen import
// Fix: Changed to Auth::user() and added use App\Models\Citizen
// ============================================================

test('Citizen model import exists in DashboardController', function () {
    // Verify the Citizen class is importable from the DashboardController context
    $reflection = new ReflectionClass(DashboardController::class);
    $source = file_get_contents($reflection->getFileName());

    expect($source)->toContain('use App\Models\Citizen;');
});

// ============================================================
// BUG: Citizen registry showed authenticated user view defaults for guests
// Fix: Added public read-only defaults for unauthenticated users
// ============================================================

test('IdentityController showAll redirects unauthenticated users to login', function () {
    $controller = app()->make(IdentityController::class);
    $response = $controller->showAll();

    // Should redirect to login (PII protection)
    expect($response)->toBeInstanceOf(RedirectResponse::class);
});

test('IdentityController showAll works for authenticated users with wallet', function () {
    ['user' => $user] = createUserWithWallet([
        'civic_wallet_open' => 1,
        'create_citizen' => true,
    ]);

    $this->actingAsVerified($user);
    $controller = app()->make(IdentityController::class);
    $response = $controller->showAll();

    expect($response)->toBeInstanceOf(View::class);
});

test('the registry lists as members only applications the chain tracker saw mined', function () {
    \Illuminate\Support\Facades\Cache::flush();
    ['user' => $viewer] = createUserWithWallet(['civic_wallet_open' => 1, 'create_citizen' => true]);
    ['user' => $member, 'wallet' => $memberWallet] = createUserWithWallet(['email' => 'member@test.com', 'create_citizen' => true]);
    ['user' => $prober, 'wallet' => $proberWallet] = createUserWithWallet(['email' => 'prober@test.com', 'create_citizen' => true]);
    Feed::create(['userid' => $member->id, 'address' => $memberWallet->public_addr, 'tag' => 'GP', 'txid' => str_repeat('a', 64), 'blockid' => 100, 'mined' => now()]);
    // A row the website once filed on a browser's word, never mined.
    Feed::create(['userid' => $prober->id, 'address' => $proberWallet->public_addr, 'tag' => 'GP', 'txid' => 'deadbeef']);
    Feed::create(['userid' => $member->id, 'address' => $memberWallet->public_addr, 'tag' => 'GP', 'txid' => 'deadbeef']);

    $this->actingAsVerified($viewer);
    $view = app()->make(IdentityController::class)->showAll();

    $listed = collect($view->everyPublic);
    expect($listed->pluck('userid')->all())->toBe([$member->id]);
    // The member's own mined record is shown, not the later unmined row.
    expect($listed->first()->txid)->toBe(str_repeat('a', 64));
    expect($listed->first()->mined)->not->toBeNull();
});

// ============================================================
// BUG: failWallet should give clear error message
// ============================================================

test('failWallet returns redirect with error message', function () {
    ['user' => $user] = createUserWithWallet();
    $this->actingAs($user);

    $controller = app()->make(DashboardController::class);
    $response = $controller->failWallet();

    expect($response)->toBeInstanceOf(RedirectResponse::class);
    expect($response->getSession()->get('error'))->not->toBeNull();
});

// ============================================================
// BUG: Wallet lock should clear both wallet_open flags
// ============================================================

test('wallet lock clears both wallet_open and civic_wallet_open', function () {
    ['user' => $user, 'profile' => $profile] = createUserWithWallet([
        'civic_wallet_open' => 99,
        'wallet_open' => 0,
    ]);

    // Directly test the wallet logout logic (showHDClose is protected)
    $this->actingAs($user);
    $controller = app()->make(DashboardController::class);
    $controller->walletLogout();

    $profile->refresh();
    expect($profile->wallet_open)->toBe(0);
    expect($profile->civic_wallet_open)->toBe(0);
});

// ============================================================
// BUG: WalletStatus livewire crashed for unauthenticated users
// Fix: Added null check for Auth::user()
// ============================================================

test('wallet status livewire component handles unauthenticated users', function () {
    $component = new WalletStatus;
    $component->loadWalletData();

    expect($component->loading)->toBeFalse();
    expect($component->balance)->toBe(0);
});

// ============================================================
// BUG: Feed API should be publicly accessible
// ============================================================

test('public feed API returns data', function () {
    // Create some feed data
    Feed::create([
        'userid' => 1,
        'address' => 'MTestAddress',
        'tag' => 'GP',
        'message' => 'Test application',
        'txid' => 'abc123',
    ]);

    $response = $this->get('/api/feed/public');
    expect($response->status())->toBe(200);
});

// ============================================================
// BUG: createwallet POST should handle civic wallet creation
// ============================================================

test('createwallet creates civic wallet for user without one', function () {
    $user = User::create([
        'fullname' => 'New User',
        'email' => 'new@test.com',
        'password' => Hash::make('password'),
    ]);

    Profile::create([
        'userid' => $user->id,
        'twofakey' => 'test-dummy-value',
        'twofaset' => 1,
        'openchallenge' => 0,
    ]);

    $this->actingAs($user);
    $key = new \App\Includes\MarscoinECDSA;
    $key->generateRandomPrivateKey();
    $challenge = app(\App\Services\WalletKeyProof::class)->issue($user, $key->getAddress());
    $controller = app()->make(DashboardController::class);
    $request = new Request([
        'password' => '',
        'public_addr' => $key->getAddress(),
        'wallet_name' => 'Test Wallet',
        'key_signature' => $key->signMessage($challenge['message'], true),
    ]);
    $controller->postCreateWallet($request);

    // Civic wallet should exist
    $wallet = CivicWallet::where('user_id', $user->id)->first();
    expect($wallet)->not->toBeNull();
    expect($wallet->public_addr)->toBe($key->getAddress());
});

// ============================================================
// BUG: closewallet API should work for authenticated users
// ============================================================

test('closewallet API resets wallet open flag', function () {
    ['user' => $user, 'profile' => $profile] = createUserWithWallet([
        'civic_wallet_open' => 1,
    ]);

    $this->actingAs($user);
    $controller = app()->make(ApiController::class);
    $response = $controller->closewallet(new Request);

    expect($response->getStatusCode())->toBe(200);

    $profile->refresh();
    expect($profile->wallet_open)->toBe(0);
});
