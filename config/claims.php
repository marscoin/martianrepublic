<?php

/*
| Claims notice for wallets emptied in the November 2026 theft. The app reads
| it from GET /api/claims/notice. Off unless the notice file says otherwise.
|
| The file lives outside the web root and is written only with
|   php artisan claims:notice --open --addresses=/path/to/addresses.txt
|   php artisan claims:notice --close
| It is read at request time (not here), so `config:cache` does not freeze it
| and the Foundation can open or close the notice without a deploy.
*/

return [
    'notice_file' => env('CLAIMS_NOTICE_FILE', storage_path('app/claims/notice.json')),

    // Text used by `claims:notice --open` unless given on the command line.
    'defaults' => [
        'incident' => '2026-11',
        'title' => 'Coins taken from this wallet can be claimed',
        'message' => 'Coins were taken from this wallet in the November 2026 theft. The Marscoin Foundation is handling claims for them. Read how to file a claim.',
        'url' => 'https://martianrepublic.org/claims',
    ],
];
