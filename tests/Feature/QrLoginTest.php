<?php

/**
 * QR sign-in on the website: the login page shows a code, the app signs it
 * (/api/marsauth), and the same browser finishes the sign-in (/api/wauth).
 * The code is bound to that browser session, expires, and is used once.
 */

use App\Includes\MarscoinECDSA;
use App\Livewire\QRLogin;
use App\Models\Citizen;
use App\Models\CivicWallet;
use App\Models\MSession;
use App\Models\Profile;
use App\Models\User;
use App\Services\TwoFactorSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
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
    Carbon::setTestNow(Carbon::parse('2026-11-30 12:00:00', 'UTC'));
});

afterEach(fn () => Carbon::setTestNow());

function qrKey(): MarscoinECDSA
{
    $key = new MarscoinECDSA;
    $key->generateRandomPrivateKey();

    return $key;
}

/** An account whose civic wallet is the key's address. */
function qrCitizen(MarscoinECDSA $key, string $email = 'ada@example.com', array $user = []): User
{
    $account = User::create(['fullname' => 'Ada', 'email' => $email, 'password' => Hash::make('x')] + $user);
    CivicWallet::create(['user_id' => $account->id, 'wallet_type' => 'MARS', 'public_addr' => $key->getAddress(), 'encrypted_seed' => 'enc']);

    return $account;
}

/** What the login page does: this browser's code, and one of its challenges. */
function qrShown(): array
{
    $session = MSession::forThisBrowser();
    $challenge = bin2hex(random_bytes(10)).'_'.time();
    $session->v = trim($session->v.','.$challenge, ',');
    $session->save();

    return [$session->sid, $challenge, dechex(time())];
}

/** What the app does: sign the code's challenge. */
function qrSign($test, MarscoinECDSA $key, string $sid, string $challenge, string $t)
{
    $message = "Martian Republic login\ndomain: martianrepublic.org\nsid: {$sid}\nchallenge: {$challenge}\nissued: {$t}";

    return $test->postJson('/api/marsauth?'.http_build_query(['sid' => $sid, 'c' => $challenge, 't' => $t]), [
        'msg' => $message, 'sig' => $key->signMessage($message, true), 'addr' => $key->getAddress(),
    ]);
}

test('the browser that showed the code signs in to the account of the signing civic wallet', function () {
    $key = qrKey();
    $ada = qrCitizen($key);
    [$sid, $c, $t] = qrShown();

    $this->getJson('/api/checkauth')->assertExactJson(['sid' => $sid, 'authenticated' => false]);
    qrSign($this, $key, $sid, $c, $t)->assertOk();
    $this->getJson('/api/checkauth')->assertExactJson(['sid' => $sid, 'authenticated' => true]);

    $this->get('/api/wauth')->assertRedirect('/wallet/dashboard');

    $this->assertAuthenticatedAs($ada);
    expect(TwoFactorSession::passed())->toBeTrue();
    expect(session(TwoFactorSession::KEY)['how'])->toBe(TwoFactorSession::BY_APP_SIGNATURE);
    // The wallet pages need a profile; no authenticator set-up is forced.
    expect(Profile::where('userid', $ada->id)->exists())->toBeTrue();
    expect(MSession::find($sid))->toBeNull();
});

test('a code is used once', function () {
    $key = qrKey();
    qrCitizen($key);
    [$sid, $c, $t] = qrShown();
    qrSign($this, $key, $sid, $c, $t)->assertOk();
    $this->get('/api/wauth')->assertRedirect('/wallet/dashboard');
    Auth::guard('web')->logout();

    // Same browser session, same sid named in the URL: gone.
    session()->put(MSession::SESSION_KEY, $sid);
    $this->get('/api/wauth?sid='.$sid)->assertRedirect('/login');
    $this->assertGuest();
});

test('a code signed for another browser does not sign this one in', function () {
    $key = qrKey();
    qrCitizen($key);
    [$sid, $c, $t] = qrShown();
    qrSign($this, $key, $sid, $c, $t)->assertOk();

    // Someone who learned the sid (from a log, a URL, a screen share), in
    // their own browser session.
    session()->flush();
    $this->getJson('/api/checkauth?sid='.$sid)->assertExactJson(['sid' => '', 'authenticated' => false]);
    $this->get('/api/wauth?sid='.$sid)->assertRedirect('/login');
    $this->assertGuest();

    // Nor when their session holds a code of its own.
    qrShown();
    $this->get('/api/wauth?sid='.$sid)->assertRedirect('/login');
    $this->assertGuest();
    expect(MSession::find($sid)?->s)->toBe($key->getAddress());
});

