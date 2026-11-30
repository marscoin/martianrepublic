<?php

namespace App\Services;

use App\Includes\AppHelper;
use App\Includes\MarscoinECDSA;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Proof that the signed-in user holds the key of an address before the
 * website records the address as one of their wallets.
 *
 * The server issues a challenge naming the account and the address; the
 * browser signs it with the address's key (a Bitcoin-style signed message,
 * public/assets/wallet/js/key-proof.js) and sends the signature with the
 * registration. The challenge lives in the browser session, belongs to one
 * user and one address, expires after CHALLENGE_SECONDS and is consumed by
 * the first verification, valid or not.
 *
 * Proofs, and sign-ins that prove an address (app token, QR), are recorded
 * in wallet_key_proofs for `php artisan civic:unproven-wallets`.
 */
class WalletKeyProof
{
    public const SESSION_KEY = 'wallet_key_challenge';

    public const CHALLENGE_SECONDS = 600;

    public const BY_WEBSITE_SIGNATURE = 'website-signature';

    public const BY_APP_SIGN_IN = 'app-sign-in';

    public const BY_QR_SIGN_IN = 'qr-sign-in';

    /** @return array{message: string, expires_at: string} */
    public function issue(User $user, string $address): array
    {
        $expires = now()->addSeconds(self::CHALLENGE_SECONDS);
        $message = "Martian Republic: this wallet is mine\n"
            ."domain: martianrepublic.org\n"
            ."account: {$user->id}\n"
            ."address: {$address}\n"
            .'nonce: '.bin2hex(random_bytes(16))."\n"
            .'expires: '.$expires->toIso8601ZuluString();

        session()->put(self::SESSION_KEY, [
            'user' => (string) $user->id,
            'address' => $address,
            'message' => $message,
            'expires' => $expires->getTimestamp(),
        ]);

        return ['message' => $message, 'expires_at' => $expires->toIso8601ZuluString()];
    }

    /**
     * Whether the signature is by the address over the challenge this
     * session was given for this user and address. Consumes the challenge.
     */
    public function verify(User $user, string $address, mixed $signature): bool
    {
        $challenge = session()->pull(self::SESSION_KEY);
        if (! is_array($challenge) || ! is_string($signature) || $signature === '' || strlen($signature) > 200
            || ($challenge['user'] ?? null) !== (string) $user->id
            || ! hash_equals((string) ($challenge['address'] ?? ''), $address)
            || (int) ($challenge['expires'] ?? 0) < now()->getTimestamp()
            || AppHelper::sanitizeMarsAddress($address) === null) {
            return false;
        }

        try {
            $valid = (new MarscoinECDSA)->checkSignatureForMessage($address, $signature, (string) $challenge['message']);
        } catch (\Throwable) {
            $valid = false;
        }
        if ($valid) {
            self::record($address, (int) $user->id, self::BY_WEBSITE_SIGNATURE);
        } else {
            Log::warning('Wallet key proof failed', ['user' => $user->id, 'address' => $address]);
        }

        return $valid;
    }

    /**
     * Note that the address proved its key for the account. Never fails the
     * sign-in or registration it is part of.
     */
    public static function record(string $address, int $userId, string $method): void
    {
        try {
            $now = now();
            $updated = DB::table('wallet_key_proofs')
                ->where('address', $address)->where('user_id', $userId)->where('method', $method)
                ->update(['last_proven_at' => $now]);
            if ($updated === 0) {
                DB::table('wallet_key_proofs')->insertOrIgnore([
                    'address' => $address, 'user_id' => $userId, 'method' => $method,
                    'first_proven_at' => $now, 'last_proven_at' => $now,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Could not record a wallet key proof', ['user' => $userId, 'method' => $method, 'error' => $e->getMessage()]);
        }
    }
}
