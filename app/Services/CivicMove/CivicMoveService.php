<?php

namespace App\Services\CivicMove;

use App\Includes\MarscoinECDSA;
use App\Mail\CivicMoveConfirmMail;
use App\Mail\CivicMoveDoneMail;
use App\Models\Citizen;
use App\Models\CivicMove;
use App\Models\CivicWallet;
use App\Models\HDWallet;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Moves an account's civic identity to a new address made in the app.
 *
 * The old key may be known to someone else, so signatures alone do not
 * decide anything: the move takes effect only when it is confirmed from the
 * link mailed to the account's email address. Accounts without a usable
 * email go to manual review.
 */
class CivicMoveService
{
    public const MAX_CLOCK_SKEW = 600;

    public const LINK_HOURS = 48;

    public static function message(string $oldAddress, string $newAddress, int $t): string
    {
        return "Martian Republic civic move: {$oldAddress} -> {$newAddress} at {$t}";
    }

    /**
     * Handles POST /api/civic/move. Returns [http status, body].
     */
    public function request(User $user, array $input, ?string $ip, ?string $userAgent): array
    {
        $validator = Validator::make($input, [
            'old_address' => 'required|string|max:64',
            'new_address' => 'required|string|max:64',
            't' => 'required|integer',
            'sig_old' => 'required|string|max:200',
            'sig_new' => 'required|string|max:200',
        ]);
        if ($validator->fails()) {
            return [422, ['error' => 'The move request is incomplete or malformed.']];
        }

        $old = $input['old_address'];
        $new = $input['new_address'];
        $t = (int) $input['t'];

        $wallet = CivicWallet::where('user_id', $user->id)->first();
        if (! $wallet || ! is_string($wallet->public_addr) || ! hash_equals($wallet->public_addr, $old)) {
            return [422, ['error' => 'The old address is not the civic address of this account.']];
        }
        if (abs(time() - $t) > self::MAX_CLOCK_SKEW) {
            return [422, ['error' => 'The request is too old or its time is wrong. Check the phone\'s clock and try again.']];
        }
        if (! self::isMarscoinAddress($new)) {
            return [422, ['error' => 'The new address is not a valid Marscoin address.']];
        }
        if ($new === $old) {
            return [422, ['error' => 'The new address must be different from the old one.']];
        }

        $message = self::message($old, $new, $t);
        if (! self::signedBy($old, $input['sig_old'], $message)) {
            return [422, ['error' => 'The signature from the old address does not match.']];
        }
        if (! self::signedBy($new, $input['sig_new'], $message)) {
            return [422, ['error' => 'The signature from the new address does not match.']];
        }

        if ($this->unsafeForUser($new, $user->id)) {
            return [422, ['error' => 'This address cannot become a civic address. Create a new address in the app and try again.']];
        }
        if ($this->takenByAnotherUser($new, $user->id)) {
            return [409, ['error' => 'This address already belongs to another account.']];
        }

        $email = self::usableEmail($user);
        $token = $email ? bin2hex(random_bytes(32)) : null;

        $move = DB::transaction(function () use ($user, $old, $new, $token, $ip, $userAgent) {
            // A new request replaces any older one still open for this account.
            CivicMove::where('user_id', $user->id)
                ->whereIn('status', [CivicMove::AWAITING_EMAIL, CivicMove::MANUAL_REVIEW])
                ->update(['status' => CivicMove::CANCELLED, 'cancelled_at' => now(), 'updated_at' => now()]);

            return CivicMove::create([
                'user_id' => $user->id,
                'old_address' => $old,
                'new_address' => $new,
                'ref' => bin2hex(random_bytes(16)),
                'token_hash' => $token ? hash('sha256', $token) : null,
                'status' => $token ? CivicMove::AWAITING_EMAIL : CivicMove::MANUAL_REVIEW,
                'requested_ip' => $ip ? substr($ip, 0, 45) : null,
                'requested_user_agent' => $userAgent ? substr(preg_replace('/[^\x20-\x7E]/', '?', $userAgent), 0, 255) : null,
                'expires_at' => $token ? now()->addHours(self::LINK_HOURS) : null,
            ]);
        });

        if (! $token) {
            Log::warning("Civic move needs manual review (no usable email): user {$user->id}, ref {$move->ref}, {$old} -> {$new}");

            return [200, ['status' => CivicMove::MANUAL_REVIEW, 'ref' => $move->ref]];
        }

        try {
            Mail::to($email)->send(new CivicMoveConfirmMail($move, self::linkFor($token)));
        } catch (\Throwable $error) {
            report($error);
            CivicMove::where('id', $move->id)->update(['status' => CivicMove::CANCELLED, 'cancelled_at' => now(), 'updated_at' => now()]);

            return [503, ['error' => 'The confirmation email could not be sent. Please try again later.']];
        }

        Log::info("Civic move requested: user {$user->id}, ref {$move->ref}, {$old} -> {$new}");

        return [200, ['status' => CivicMove::AWAITING_EMAIL, 'ref' => $move->ref, 'email_hint' => self::emailHint($email)]];
    }

