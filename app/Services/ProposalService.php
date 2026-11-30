<?php

namespace App\Services;

use App\Includes\GovernanceTiers;
use App\Models\Feed;
use App\Models\Profile;
use App\Models\Proposal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Proposal lifecycle management — phase transitions, tallying, sunset.
 * Extracted from CongressController to enable reuse by scanner, cron, and tests.
 */
class ProposalService
{
    /**
     * Synchronize proposal phases based on timestamps.
     * Should be called on every Congress page load and by the scheduler.
     */
    public function syncPhases(): void
    {
        $now = now();

        // Tier challenges that have run their course end first, so their
        // proposals move on with the others.
        $this->resolveChallenges();

        // Only a proposal whose transaction is mined moves on. The website
        // records one from a mempool transaction, which may never be mined;
        // the chain tracker sets `mined` when it sees it in a block.

        // Screening → voting
        Proposal::where('status', 'screening')
            ->whereNotNull('mined')
            ->whereNotNull('screening_ends_at')
            ->where('screening_ends_at', '<=', $now)
            ->update(['status' => 'voting']);

        // Voting closed: decide the result, once the chain tracker has
        // counted every vote cast in time (see TrackerProgress). Until then
        // the proposal stays in 'voting'.
        $tracker = app(TrackerProgress::class);
        Proposal::where('status', 'voting')
            ->whereNotNull('mined')
            ->whereNotNull('voting_ends_at')
            ->where('voting_ends_at', '<=', $now)
            ->get()
            ->filter(fn (Proposal $proposal) => $tracker->votesFinal($proposal->voting_ends_at))
            ->each(fn (Proposal $proposal) => $this->decide($proposal));

        // Legacy expiration (pre-tier proposals)
        Proposal::whereNull('voting_ends_at')
            ->where('active', 1)
            ->whereNotNull('mined')
            ->whereNotNull('duration')
            ->get(['id', 'mined', 'duration'])
            ->filter(fn (Proposal $proposal) => \Illuminate\Support\Carbon::parse($proposal->mined)->addDays((int) $proposal->duration)->lt($now))
            ->each(fn (Proposal $proposal) => Proposal::where('id', $proposal->id)->update(['active' => 0]));

        // In force → sunset
        Proposal::whereIn('status', ['active', 'passed'])
            ->whereNotNull('sunset_at')
            ->where('sunset_at', '<=', $now)
            ->update(['status' => 'sunset', 'active' => 0]);
    }

    /**
     * How long a tier challenge stays open at most. It also ends when the
     * proposal's screening period ends, whichever comes first.
     */
    public const CHALLENGE_HOURS = 48;

    /**
     * Who may challenge a proposal's tier: a citizen as the chain tracker
     * counts them (a mined citizenship record, or the profile flag the
     * tracker sets), as CivicMove\MoveRequests::isCitizen.
     */
    public function isCitizen(int $userId): bool
    {
        return Feed::where('userid', $userId)->where('tag', 'CT')->whereNotNull('mined')->exists()
            || (int) Profile::where('userid', $userId)->value('citizen') === 1;
    }

    /**
     * When a challenge filed now ends: 48 hours later, or at the end of
     * the proposal's screening, whichever is first.
     */
    public function challengeExpiry(Proposal $proposal): Carbon
    {
        $expires = now()->addHours(self::CHALLENGE_HOURS);
        if (! empty($proposal->screening_ends_at)) {
            $expires = $expires->min(Carbon::parse($proposal->screening_ends_at));
        }

        return $expires;
    }

    /**
     * End the tier challenges whose time is up, so that no challenge holds
     * a proposal in 'challenged' for good. Runs whenever phases sync
     * (every Congress page and API read); no scheduler is needed.
     *
     * A challenge is due at its expires_at, or when its proposal's screening
     * has ended. It is decided by the citizens' challenge votes: more votes
     * to reclassify than to keep raises the tier ('reclassified'); otherwise
     * the tier stands ('upheld', or 'expired' when nobody voted). Either
     * way the proposal returns from 'challenged' to 'screening', and moves
     * to voting when its screening ends.
     */
    public function resolveChallenges(): void
    {
        $now = now();

        DB::table('proposal_challenges')
            ->where('status', 'open')
            ->where(fn ($q) => $q->whereNull('expires_at')
                ->orWhere('expires_at', '<=', $now)
                ->orWhereExists(fn ($p) => $p->from('proposals')
                    ->whereColumn('proposals.id', 'proposal_challenges.proposal_id')
                    ->whereNotNull('proposals.screening_ends_at')
                    ->where('proposals.screening_ends_at', '<=', $now)))
            ->orderBy('id')
            ->get()
            ->each(fn ($challenge) => $this->resolveChallenge($challenge));

        // A proposal left 'challenged' with no open challenge (as every
        // challenge filed before challenges could end) returns to screening.
        Proposal::where('status', 'challenged')
            ->whereNotExists(fn ($q) => $q->from('proposal_challenges')
                ->whereColumn('proposal_challenges.proposal_id', 'proposals.id')
                ->where('proposal_challenges.status', 'open'))
            ->update(['status' => 'screening']);
    }

