<?php

namespace App\Services;

use App\Models\Profile;
use Illuminate\Support\Facades\Auth;

/**
 * Whether this browser session has passed the second sign-in step.
 *
 * It is kept in the session, never on the account. The account-wide
 * profile.openchallenge flag let anyone with the password skip the code:
 * it stayed at 0 from the owner's last check in another browser.
 *
 * A session passes when it
 *  - enters a valid code from the authenticator app (/twofachallenge, or
 *    /twofa while setting the authenticator up), or
 *  - signs in with the Martian Republic app (QR code). That sign-in is a
 *    signature by the civic address key, made in the app on the citizen's
 *    phone, over a one-time challenge bound to this browser session. It
 *    involves no password, so it is not a second factor on top of one: it
 *    is a single, stronger proof of key possession, and is not asked for an
 *    authenticator code as well.
 *
 * Every new sign-in (password, remember-me cookie, QR) starts without it:
 * the Login listener in EventServiceProvider forgets it.
 */
class TwoFactorSession
{
    public const KEY = 'twofa_passed';

    public const BY_CODE = 'code';

    public const BY_APP_SIGNATURE = 'app-signature';

    public static function markPassed(string $how): void
    {
        session()->put(self::KEY, ['user' => (string) Auth::id(), 'how' => $how, 'at' => time()]);
    }

    public static function forget(): void
    {
        session()->forget(self::KEY);
    }

    public static function passed(): bool
    {
        $id = Auth::id();
        $mark = session()->get(self::KEY);

        return $id !== null && is_array($mark) && ($mark['user'] ?? null) === (string) $id;
    }

    /**
     * After a password sign-in (formerly GET /check): note on the account
     * that a check is open and close its open wallet, as /check did, and
     * return where the session goes next.
     */
    public static function startChallenge(): string
    {
        $profile = Profile::where('userid', Auth::id())->first();
        if ($profile) {
            $profile->openchallenge = 1;
            $profile->wallet_open = 0;
            $profile->save();
        }

        return self::challengeUrl();
    }

    /**
     * Where a signed-in session that has not passed goes: the code prompt,
     * or the authenticator set-up when the account has none yet.
     */
    public static function challengeUrl(): string
    {
        return self::hasAuthenticator(Profile::where('userid', Auth::id())->first()) ? '/twofachallenge' : '/twofa';
    }

    public static function hasAuthenticator(?Profile $profile): bool
    {
        return $profile !== null && (int) $profile->twofaset === 1 && ! empty($profile->twofakey);
    }
}
