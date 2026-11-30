<?php

namespace App\Services;

use App\Support\NetworkPrefix;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Accounts created by wallet sign-in (app token or QR code), counted per
 * network (IPv4 /24, IPv6 /48) over a day. See config/signup.php.
 */
class NewAccountLimit
{
    public const MESSAGE = 'Too many new accounts were made from this network today. Please try again tomorrow.';

    /** Count one new account for the network; false when over the limit. */
    public static function take(?string $ip): bool
    {
        $network = NetworkPrefix::of($ip);
        $key = 'wallet-accounts:'.hash_hmac('sha256', $network, (string) config('app.key'));
        $count = RateLimiter::hit($key, 86400);
        if ($count > max(1, (int) config('signup.wallet_accounts_per_network_per_day', 3))) {
            Log::warning('Wallet sign-up refused: network limit', ['network_hash' => substr(hash('sha256', $network), 0, 12), 'count' => $count]);

            return false;
        }

        return true;
    }
}
