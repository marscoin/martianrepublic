<?php

namespace App\Services;

use App\Models\Feed;

/**
 * An open application: the applicant's application (GP) is mined on the
 * chain and they are not a citizen yet. Only then can citizens endorse them
 * or send the application back. Saved details alone (profile.has_application)
 * are a draft: they cost nothing to create, so drafts are never listed for
 * others to see or fund.
 */
class OpenApplications
{
    /** Accounts kept out of public applicant lists. */
    public const HIDDEN = [6462];

    /**
     * Limits a query (Eloquent or query builder) to open applications, given
     * the column holding the user id.
     */
    public static function constrain($query, string $userColumn)
    {
        return $query
            ->whereExists(fn ($q) => $q->from('feed as open_gp')->whereColumn('open_gp.userid', $userColumn)
                ->where('open_gp.tag', 'GP')->whereNotNull('open_gp.mined'))
            ->whereNotExists(fn ($q) => $q->from('feed as open_ct')->whereColumn('open_ct.userid', $userColumn)
                ->where('open_ct.tag', 'CT')->whereNotNull('open_ct.mined'))
            ->whereNotExists(fn ($q) => $q->from('profile as open_p')->whereColumn('open_p.userid', $userColumn)
                ->where('open_p.citizen', 1));
    }

    /** Whether the user's application is mined on the chain. */
    public static function published(int $userId): bool
    {
        return Feed::where('userid', $userId)->where('tag', 'GP')->whereNotNull('mined')->exists();
    }
}