    private function resolveChallenge(object $challenge): void
    {
        DB::transaction(function () use ($challenge) {
            $votes = DB::table('challenge_votes')
                ->where('challenge_id', $challenge->id)
                ->selectRaw('vote, COUNT(*) as n')
                ->groupBy('vote')
                ->pluck('n', 'vote');
            $keep = (int) ($votes['keep'] ?? 0);
            $reclassify = (int) ($votes['reclassify'] ?? 0);
            $outcome = $reclassify > $keep ? 'reclassified' : ($keep + $reclassify > 0 ? 'upheld' : 'expired');

            $ended = DB::table('proposal_challenges')
                ->where('id', $challenge->id)
                ->where('status', 'open')
                ->update([
                    'status' => $outcome,
                    'votes_keep' => $keep,
                    'votes_reclassify' => $reclassify,
                    'resolved_at' => now(),
                    'updated_at' => now(),
                ]);
            if ($ended !== 1) {
                return;
            }

            $proposal = Proposal::find($challenge->proposal_id);
            if ($proposal) {
                if ($outcome === 'reclassified' && GovernanceTiers::isValidReclassification((string) $proposal->tier, (string) $challenge->proposed_tier)) {
                    $this->reclassify($proposal, $challenge->proposed_tier);
                }
                if ($proposal->status === 'challenged') {
                    $proposal->status = 'screening';
                }
                $proposal->save();
            }

            Log::info('Tier challenge ended', ['challenge' => $challenge->id, 'proposal' => $challenge->proposal_id, 'outcome' => $outcome, 'keep' => $keep, 'reclassify' => $reclassify]);
        });
    }

    /**
     * Raise a proposal to a higher tier: the tier's quorum, threshold,
     * voting window and sunset, counted from the end of its screening.
     */
    private function reclassify(Proposal $proposal, string $tier): void
    {
        $config = GovernanceTiers::get($tier);
        if (! $config) {
            return;
        }
        $proposal->tier = $tier;
        $proposal->participation = $config['quorum_percent'];
        $proposal->threshold = $config['threshold'];
        $proposal->duration = $config['duration_sols'];
        $proposal->expiration = $config['sunset_sols'];

        if (! empty($proposal->screening_ends_at)) {
            $screeningEnds = Carbon::parse($proposal->screening_ends_at);
            $start = GovernanceTiers::TEST_MODE
                ? $screeningEnds->copy()->subMinutes(GovernanceTiers::SCREENING_DURATION_SOLS * GovernanceTiers::TEST_MODE_MINUTES_PER_SOL)
                : $screeningEnds->copy()->subDays(GovernanceTiers::SCREENING_DURATION_SOLS);
            $times = GovernanceTiers::calculateTimestamps($tier, $start);
            $proposal->voting_ends_at = $times['voting_ends_at'];
            $proposal->timelock_ends_at = $times['timelock_ends_at'];
            $proposal->sunset_at = $times['sunset_at'];
        }
    }

    /**
     * Record the result of a proposal whose voting window has closed.
     *
     * It passes when enough citizens took part (quorum, counting abstentions)
     * and the share of yes among yes and no votes reaches the tier threshold.
     * A passed proposal takes effect when its timelock ends.
     */
    public function decide(Proposal $proposal): string
    {
        $outcome = $this->tallyVotes($proposal->id);
        $status = $outcome['passed'] ? 'passed' : 'rejected';

        $proposal->status = $status;
        $proposal->active = 0;
        if ($outcome['passed']) {
            $proposal->enacted_at = $proposal->timelock_ends_at ?? $proposal->voting_ends_at;
        }
        $proposal->save();

        Log::info('Proposal decided', ['id' => $proposal->id, 'result' => $status] + $outcome);

        return $status;
    }

    /**
     * Number of citizens entitled to vote: the base for quorum.
     */
    public function citizenCount(): int
    {
        return DB::table('feed')->where('tag', 'CT')->distinct()->count('userid');
    }

    /**
     * Tally votes for a proposal against its tier's quorum and threshold.
     *
     * Percentages are of yes and no votes; abstentions count toward turnout
     * (and so toward quorum) only.
     */
    public function tallyVotes(int $proposalId): array
    {
        $counts = DB::table('votes')
            ->where('proposal_id', $proposalId)
            ->selectRaw('vote, COUNT(*) as n')
            ->groupBy('vote')
            ->pluck('n', 'vote');

        $yays = (int) ($counts['Y'] ?? 0);
        $nays = (int) ($counts['N'] ?? 0);
        $abstains = (int) ($counts['A'] ?? 0);
        $total = $yays + $nays;
        $turnout = $total + $abstains;
        $yayPct = $total > 0 ? round(100 * $yays / $total, 2) : 0;
        $nayPct = $total > 0 ? round(100 * $nays / $total, 2) : 0;

        $tier = GovernanceTiers::get(Proposal::where('id', $proposalId)->value('tier') ?? 'signal') ?? GovernanceTiers::TIERS['signal'];
        $citizens = $this->citizenCount();
        $quorumRequired = max(1, (int) ceil($citizens * $tier['quorum_percent'] / 100));
        $quorumMet = $turnout >= $quorumRequired;

        return [
            'yays' => $yays,
            'nays' => $nays,
            'abstains' => $abstains,
            'total' => $total,
            'turnout' => $turnout,
            'yay_percent' => $yayPct,
            'nay_percent' => $nayPct,
            'threshold' => $tier['threshold'],
            'citizens' => $citizens,
            'quorum_percent' => $tier['quorum_percent'],
            'quorum_required' => $quorumRequired,
            'quorum_met' => $quorumMet,
            'passed' => $quorumMet && $total > 0 && $yayPct >= $tier['threshold'],
        ];
    }

    /**
     * Get proposal stats for the dashboard.
     */
    public function getStats(): array
    {
        return [
            'total' => Proposal::count(),
            'active' => Proposal::where('active', 1)->count(),
            'passed' => Proposal::where('status', 'passed')->count(),
            'rejected' => Proposal::where('status', 'rejected')->count(),
            'citizens' => DB::table('feed')->where('tag', 'CT')->distinct('userid')->count('userid'),
            'general_public' => DB::table('feed')->where('tag', 'GP')->distinct('userid')->count('userid'),
        ];
    }
}
