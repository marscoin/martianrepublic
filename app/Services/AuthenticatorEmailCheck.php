<?php

namespace App\Services;

use App\Mail\AuthenticatorCodeMail;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Before the first authenticator is bound to an account, the account's
 * mailbox confirms it: a six-digit code is emailed and must be entered in
 * the same browser session. Otherwise someone who has only the password
 * could bind their own authenticator to an account that never set one up.
 *
 * Accounts named <address>@martianrepublic.org were made by a signed app or
 * QR sign-in, have no mailbox, and sign in by key: they skip this.
 */
class AuthenticatorEmailCheck
{
    public const SESSION_KEY = 'twofa_email_check';

    public const CODE_MINUTES = 15;

    /** How long a confirmed mailbox lets this session finish the set-up. */
    public const CONFIRMED_MINUTES = 30;

    public const MAX_ATTEMPTS = 5;

    /** Codes sent per account per window. */
    public const SENDS_PER_WINDOW = 3;

    public const SEND_WINDOW_SECONDS = 600;

    public static function required(User $user): bool
    {
        $email = (string) $user->email;

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            && ! preg_match('/^M[1-9A-HJ-NP-Za-km-z]{24,34}@martianrepublic\.org$/', $email);
    }

    public static function confirmed(User $user): bool
    {
        $check = self::current($user);

        return $check !== null && ($check['confirmed'] ?? false) === true;
    }

    /** A code was sent to this session and can still be entered. */
    public static function pending(User $user): bool
    {
        $check = self::current($user);

        return $check !== null && ($check['confirmed'] ?? false) === false;
    }

    /** Email a new code. False when sending is limited or the mail failed. */
    public static function send(User $user): bool
    {
        $key = 'twofa-email:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, self::SENDS_PER_WINDOW)) {
            return false;
        }
        RateLimiter::hit($key, self::SEND_WINDOW_SECONDS);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        session()->put(self::SESSION_KEY, [
            'user' => (string) $user->id,
            'hash' => self::hash($code),
            'expires' => now()->addMinutes(self::CODE_MINUTES)->getTimestamp(),
            'attempts' => 0,
            'confirmed' => false,
        ]);

        try {
            Mail::to($user->email)->send(new AuthenticatorCodeMail($code, self::CODE_MINUTES));
        } catch (\Throwable $e) {
            report($e);
            session()->forget(self::SESSION_KEY);

            return false;
        }
        Log::info('Authenticator set-up code emailed', ['user' => $user->id]);

        return true;
    }

    /** Check an entered code; five wrong tries end the code. */
    public static function verify(User $user, string $code): bool
    {
        $check = self::current($user);
        if ($check === null || ($check['confirmed'] ?? false)) {
            return false;
        }
        $check['attempts'] = (int) ($check['attempts'] ?? 0) + 1;
        if (! hash_equals((string) $check['hash'], self::hash(trim($code)))) {
            if ($check['attempts'] >= self::MAX_ATTEMPTS) {
                session()->forget(self::SESSION_KEY);
            } else {
                session()->put(self::SESSION_KEY, $check);
            }

            return false;
        }

        session()->put(self::SESSION_KEY, [
            'user' => (string) $user->id,
            'confirmed' => true,
            'expires' => now()->addMinutes(self::CONFIRMED_MINUTES)->getTimestamp(),
        ]);

        return true;
    }

    /** Once an authenticator is bound, the check is spent. */
    public static function forget(): void
    {
        session()->forget(self::SESSION_KEY);
    }

    private static function current(User $user): ?array
    {
        $check = session(self::SESSION_KEY);
        if (! is_array($check) || ($check['user'] ?? null) !== (string) $user->id || (int) ($check['expires'] ?? 0) < now()->getTimestamp()) {
            return null;
        }

        return $check;
    }

    private static function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }
}
