<?php

/**
 * The unlocked wallet's mnemonic is never kept in localStorage. It lives in
 * the tab's sessionStorage, and every page clears what earlier versions left
 * in localStorage; pages for signed-out visitors clear the tab's copy too.
 */

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->artisan('migrate', ['--path' => [
        'database/migrations/2025_01_26_202544_create_mars_sessions_table.php',
        'database/migrations/2026_11_20_000001_add_s_to_mars_sessions_table.php',
        'database/migrations/2026_11_30_000005_add_expiry_to_mars_sessions_table.php',
        'database/migrations/2026_11_30_000007_add_browser_to_mars_sessions_table.php',
    ]]);
    // Pages inside the real "web" middleware group (the test base class
    // re-registers web.php without it).
    Route::middleware('web')->get('/__probe/page', fn () => response('<html><head><title>x</title></head><body>page</body></html>'));
    Route::middleware('web')->get('/__probe/json', fn () => response()->json(['ok' => true]));
    Route::middleware('web')->get('/__probe/redirect', fn () => redirect('/login'));
});

test('a page for a signed-out visitor clears the legacy copy and the tab\'s wallet', function () {
    $html = $this->get('/__probe/page')->assertOk()->getContent();

    expect($html)->toContain('localStorage.removeItem(k)')->toContain('"_walletHashedPw"')
        ->toContain('sessionStorage.removeItem(k)');
    expect(strpos($html, 'sessionStorage.removeItem'))->toBeLessThan(strpos($html, '</head>'));

    // The login page, after a logout.
    expect($this->get('/login')->assertOk()->getContent())->toContain('sessionStorage.removeItem(k)');
});

test('a signed-in page clears only the legacy copy', function () {
    $user = User::create(['fullname' => 'A', 'email' => 'a@example.com', 'password' => Hash::make('x')]);
    Auth::guard('web')->login($user);

    $html = $this->get('/__probe/page')->assertOk()->getContent();

    expect($html)->toContain('localStorage.removeItem(k)')->not->toContain('sessionStorage.removeItem');
});

test('JSON and redirects are left alone', function () {
    $this->get('/__probe/json')->assertExactJson(['ok' => true]);
    expect($this->get('/__probe/redirect')->getContent())->not->toContain('localStorage');
});

test('no page writes a wallet secret to localStorage', function () {
    $writes = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('views'))) as $file) {
        if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
            foreach (file($file->getPathname()) as $n => $line) {
                if (preg_match('/localStorage\.setItem/', $line) && ! preg_match('#^\s*//#', $line)) {
                    $writes[] = $file->getFilename().':'.($n + 1);
                }
            }
        }
    }

    expect($writes)->toBe([]);
    $walletKey = file_get_contents(resource_path('views/partials/wallet-key.blade.php'));
    expect($walletKey)->toContain('window.sessionStorage')->not->toContain('localStorage.setItem');
});
