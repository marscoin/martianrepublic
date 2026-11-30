<?php

namespace App\Includes;

use App\Models\Profile;

/**
 * Citizenship by endorsement, as the chain tracker applies it
 * (scripts/track_blockchain.py, endorsements_required). Keep them in step.
 */
class CitizenshipRules
{
    public const MIN_ENDORSEMENTS = 2;

    public const MAX_ENDORSEMENTS = 5;

    /**
     * Endorsements, from distinct citizens, that make a member a citizen:
     * 10% of the citizens, at most 5 and at least 2.
     */
    public static function endorsementsRequired(?int $citizens = null): int
    {
        $citizens ??= Profile::where('citizen', 1)->count();

        return max(min(intdiv(max($citizens, 0), 10), self::MAX_ENDORSEMENTS), self::MIN_ENDORSEMENTS);
    }
}
