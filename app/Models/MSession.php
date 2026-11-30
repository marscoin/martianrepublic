<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A QR sign-in: the login page shows a code, the app signs its challenge
 * (AuthApiController::marsAuth), and the browser that showed the code
 * finishes the sign-in (wauth).
 *
 * The sid is bound to the browser session that asked for it (it is kept in
 * that session under SESSION_KEY), the app may sign it only while it is
 * fresh, and the browser may use a signed one once, shortly after signing.
 */
class MSession extends Model
{
    protected $table = 'mars_sessions';

    protected $primaryKey = 'sid';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['sid', 'v', 's'];

    public $timestamps = false;

    protected $casts = ['created_at' => 'datetime', 'signed_at' => 'datetime'];

    /** Where the browser session keeps the sid of its code. */
    public const SESSION_KEY = 'qr_login_sid';

    /** The app may sign a code this long after it was made. */
    public const SIGN_WITHIN_SECONDS = 300;

    /** The page shows a new code once its code is this old. */
    public const ROTATE_AFTER_SECONDS = 240;

    /** The browser must finish signing in this long after the app signed. */
    public const USE_WITHIN_SECONDS = 120;

    /**
     * The code of this browser session: the current one while it is fresh
     * or signed and waiting to be used, otherwise a new one.
     */
    public static function forThisBrowser(): self
    {
        $sid = session(self::SESSION_KEY);
        $current = is_string($sid) ? self::find($sid) : null;
        if ($current && ($current->readyForBrowser()
            || ($current->s === null && $current->created_at?->gt(now()->subSeconds(self::ROTATE_AFTER_SECONDS))))) {
            return $current;
        }

        self::prune();
        $session = (new self)->forceFill([
            'sid' => now()->timestamp.'_'.bin2hex(random_bytes(10)),
            'v' => '',
            'created_at' => now(),
        ]);
        $session->save();
        session()->put(self::SESSION_KEY, $session->sid);

        return $session;
    }

    /**
     * The code this browser session asked for, or null. A sid named by the
     * request must be that same one.
     */
    public static function boundToThisBrowser(?string $sid): ?self
    {
        $bound = session(self::SESSION_KEY);
        if (! is_string($bound) || $bound === '' || ($sid !== null && ! hash_equals($bound, $sid))) {
            return null;
        }

        return self::find($bound);
    }

    /** The app may still sign this code. */
    public function acceptsSignature(): bool
    {
        return $this->s === null && $this->created_at !== null
            && $this->created_at->gt(now()->subSeconds(self::SIGN_WITHIN_SECONDS));
    }

    /** Signed by the app, recently enough for the browser to use it. */
    public function readyForBrowser(): bool
    {
        return $this->s !== null && $this->s !== '' && $this->signed_at !== null
            && $this->signed_at->gt(now()->subSeconds(self::USE_WITHIN_SECONDS));
    }

    /**
     * Delete expired codes, a batch at a time. Codes signed before codes
     * expired (no created_at, s set) are kept: they cannot be used (they
     * belong to no browser session and have no signed_at), and they are the
     * only record of those QR sign-ins (`php artisan civic:unproven-wallets`).
     */
    public static function prune(): void
    {
        self::query()
            ->where(fn ($q) => $q->where('created_at', '<', now()->subHour())
                ->orWhere(fn ($legacy) => $legacy->whereNull('created_at')->whereNull('s')))
            ->limit(1000)
            ->delete();
    }
}