    /**
     * Handles GET /api/civic/move/{ref}. Null when there is no such request.
     */
    public function status(string $ref): ?array
    {
        if (! preg_match('/^[0-9a-f]{32}$/', $ref)) {
            return null;
        }
        $move = CivicMove::where('ref', $ref)->first();
        if (! $move) {
            return null;
        }
        $move->expireIfDue();

        return ['status' => $move->status, 'new_address' => $move->new_address];
    }

    public function findByToken(string $token): ?CivicMove
    {
        if (! preg_match('/^[0-9a-f]{64}$/', $token)) {
            return null;
        }

        return CivicMove::where('token_hash', hash('sha256', $token))->first();
    }

    /**
     * Carries out a request confirmed from the emailed link.
     *
     * Returns 'confirmed', the request's status when it is no longer open
     * ('expired', 'cancelled', 'confirmed_before'), or 'unavailable' when the
     * account or the new address changed in the meantime.
     */
    public function confirm(CivicMove $move): string
    {
        $move->expireIfDue();
        if ($move->status === CivicMove::CONFIRMED) {
            return 'confirmed_before';
        }
        if ($move->status !== CivicMove::AWAITING_EMAIL) {
            return $move->status;
        }

        try {
            $outcome = DB::transaction(function () use ($move) {
                // Row lock: of two simultaneous confirmations only one proceeds.
                $open = CivicMove::where('id', $move->id)->lockForUpdate()->first();
                if (! $open) {
                    return 'unavailable';
                }
                if ($open->status !== CivicMove::AWAITING_EMAIL) {
                    return $open->status === CivicMove::CONFIRMED ? 'confirmed_before' : $open->status;
                }
                if (! $open->expires_at || $open->expires_at->isPast()) {
                    $open->update(['status' => CivicMove::EXPIRED]);

                    return CivicMove::EXPIRED;
                }

                $uid = $open->user_id;
                $wallet = CivicWallet::where('user_id', $uid)->lockForUpdate()->first();
                if (! $wallet || $wallet->public_addr !== $open->old_address
                    || $this->unsafeForUser($open->new_address, $uid)
                    || $this->takenByAnotherUser($open->new_address, $uid)) {
                    $open->update(['status' => CivicMove::CANCELLED, 'cancelled_at' => now()]);

                    return 'unavailable';
                }

                $wallet->public_addr = $open->new_address;
                $wallet->encrypted_seed = 'UNSET';
                $wallet->save();

                Citizen::where('userid', $uid)->update(['public_address' => $open->new_address, 'updated_at' => now()]);
                Profile::where('userid', $uid)->update(['wallet_open' => 0, 'civic_wallet_open' => 0, 'updated_at' => now()]);

                DB::table('civic_wallet_migrations')->insert([
                    'user_id' => $uid,
                    'old_address' => $open->old_address,
                    'new_address' => $open->new_address,
                    'migration_txid' => null,
                    'status' => 'confirmed',
                    'old_encrypted_seed' => null,
                    'confirmed_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $open->update(['status' => CivicMove::CONFIRMED, 'confirmed_at' => now()]);

                // End every app and web session, including any opened with the old key.
                $this->endSessions($uid);

                return CivicMove::CONFIRMED;
            });
        } catch (QueryException $error) {
            // Most likely the new address was taken between the checks and the
            // write; the transaction rolled back, so nothing changed.
            report($error);

            return 'unavailable';
        }

        $move->refresh();
        if ($outcome === 'unavailable') {
            Log::warning("Civic move could not be completed: user {$move->user_id}, ref {$move->ref}");
        }
        if ($outcome !== CivicMove::CONFIRMED) {
            return $outcome;
        }

        Log::info("Civic move confirmed: user {$move->user_id}, ref {$move->ref}, {$move->old_address} -> {$move->new_address}");

        $user = User::find($move->user_id);
        $email = $user ? self::usableEmail($user) : null;
        if ($email) {
            try {
                Mail::to($email)->send(new CivicMoveDoneMail($move));
            } catch (\Throwable $error) {
                report($error);
            }
        }

        return CivicMove::CONFIRMED;
    }

    /**
     * "This wasn't me". Returns 'cancelled', 'cancelled_before' or
     * 'confirmed_before'.
     */
    public function cancel(CivicMove $move): string
    {
        $move->expireIfDue();

        $cancelled = DB::transaction(function () use ($move) {
            $cancelled = CivicMove::where('id', $move->id)
                ->whereIn('status', [CivicMove::AWAITING_EMAIL, CivicMove::EXPIRED])
                ->update(['status' => CivicMove::CANCELLED, 'cancelled_at' => now(), 'updated_at' => now()]);
            if ($cancelled === 1) {
                $this->endSessions($move->user_id);
            }

            return $cancelled;
        });

        if ($cancelled === 1) {
            Log::warning("Civic move refused by the account owner (\"this wasn't me\"): user {$move->user_id}, ref {$move->ref}, {$move->old_address} -> {$move->new_address}, requested from {$move->requested_ip}");

            return CivicMove::CANCELLED;
        }

        $move->refresh();
        if ($move->status === CivicMove::CONFIRMED) {
            Log::warning("\"This wasn't me\" pressed on an already confirmed civic move: user {$move->user_id}, ref {$move->ref}");

            return 'confirmed_before';
        }

        return 'cancelled_before';
    }

    /**
     * Signs the account out everywhere: deletes its app tokens, and ends its
     * web sessions (session epoch, see EnforceSessionEpoch) including
     * remember-me cookies.
     */
    private function endSessions(int $userId): void
    {
        User::find($userId)?->tokens()->delete();
        User::where('id', $userId)->update(['session_epoch' => now(), 'remember_token' => Str::random(60)]);
    }

    /**
     * A Marscoin pay-to-public-key-hash address (version byte 50, "M...")
     * with a valid checksum.
     */
    public static function isMarscoinAddress(mixed $address): bool
    {
        if (! is_string($address) || ! preg_match('/^M[1-9A-HJ-NP-Za-km-z]{24,34}$/', $address)) {
            return false;
        }
        try {
            $ecdsa = new MarscoinECDSA;
            $hex = $ecdsa->base58_decode($address);

            return strlen($hex) === 50 && str_starts_with($hex, '32') && $ecdsa->validateAddress($address);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Bitcoin-style message signature check, as used by /api/token.
     */
    public static function signedBy(string $address, mixed $signature, string $message): bool
    {
        if (! is_string($signature) || $signature === '' || strlen($signature) > 200) {
            return false;
        }
        try {
            return (new MarscoinECDSA)->checkSignatureForMessage($address, $signature, $message) === true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The account's email if mail to it can reach the owner. Addresses at
     * martianrepublic.org are placeholders made at app sign-up.
     */
    public static function usableEmail(User $user): ?string
    {
        $email = trim((string) $user->email);
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $domain = strtolower(substr($email, strrpos($email, '@') + 1));
        if ($domain === 'martianrepublic.org' || str_ends_with($domain, '.martianrepublic.org')) {
            return null;
        }

        return $email;
    }

    /**
     * "lennart@gmail.com" becomes "l***@g***.com".
     */
    public static function emailHint(string $email): string
    {
        $at = strrpos($email, '@');
        $local = substr($email, 0, $at);
        $domain = substr($email, $at + 1);
        $dot = strrpos($domain, '.');
        $tld = $dot === false ? '' : substr($domain, $dot);

        return mb_substr($local, 0, 1).'***@'.mb_substr($domain, 0, 1).'***'.$tld;
    }

    public static function linkFor(string $token): string
    {
        // Built from the configured site address, never from the request's
        // Host header, so a forged Host cannot redirect the link.
        return rtrim((string) config('app.url'), '/').'/civic/move/'.$token;
    }

    /**
     * Whether another account already uses the address.
     */
    private function takenByAnotherUser(string $address, int $userId): bool
    {
        $notMine = fn (string $column) => fn ($q) => $q->where($column, '!=', $userId)->orWhereNull($column);

        return CivicWallet::where('public_addr', $address)->where($notMine('user_id'))->exists()
            || HDWallet::where('public_addr', $address)->where($notMine('user_id'))->exists()
            || Citizen::where('public_address', $address)->where($notMine('userid'))->exists();
    }

    /**
     * Addresses whose keys must be treated as exposed: old web wallets (their
     * encrypted seeds were stored on the server) and civic addresses that
     * have already been moved away from.
     */
    private function unsafeForUser(string $address, int $userId): bool
    {
        return HDWallet::where('public_addr', $address)->where('user_id', $userId)->exists()
            || CivicMove::addressMovedAway($address);
    }
}
