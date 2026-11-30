<?php

namespace App\Services;

use App\Models\Feed;
use Illuminate\Support\Facades\Cache;

/**
 * What a user's browser says it has just broadcast, kept only so their own
 * pages can say "waiting for the chain" until the block is mined.
 *
 * Nothing here is a civic record. The feed, citizenship and the general
 * public are written only by the chain tracker, from mined transactions.
 * A pending entry is shown to its own user only, and lapses on its own.
 */
class PendingCivicRecords
{
    public const HOURS = 6;

    public static function remember(int $userId, string $tag, string $txid, ?string $subject = null): void
    {
        Cache::put(self::key($userId, $tag, $subject), $txid, now()->addHours(self::HOURS));
    }

    /**
     * Whether the user reported such a broadcast in the last few hours that
     * the chain tracker has not recorded yet.
     */
    public static function has(int $userId, string $tag, ?string $subject = null): bool
    {
        $txid = Cache::get(self::key($userId, $tag, $subject));
        if (! is_string($txid)) {
            return false;
        }

        return ! Feed::where('txid', $txid)->where('tag', $tag)->whereNotNull('mined')->exists();
    }

    private static function key(int $userId, string $tag, ?string $subject): string
    {
        return 'civic-pending:'.$userId.':'.$tag.($subject === null ? '' : ':'.hash('sha256', $subject));
    }
}
