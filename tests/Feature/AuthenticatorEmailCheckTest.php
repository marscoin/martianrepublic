<?php

/**
 * Binding a first authenticator to an account with a mailbox needs a code
 * emailed to it, so the password alone cannot add someone's authenticator.
 */

use App\Mail\AuthenticatorCodeMail;
use App\Models\Profile;
use App\Models\User;
use App\Services\AuthenticatorEmailCheck;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use PragmaRX\Google2FA\Google2FA;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    Mail::fake();
});

afterEach(fn () => Carbon::setTestNow());

function setupAccount(string $email = 'ada@example.com', bool $authenticator = false): array
{
    $secret = app(Google2FA::class)->generateSecretKey();
    $user = User::create(['fullname' => 'Ada', 'email' => $email, 'password' => Hash::make('x')]);
    $profile = Profile::create(['userid' => $user->id, 'twofaset' => $authenticator ? 1 : 0, 'twofakey' => $secret]);

    return [$user, $profile, $secret];
}

function emailedCode(): string
{
    $code = null;
    Mail::assertSent(AuthenticatorCodeMail::class, function ($mail) use (&$code) {
        $code = $mail->code;

        return true;
    });

    return $code;
}

function bind($test, User $user, string $secret)
{
    return $test->actingAs($user)->post('/twofa', ['secret' => app(Google2FA::class)->getCurrentOtp($secret)]);
}

test('the password alone cannot bind an authenticator', function () {
    [$user, $profile, $secret] = setupAccount();

    bind($this, $user, $secret)->assertOk()->assertSee('Confirm your email')->assertDontSee('Setup 2FA');

    expect($profile->fresh()->twofaset)->toBe(0);
    Mail::assertSent(AuthenticatorCodeMail::class, fn ($mail) => $mail->hasTo('ada@example.com'));
});

test('the emailed code opens the set-up for this session', function () {
    [$user, $profile, $secret] = setupAccount();
    $this->actingAs($user)->get('/twofa')->assertOk()->assertSee('a***@e***.com');

    $this->actingAs($user)->post('/twofa', ['email_code' => emailedCode()])->assertRedirect('/twofa');
    bind($this, $user, $secret)->assertRedirect('/wallet/dashboard');

    expect($profile->fresh()->twofaset)->toBe(1);
    expect(session(AuthenticatorEmailCheck::SESSION_KEY))->toBeNull();
});

test('wrong, late or worn-out codes do not', function () {
    [$user, $profile, $secret] = setupAccount();
    $this->actingAs($user)->get('/twofa');
    $code = emailedCode();
    $wrong = $code === '000000' ? '111111' : '000000';

    $this->actingAs($user)->post('/twofa', ['email_code' => $wrong])->assertOk()->assertSee('not right');
    expect(AuthenticatorEmailCheck::confirmed($user))->toBeFalse();

    // Five wrong tries end the code, even the right one after.
    for ($i = 0; $i < 4; $i++) {
        $this->actingAs($user)->post('/twofa', ['email_code' => $wrong]);
    }
    expect(AuthenticatorEmailCheck::verify($user, $code))->toBeFalse();

    // A code is good for 15 minutes.
    AuthenticatorEmailCheck::send($user);
    $fresh = Mail::sent(AuthenticatorCodeMail::class)->last()->code;
    Carbon::setTestNow(now()->addMinutes(16));
    expect(AuthenticatorEmailCheck::verify($user, $fresh))->toBeFalse();

    bind($this, $user, $secret);
    expect($profile->fresh()->twofaset)->toBe(0);
});

test('codes are sent at most three times in ten minutes', function () {
    [$user] = setupAccount();

    for ($i = 0; $i < 5; $i++) {
        $this->actingAs($user)->post('/twofa', ['resend' => 1]);
    }

    Mail::assertSentCount(3);
});

test('a key-made account without a mailbox binds directly', function () {
    [$user, $profile, $secret] = setupAccount('MBQv7UQwYkcUuWt6aZQe8Wd2n6sZq3cm8u@martianrepublic.org');

    bind($this, $user, $secret)->assertRedirect('/wallet/dashboard');

    expect($profile->fresh()->twofaset)->toBe(1);
    Mail::assertNothingSent();
});

test('an account that has an authenticator is not asked', function () {
    [$user, , $secret] = setupAccount(authenticator: true);

    $this->actingAs($user)->post('/twofachallenge', ['secret' => app(Google2FA::class)->getCurrentOtp($secret)])->assertRedirect('/wallet/dashboard');

    Mail::assertNothingSent();
});
