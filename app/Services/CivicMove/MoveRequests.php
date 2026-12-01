<?php

namespace App\Services\CivicMove;

use App\Models\Ballot;
use App\Models\Citizen;
use App\Models\CivicMoveRequest;
use App\Models\CivicMoveVote;
use App\Models\CivicWallet;
use App\Models\Feed;
use App\Models\HDWallet;
use App\Models\Profile;
use App\Models\RetiredAddress;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reads citizen-approved civic move requests (MarsWallet
 * docs/CIVIC_MOVE_SPEC.md) and a citizen's to-do list. Read only: the
 * requests and votes are written by the chain tracker, which also decides
 * when a move applies. Approvals and objections are counted here the way
 * the tracker counts them (counted_move_votes in scripts/track_blockchain.py).
 */
class MoveRequests
{
    public const LIST_LIMIT = 50;

    public const TODO_LIMIT = 10;

    private const KIND_ORDER = ['approve-move' => 0, 'vote' => 1, 'endorse' => 2];

    /** @var array<int, bool> */
    private array $citizens = [];

    /** @var array<string, int|null> */
    private array $owners = [];

    /** @var array<string, bool> */
    private array $retired = [];

    /**
     * K, the approvals a move needs: the endorsement threshold,
     * max(min(floor(10% of citizens), 5), 2).
     */
    public function needed(): int
    {
        return max(min(intdiv(Profile::where('citizen', 1)->count(), 10), 5), 2);
    }

    /** As the tracker's is_citizen_user: a citizenship record from the chain, or the profile flag. */
    public function isCitizen(int $userId): bool
    {
        if (! array_key_exists($userId, $this->citizens)) {
            $this->citizens[$userId] = Feed::where('userid', $userId)->where('tag', 'CT')->whereNotNull('mined')->exists()
                || (int) Profile::where('userid', $userId)->value('citizen') === 1;
        }

        return $this->citizens[$userId];
    }

    /**
     * The open requests this citizen may approve or object to, newest first,
     * with their own vote. Nobody acts on their own move, and only citizens
     * act at all.
     */
    public function forCitizen(User $user): array
    {
        if (! $this->isCitizen($user->id)) {
            return [];
        }
        $requests = CivicMoveRequest::whereIn('status', CivicMoveRequest::OPEN)
            ->where('user_id', '!=', $user->id)
            ->orderByDesc('opened_height')->orderByDesc('id')
            ->limit(self::LIST_LIMIT)->get();
        $mine = CivicMoveVote::whereIn('request_id', $requests->pluck('id'))
            ->where('voter_user_id', $user->id)->pluck('approve', 'request_id');

        return $this->present($requests)->map(function (array $item, int $id) use ($mine) {
            $item['my_vote'] = $mine->has($id) ? ($mine[$id] ? 'approve' : 'object') : null;

            return $item;
        })->values()->all();
    }

    /** One request by its MV_ transaction id, in any state, or null. */
    public function one(string $txid): ?array
    {
        $request = CivicMoveRequest::where('txid', $txid)->first();

        return $request ? $this->present(collect([$request]))->first() : null;
    }

    /**
     * The citizen's top actions, most urgent first: move requests they have
     * not answered, proposals in their voting window they have not cast a
     * ballot for, and applicants with a photo waiting for endorsement,
     * unless their application was sent back and not yet fixed.
     */
    public function todo(User $user): array
    {
        if (! $this->isCitizen($user->id)) {
            return [];
        }
        $items = array_merge($this->moveTodo($user), $this->voteTodo($user), $this->endorseTodo($user));
        usort($items, function (array $a, array $b) {
            if ($a['due_at'] !== $b['due_at']) {
                if ($a['due_at'] === null || $b['due_at'] === null) {
                    return $a['due_at'] === null ? 1 : -1;
                }

                return strcmp($a['due_at'], $b['due_at']);
            }

            return self::KIND_ORDER[$a['kind']] <=> self::KIND_ORDER[$b['kind']];
        });

        return array_slice($items, 0, self::TODO_LIMIT);
    }

    /**
     * The app's shape for each request, keyed by request id.
     *
     * @param  Collection<int, CivicMoveRequest>  $requests
     * @return Collection<int, array>
     */
    private function present(Collection $requests): Collection
    {
        $tallies = $this->tallies($requests);
        $needed = $this->needed();
        $citizens = Citizen::whereIn('userid', $requests->pluck('user_id')->unique())->get()->keyBy('userid');

        return $requests->mapWithKeys(function (CivicMoveRequest $request) use ($tallies, $needed, $citizens) {
            $citizen = $citizens->get($request->user_id);
            [$approvals, $objections] = $tallies[$request->id];

            return [$request->id => [
                'txid' => $request->txid,
                'user' => ['id' => $request->user_id, 'name' => self::name($citizen), 'avatar' => self::avatar($citizen)],
                'old' => $request->old_address,
                'new' => $request->new_address,
                'note' => (string) ($request->note ?? ''),
                'requested_at' => self::iso(self::opened($request)),
                'approvals' => $approvals,
                'objections' => $objections,
                'needed' => $needed,
                'window_ends_at' => self::iso(self::windowEnds($request)),
                'status' => $request->status,
            ]];
        });
    }

