<?php

return [
    // Moving a civic identity from the app (POST /api/civic/move). Off until the
    // move is also recorded on-chain; the status and confirmation pages keep working.
    'move_enabled' => (bool) env('CIVIC_MOVE_ENABLED', false),
];