test('a code expires', function () {
    $key = qrKey();
    qrCitizen($key);

    // Not signed within five minutes: the app cannot sign it any more.
    [$sid, $c, $t] = qrShown();
    Carbon::setTestNow(now()->addSeconds(MSession::SIGN_WITHIN_SECONDS + 1));
    qrSign($this, $key, $sid, $c, dechex(time()))->assertNotFound();

    // Signed, but the browser did not finish within two minutes.
    session()->flush();
    [$sid, $c, $t] = qrShown();
    qrSign($this, $key, $sid, $c, $t)->assertOk();
    Carbon::setTestNow(now()->addSeconds(MSession::USE_WITHIN_SECONDS + 1));
    $this->getJson('/api/checkauth')->assertJsonPath('authenticated', false);
    $this->get('/api/wauth')->assertRedirect('/login');
    $this->assertGuest();
});

test('codes from before this change have no age and cannot be signed', function () {
    $key = qrKey();
    MSession::create(['sid' => 'old-sid', 'v' => 'c1', 's' => null]);
    $t = dechex(time());

    qrSign($this, $key, 'old-sid', 'c1', $t)->assertNotFound();
    expect(MSession::find('old-sid')->s)->toBeNull();

    // Showing a new code clears them out.
    qrShown();
    expect(MSession::find('old-sid'))->toBeNull();
});

test('the app cannot sign a code stamped in the future', function () {
    $key = qrKey();
    [$sid, $c] = qrShown();

    qrSign($this, $key, $sid, $c, dechex(time() + 3600))->assertStatus(400);
    expect(MSession::find($sid)->s)->toBeNull();
});

test('a signed code cannot be signed again by another address', function () {
    $ada = qrKey();
    $mallory = qrKey();
    qrCitizen($ada);
    [$sid, $c1, $t] = qrShown();
    [, $c2] = qrShown();

    qrSign($this, $ada, $sid, $c1, $t)->assertOk();
    qrSign($this, $mallory, $sid, $c2, $t)->assertNotFound();

    expect(MSession::find($sid)->s)->toBe($ada->getAddress());
});

test('the account is found by its civic wallet, not by an address on a citizen record', function () {
    $key = qrKey();
    $owner = qrCitizen($key, 'owner@example.com');
    // Another account whose citizen record names the same address.
    $other = User::create(['fullname' => 'Other', 'email' => 'other@example.com', 'password' => Hash::make('x')]);
    (new Citizen)->forceFill(['userid' => $other->id, 'public_address' => $key->getAddress()])->save();
    [$sid, $c, $t] = qrShown();

    qrSign($this, $key, $sid, $c, $t)->assertOk();
    $this->get('/api/wauth')->assertRedirect('/wallet/dashboard');

    $this->assertAuthenticatedAs($owner);
});

test('an inactive account does not sign in', function () {
    $key = qrKey();
    qrCitizen($key, user: ['status' => 'inactive']);
    [$sid, $c, $t] = qrShown();

    qrSign($this, $key, $sid, $c, $t)->assertOk();
    $this->get('/api/wauth')->assertRedirect('/login');

    $this->assertGuest();
});

test('a civic wallet without an account is refused, not signed in as nobody', function () {
    $key = qrKey();
    CivicWallet::create(['user_id' => 999, 'wallet_type' => 'MARS', 'public_addr' => $key->getAddress(), 'encrypted_seed' => 'enc']);
    [$sid, $c, $t] = qrShown();

    qrSign($this, $key, $sid, $c, $t)->assertOk();
    $this->get('/api/wauth')->assertRedirect('/login');

    $this->assertGuest();
    expect(User::count())->toBe(0);
});

test('a new address gets an account the way the app sign-in makes one', function () {
    $key = qrKey();
    [$sid, $c, $t] = qrShown();

    qrSign($this, $key, $sid, $c, $t)->assertOk();
    $this->get('/api/wauth')->assertRedirect('/wallet/dashboard');

    $user = User::where('email', $key->getAddress().'@martianrepublic.org')->first();
    $this->assertAuthenticatedAs($user);
    expect(CivicWallet::where('public_addr', $key->getAddress())->value('user_id'))->toBe($user->id);
    expect(Profile::where('userid', $user->id)->exists())->toBeTrue();
});

test('the page cannot choose its sid', function () {
    $component = Livewire::test(QRLogin::class);
    expect($component->get('sid'))->toBe(session(MSession::SESSION_KEY));

    expect(fn () => $component->set('sid', 'someone-elses-sid'))->toThrow(CannotUpdateLockedPropertyException::class);
});

