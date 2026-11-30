<?php

/**
 * Routes that change the account's state answer only POST (with the web
 * group's CSRF check), so a link or image on another site cannot lock or
 * open a wallet or reset the second sign-in step.
 */

use App\Http\Kernel;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\CivicWallet;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createWalletTables();
    $this->createCitizenTable();
});

function walletOwner(): array
{
    $user = User::create(['fullname' => 'Owner', 'email' => 'owner@example.com', 'password' => Hash::make('correct horse')]);
    $civic = CivicWallet::create(['user_id' => $user->id, 'wallet_type' => 'MARS', 'public_addr' => 'M'.str_repeat('a', 33), 'encrypted_seed' => 'x']);
    $profile = Profile::create(['userid' => $user->id, 'twofaset' => 1, 'twofakey' => 'JBSWY3DPEHPK3PXP', 'openchallenge' => 0, 'wallet_open' => 0, 'civic_wallet_open' => $civic->id]);

    return [$user, $profile, $civic];
}

test('a GET cannot lock or open the wallet or reset the second step', function (string $path) {
    [$user, $profile] = walletOwner();
    $before = $profile->fresh()->only(['openchallenge', 'wallet_open', 'civic_wallet_open']);

    $this->actingAsVerified($user)->get($path)->assertStatus(405);

    expect($profile->fresh()->only(['openchallenge', 'wallet_open', 'civic_wallet_open']))->toBe($before);
})->with(['/check', '/wallet/dashboard/hd-close', '/wallet/getwallet']);

test('the routes are POST-only in the web group, which checks the CSRF token', function () {
    // Read from a fresh registration: the test base class re-registers
    // web.php without the web group.
    $routes = app('router')->getRoutes();
    foreach (['check', 'wallet/dashboard/hd-close', 'wallet/getwallet'] as $uri) {
        $route = collect($routes->getRoutes())->first(fn ($r) => $r->uri() === $uri);
        expect($route->methods())->toBe(['POST']);
    }
    expect(app(Kernel::class)->getMiddlewareGroups()['web'])->toContain(VerifyCsrfToken::class);
});

test('locking by POST closes the wallet', function () {
    [$user, $profile] = walletOwner();

    // The Lock button locks every tab; a tab that had no key closes only itself.
    $closeScript = function (array $form) use ($user) {
        $html = $this->actingAsVerified($user)->post('/wallet/dashboard/hd-close', $form)->assertOk()->getContent();
        preg_match('#function close\(\)(.*?)/api/closewallet#s', $html, $m);

        return $m[1];
    };
    expect($closeScript([]))->toContain('WalletKey.lockAll();')->not->toContain('WalletKey.clear();');
    expect($closeScript(['scope' => 'tab']))->toContain('WalletKey.clear();')->not->toContain('WalletKey.lockAll();');

    expect($profile->fresh()->civic_wallet_open)->toBe(0);
});

test('a password sign-in goes straight to the second step and closes the open wallet', function () {
    [, $profile] = walletOwner();

    $this->post('/login', ['email' => 'owner@example.com', 'password' => 'correct horse'])->assertRedirect('/twofachallenge');

    expect($profile->fresh()->only(['openchallenge', 'wallet_open']))->toBe(['openchallenge' => 1, 'wallet_open' => 0]);
});

test('the unlock forms never send the wallet password or seed words to the server', function () {
    $html = file_get_contents(resource_path('views/wallet/hd.blade.php'));

    expect($html)->not->toMatch('/id="wallet-password"[^>]*\bname=/')
        ->not->toMatch('/<input[^>]*name="wallet-login-/')
        ->not->toContain('method="GET" action="/wallet/getwallet"')
        ->not->toContain('href="/wallet/getwallet"')
        ->not->toContain('location.href = "/wallet/getwallet"');
    foreach (['wallet/hd-open.blade.php', 'wallet/navbarright.blade.php'] as $view) {
        expect(file_get_contents(resource_path('views/'.$view)))->not->toContain('href="/wallet/dashboard/hd-close"')->not->toContain('key=none');
    }
});
