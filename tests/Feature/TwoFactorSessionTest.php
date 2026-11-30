<?php

/**
 * The second sign-in step belongs to the browser session, not to the account.
 * Someone who has only the password must not reach the wallet because the
 * owner passed the code in another browser.
 */

use App\Models\CivicWallet;
use App\Models\Profile;
use App\Models\User;
use App\Services\TwoFactorSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createWalletTables();
    $this->createCitizenTable();
});

function twoFactorUser(string $email = 'owner@example.com', bool $authenticator = true, int $openchallenge = 0): array
{
    $secret = app(Google2FA::class)->generateSecretKey();
    $user = User::create(['fullname' => 'Owner', 'email' => $email, 'password' => Hash::make('correct horse')]);
    $profile = Profile::create([
        'userid' => $user->id, 'twofaset' => $authenticator ? 1 : 0, 'twofakey' => $authenticator ? $secret : null,
        'openchallenge' => $openchallenge, 'wallet_open' => 0, 'civic_wallet_open' => 3,
    ]);
    CivicWallet::create(['user_id' => $user->id, 'wallet_type' => 'MARS', 'public_addr' => 'M'.substr(md5($email), 0, 30), 'encrypted_seed' => 'enc']);

    return ['user' => $user, 'profile' => $profile, 'secret' => $secret];
}

test('a password-only session cannot open the wallet even though the owner passed the code elsewhere', function () {
    // openchallenge = 0: the account-wide flag the old gate trusted.
    $who = twoFactorUser(openchallenge: 0);

    foreach (['/wallet/dashboard', '/wallet/dashboard/hd', '/wallet/dashboard/hd-open', '/wallet/profile', '/wallet/create', '/wallet/migrate'] as $page) {
        $this->actingAs($who['user'])->get($page)->assertRedirect('/twofachallenge');
    }
    $this->actingAs($who['user'])->post('/wallet/dashboard/hd-open', ['wallet' => json_encode(['id' => 1])])->assertRedirect('/twofachallenge');
    $this->actingAs($who['user'])->post('/wallet/dashboard/hd-close')->assertRedirect('/twofachallenge');
    $this->actingAs($who['user'])->post('/wallet/getwallet')->assertRedirect('/twofachallenge');
    expect($who['profile']->fresh()->civic_wallet_open)->toBe(3);
});

test('the web api refuses a session that has not passed the code', function () {
    $who = twoFactorUser();

    $this->actingAs($who['user'])->postJson('/api/closewallet')
        ->assertStatus(403)->assertJsonPath('redirect', '/twofachallenge');
    $this->actingAs($who['user'])->post('/api/closewallet')->assertStatus(403);
    $this->actingAs($who['user'])->postJson('/api/rename', ['hdwallet_id' => 1, 'new_name' => 'x'])->assertStatus(403);
    $this->actingAs($who['user'])->postJson('/congress/ballot/restore-key', ['proposal_id' => 1])->assertStatus(403);
    $this->actingAs($who['user'])->post('/forum/t/1/post', [])->assertRedirect('/twofachallenge');
    $this->actingAs($who['user'])->post('/inventory/store', [])->assertRedirect('/twofachallenge');

    expect($who['profile']->fresh()->wallet_open)->toBe(0);
});

test('an account without an authenticator is sent to set one up', function () {
    $who = twoFactorUser(authenticator: false);

    $this->actingAs($who['user'])->get('/wallet/dashboard/hd')->assertRedirect('/twofa');
    $this->actingAs($who['user'])->get('/twofachallenge')->assertRedirect('/twofa');
    $this->actingAs($who['user'])->post('/twofachallenge', ['secret' => '123456'])->assertRedirect('/twofa');
    expect(TwoFactorSession::passed())->toBeFalse();
});

test('a valid code passes this session only', function () {
    $who = twoFactorUser();
    $code = app(Google2FA::class)->getCurrentOtp($who['secret']);

    $this->actingAs($who['user'])->post('/twofachallenge', ['secret' => $code])->assertRedirect('/wallet/dashboard');
    expect(TwoFactorSession::passed())->toBeTrue();
    expect(session(TwoFactorSession::KEY)['how'])->toBe(TwoFactorSession::BY_CODE);

    $this->actingAs($who['user'])->postJson('/api/closewallet')->assertOk();

    // The mark names its user: it does not carry over to another account.
    $other = twoFactorUser('other@example.com');
    $this->actingAs($other['user'])->postJson('/api/closewallet')->assertStatus(403);
});

test('a wrong code passes nothing', function () {
    $who = twoFactorUser();

    $this->actingAs($who['user'])->post('/twofachallenge', ['secret' => '000000'])->assertOk();
    expect(TwoFactorSession::passed())->toBeFalse();
    $this->actingAs($who['user'])->postJson('/api/closewallet')->assertStatus(403);
});

test('after the code the session returns to the page it asked for', function () {
    $who = twoFactorUser();

    $this->actingAs($who['user'])->get('/wallet/reports')->assertRedirect('/twofachallenge');
    $code = app(Google2FA::class)->getCurrentOtp($who['secret']);
    $this->actingAs($who['user'])->post('/twofachallenge', ['secret' => $code])->assertRedirect('/wallet/reports');
});

test('setting up the authenticator with a valid code passes the session', function () {
    $who = twoFactorUser(authenticator: false);
    $secret = app(Google2FA::class)->generateSecretKey();
    $who['profile']->forceFill(['twofakey' => $secret])->save();
    // The mailbox was confirmed (AuthenticatorEmailCheckTest covers that step).
    session()->put(\App\Services\AuthenticatorEmailCheck::SESSION_KEY, ['user' => (string) $who['user']->id, 'confirmed' => true, 'expires' => time() + 600]);

    $this->actingAs($who['user'])->post('/twofa', ['secret' => app(Google2FA::class)->getCurrentOtp($secret)])
        ->assertRedirect('/wallet/dashboard');
    expect($who['profile']->fresh()->twofaset)->toBe(1);
    expect(TwoFactorSession::passed())->toBeTrue();
});

test('every new sign-in starts without the second step', function () {
    $who = twoFactorUser();
    $this->actingAsVerified($who['user']);
    expect(TwoFactorSession::passed())->toBeTrue();

    Auth::guard('web')->login($who['user']);

    expect(TwoFactorSession::passed())->toBeFalse();
});

test('a password sign-in still has to pass the code', function () {
    $who = twoFactorUser();

    $this->post('/login', ['email' => 'owner@example.com', 'password' => 'correct horse'])->assertRedirect('/twofachallenge');
    $this->assertAuthenticatedAs($who['user']);
    expect(TwoFactorSession::passed())->toBeFalse();

    $this->get('/wallet/dashboard/hd')->assertRedirect('/twofachallenge');
    $this->postJson('/api/closewallet')->assertStatus(403);
});

test('the account-wide flag no longer decides anything', function () {
    // Someone with the password opens /check, which sets openchallenge = 1.
    // The owner's own verified session keeps working.
    $who = twoFactorUser(openchallenge: 1);

    $this->actingAsVerified($who['user'])->postJson('/api/closewallet')->assertOk();
});