    /**
     * [request id => [approvals, objections]] that count now: each citizen
     * once, from an address that is not retired and still acts for them,
     * never the subject.
     *
     * @param  Collection<int, CivicMoveRequest>  $requests
     */
    private function tallies(Collection $requests): array
    {
        $tallies = $requests->mapWithKeys(fn (CivicMoveRequest $request) => [$request->id => [0, 0]])->all();
        $subjects = $requests->pluck('user_id', 'id')->all();
        foreach (CivicMoveVote::whereIn('request_id', array_keys($tallies))->get() as $vote) {
            $voter = $vote->voter_user_id;
            if ($voter === (int) $subjects[$vote->request_id]
                || $this->isRetired($vote->voter_address)
                || $this->owner($vote->voter_address) !== $voter
                || ! $this->isCitizen($voter)) {
                continue;
            }
            $tallies[$vote->request_id][$vote->approve ? 0 : 1]++;
        }

        return $tallies;
    }

    private function moveTodo(User $user): array
    {
        $requests = CivicMoveRequest::whereIn('status', CivicMoveRequest::OPEN)
            ->where('user_id', '!=', $user->id)
            ->whereNotIn('id', CivicMoveVote::where('voter_user_id', $user->id)->select('request_id'))
            ->orderBy('opened_height')->orderBy('id')
            ->limit(self::TODO_LIMIT)->get();
        $presented = $this->present($requests);

        return $requests->map(function (CivicMoveRequest $request) use ($presented) {
            $item = $presented[$request->id];
            $windowEnds = self::windowEnds($request);
            // Approvals count until the request expires; most needed before the window closes.
            $due = $windowEnds && $windowEnds->isFuture() ? $windowEnds : self::expires($request);

            return [
                'kind' => 'approve-move',
                'title' => self::clip("{$item['user']['name']} asks to move their civic identity", 120),
                'detail' => self::clip("Approve only if you have confirmed with them directly. {$item['approvals']} of {$item['needed']} approvals so far.", 200),
                'due_at' => self::iso($due),
                'ref' => $request->txid,
            ];
        })->all();
    }

    private function voteTodo(User $user): array
    {
        $now = now();

        return DB::table('proposals')
            ->whereIn('status', ['screening', 'voting', 'voting_extended'])
            ->whereNotNull('mined')
            ->whereNotNull('screening_ends_at')->where('screening_ends_at', '<=', $now)
            ->whereNotNull('voting_ends_at')->where('voting_ends_at', '>', $now)
            ->whereNotIn('id', Ballot::where('userid', $user->id)->where('status', 'used')->select('proposalid'))
            ->orderBy('voting_ends_at')->orderBy('id')
            ->limit(self::TODO_LIMIT)
            ->get(['id', 'title', 'voting_ends_at'])
            ->map(fn ($proposal) => [
                'kind' => 'vote',
                'title' => self::clip('Vote: '.trim((string) $proposal->title), 120),
                'detail' => 'Voting is open on this proposal.',
                'due_at' => self::iso(Carbon::parse($proposal->voting_ends_at, 'UTC')),
                'ref' => (string) $proposal->id,
            ])->all();
    }

