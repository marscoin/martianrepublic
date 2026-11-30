<?php

/*
|--------------------------------------------------------------------------
| Sign-up limits
|--------------------------------------------------------------------------
|
| A wallet sign-in (the app's /api/token, or the website's QR code) with an
| address no account knows creates an account. On 2026-11-22, 58 accounts
| were made that way in five minutes and drew the day's welcome grants.
| New accounts are counted per network (IPv4 /24, IPv6 /48; see
| App\Support\NetworkPrefix) over a rolling day.
|
*/

return [
    'wallet_accounts_per_network_per_day' => (int) env('SIGNUP_WALLET_ACCOUNTS_PER_NETWORK_PER_DAY', 3),
];