test('the code is kept while fresh and replaced before it expires', function () {
    [$first] = qrShown();
    Carbon::setTestNow(now()->addSeconds(60));
    [$again] = qrShown();
    expect($again)->toBe($first);

    Carbon::setTestNow(now()->addSeconds(MSession::ROTATE_AFTER_SECONDS));
    [$next] = qrShown();
    expect($next)->not->toBe($first);
    expect(session(MSession::SESSION_KEY))->toBe($next);
});

test('a citizen whose address has no civic wallet row signs in to their own account', function () {
    $key = qrKey();
    $ada = User::create(['fullname' => 'Ada', 'email' => 'ada@example.com', 'password' => Hash::make('x')]);
    Citizen::create(['userid' => $ada->id, 'public_address' => $key->getAddress()]);
    [$sid, $c, $t] = qrShown();
    qrSign($this, $key, $sid, $c, $t)->assertOk();

    $this->get('/api/wauth')->assertRedirect('/wallet/dashboard');
    $this->assertAuthenticatedAs($ada);
    expect(User::where('email', $key->getAddress().'@martianrepublic.org')->exists())->toBeFalse();
});

test('a citizen address of an account with another civic wallet is refused, not made a second account', function () {
    $key = qrKey();
    $ada = qrCitizen(qrKey());
    Citizen::create(['userid' => $ada->id, 'public_address' => $key->getAddress()]);
    [$sid, $c, $t] = qrShown();
    qrSign($this, $key, $sid, $c, $t)->assertOk();

    $this->get('/api/wauth')->assertRedirect('/login');
    $this->assertGuest();
    expect(User::where('email', $key->getAddress().'@martianrepublic.org')->exists())->toBeFalse();
});

test('the app can see which browser asked for an unsigned code, and nothing else', function () {
    $this->withHeader('User-Agent', 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36')
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])
        ->get('/login');
    $sid = session(MSession::SESSION_KEY);
    session()->flush();

    $info = $this->getJson('/api/qrlogin/info?sid='.$sid)->assertOk()
        ->assertExactJson([
            'browser' => 'Chrome on Linux',
            'requested_at' => now()->utc()->toIso8601ZuluString(),
            'expires_at' => now()->addSeconds(MSession::SIGN_WITHIN_SECONDS)->utc()->toIso8601ZuluString(),
        ]);
    expect($info->getContent())->not->toContain('203.0.113.77');
    // Nothing was bound to the asking client.
    expect(session(MSession::SESSION_KEY))->toBeNull();
});

test('signed, expired, unknown and malformed codes have no info', function () {
    $key = qrKey();
    qrCitizen($key);
    [$sid, $c, $t] = qrShown();
    $this->getJson('/api/qrlogin/info?sid='.$sid)->assertOk();

    qrSign($this, $key, $sid, $c, $t)->assertOk();
    $this->getJson('/api/qrlogin/info?sid='.$sid)->assertNotFound()->assertExactJson(['error' => 'No such sign-in code.']);

    session()->flush();
    [$sid] = qrShown();
    Carbon::setTestNow(now()->addSeconds(MSession::SIGN_WITHIN_SECONDS + 1));
    $this->getJson('/api/qrlogin/info?sid='.$sid)->assertNotFound();

    $this->getJson('/api/qrlogin/info?sid=1700000000_'.str_repeat('a', 20))->assertNotFound();
    $this->getJson('/api/qrlogin/info?sid[]=x')->assertNotFound();
    $this->getJson('/api/qrlogin/info')->assertNotFound();
});

test('the info is rate limited', function () {
    for ($i = 0; $i < 30; $i++) {
        $this->getJson('/api/qrlogin/info?sid=1_'.str_repeat('a', 20))->assertNotFound();
    }
    $this->getJson('/api/qrlogin/info?sid=1_'.str_repeat('a', 20))->assertStatus(429);
});

test('browsers are named by family and system only', function (string $agent, string $name) {
    expect(MSession::describeBrowser($agent))->toBe($name);
})->with([
    ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0', 'Edge on Windows'],
    ['Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15', 'Safari on macOS'],
    ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1', 'Safari on iOS'],
    ['Mozilla/5.0 (Android 14; Mobile; rv:132.0) Gecko/132.0 Firefox/132.0', 'Firefox on Android'],
    ['Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', 'Chrome on ChromeOS'],
    ['curl/8.4.0', 'Unknown browser'],
    ['', 'Unknown browser'],
]);