    private function endorseTodo(User $user): array
    {
        $endorsed = Feed::where('userid', $user->id)->where('tag', 'ED')->whereNotNull('mined')->pluck('message')->all();
        $applicants = DB::table('feed as f')
            ->join('civic_wallet as w', 'w.user_id', '=', 'f.userid')
            ->leftJoin('profile as p', 'p.userid', '=', 'f.userid')
            ->where('f.tag', 'GP')->whereNotNull('f.mined')
            ->where('f.userid', '!=', $user->id)
            ->whereNotNull('w.public_addr')
            ->where(fn ($q) => $q->whereNull('p.citizen')->orWhere('p.citizen', '!=', 1))
            ->whereNotExists(fn ($q) => $q->from('feed as ct')->whereColumn('ct.userid', 'f.userid')->where('ct.tag', 'CT')->whereNotNull('ct.mined'))
            // No photo, no endorsement: citizens endorse someone whose photo they have checked.
            ->whereExists(fn ($q) => $q->from('citizen as c')->whereColumn('c.userid', 'f.userid')->whereNotNull('c.avatar_link')->where('c.avatar_link', '!=', ''))
            // Test accounts: "test" anywhere in their name, in any case.
            ->whereNotExists(fn ($q) => $q->from('citizen as tn')->whereColumn('tn.userid', 'f.userid')
                ->where(fn ($name) => $name->whereRaw('LOWER(tn.displayname) LIKE ?', ['%test%'])
                    ->orWhereRaw('LOWER(tn.firstname) LIKE ?', ['%test%'])->orWhereRaw('LOWER(tn.lastname) LIKE ?', ['%test%'])))
            ->whereNotExists(fn ($q) => $q->from('users as tu')->whereColumn('tu.id', 'f.userid')->whereRaw('LOWER(tu.fullname) LIKE ?', ['%test%']))
            // Nor someone whose video was sent back and not recorded again (App\Services\ApplicationRejections).
            ->whereNotExists(fn ($q) => $q->from('application_rejections as r')
                ->join('citizen as cv', 'cv.userid', '=', 'r.applicant_user_id')
                ->whereColumn('r.applicant_user_id', 'f.userid')->where('r.field', 'liveness_link')
                ->where(fn ($empty) => $empty->whereNull('cv.liveness_link')->orWhere('cv.liveness_link', '')))
            ->when($endorsed, fn ($q) => $q->whereNotIn('w.public_addr', $endorsed))
            ->groupBy('f.userid', 'w.public_addr', 'p.endorse_cnt')
            ->orderByRaw('MAX(f.mined) DESC')
            ->limit(self::TODO_LIMIT * 2)
            ->get(['f.userid', 'w.public_addr', 'p.endorse_cnt', DB::raw('MAX(f.mined) AS applied_at')]);
        $applicants = $applicants->reject(fn ($applicant) => $this->isRetired($applicant->public_addr))->take(self::TODO_LIMIT);
        $citizens = Citizen::whereIn('userid', $applicants->pluck('userid'))->get()->keyBy('userid');
        $needed = $this->needed();

        return $applicants->map(fn ($applicant) => [
            'kind' => 'endorse',
            'title' => self::clip('Endorse '.self::name($citizens->get($applicant->userid)), 120),
            'detail' => self::clip('Applied for citizenship. '.(int) $applicant->endorse_cnt." of {$needed} endorsements so far.", 200),
            'due_at' => null,
            'ref' => $applicant->public_addr,
        ])->values()->all();
    }

    /** The account an address acts for, as the tracker's find_user_by_address. */
    private function owner(string $address): ?int
    {
        if (! array_key_exists($address, $this->owners)) {
            $id = CivicWallet::where('public_addr', $address)->value('user_id')
                ?? Citizen::where('public_address', $address)->value('userid')
                ?? HDWallet::where('public_addr', $address)->value('user_id');
            $this->owners[$address] = $id === null ? null : (int) $id;
        }

        return $this->owners[$address];
    }

    private function isRetired(string $address): bool
    {
        return $this->retired[$address] ??= RetiredAddress::isRetired($address);
    }

    private static function name(?Citizen $citizen): string
    {
        $display = trim((string) ($citizen->displayname ?? ''));
        $full = trim(trim((string) ($citizen->firstname ?? '')).' '.trim((string) ($citizen->lastname ?? '')));
        $name = $display !== '' ? $display : $full;

        return $name !== '' ? self::clip($name, 80) : 'A citizen';
    }

    private static function avatar(?Citizen $citizen): ?string
    {
        $link = $citizen->avatar_link ?? null;

        return is_string($link) && str_starts_with($link, 'https://') && strlen($link) <= 500 ? $link : null;
    }

    private static function opened(CivicMoveRequest $request): ?Carbon
    {
        return $request->opened_at ?? $request->created_at;
    }

    private static function windowEnds(CivicMoveRequest $request): ?Carbon
    {
        return self::opened($request)?->copy()->addSeconds(CivicMoveRequest::WINDOW_BLOCKS * CivicMoveRequest::BLOCK_SECONDS);
    }

    private static function expires(CivicMoveRequest $request): ?Carbon
    {
        return self::opened($request)?->copy()->addSeconds(CivicMoveRequest::EXPIRY_BLOCKS * CivicMoveRequest::BLOCK_SECONDS);
    }

    private static function iso(?Carbon $moment): ?string
    {
        return $moment?->copy()->utc()->toIso8601ZuluString();
    }

    private static function clip(string $text, int $length): string
    {
        return mb_strlen($text) > $length ? rtrim(mb_substr($text, 0, $length - 1)).'…' : $text;
    }
}
