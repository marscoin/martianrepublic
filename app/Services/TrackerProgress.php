<?php

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * How far the chain tracker (scripts/track_blockchain.py) has read the
 * chain, from the tracker_state row it writes with every block.
 *
 * Votes are chain records the tracker counts as it reads blocks. A result
 * computed before it has read past the end of voting would leave out votes
 * that were cast in time, so a proposal is decided only once the tracker
 * has processed a block whose median time is past the end of voting, with
 * TRACKER_SETTLE_BLOCKS more blocks on top (settled_median_time). Every
 * block the tracker processes already had TRACKER_CONFIRMATIONS
 * confirmations.
 */
class TrackerProgress
{
    private ?object $state = null;

    private bool $loaded = false;

    /** The tracker_state row, or null before the tracker has written one. */
    public function state(): ?object
    {
        if (! $this->loaded) {
            try {
                $this->state = DB::table('tracker_state')->where('id', 1)->first();
            } catch (QueryException) {
                $this->state = null; // the table is not migrated yet: nothing is final
            }
            $this->loaded = true;
        }

        return $this->state;
    }

    /** Whether every vote cast before $votingEndsAt has been counted. */
    public function votesFinal(mixed $votingEndsAt): bool
    {
        $settled = $this->state()?->settled_median_time;
        if ($settled === null || $votingEndsAt === null) {
            return false;
        }

        return Carbon::parse($settled, 'UTC')->gte(Carbon::parse($votingEndsAt, 'UTC'));
    }
}
