<?php

/**
 * Tier challenges: only citizens, once per citizen and proposal, and every
 * challenge ends (48 hours, or the end of screening), so none can hold a
 * proposal in 'challenged' for good.
 */

use App\Models\Feed;
use App\Models\Profile;
use App\Models\Proposal;
use App\Models\User;
use App\Services\ProposalService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createProposalTables();
    $this->createFeedTable();
    Schema::table('proposals', function ($table) {
        foreach (['screening_ends_at', 'voting_ends_at', 'timelock_ends_at', 'sunset_at', 'enacted_at'] as $column) {
            $table->timestamp($column)->nullable();
        }
        $table->integer('participation')->nullable();
        $table->integer('threshold')->nullable();
        $table->integer('expiration')->nullable();
    });
    Carbon::setTestNow(Carbon::parse('2026-11-30 12:00:00', 'UTC'));
});

afterEach(fn () => Carbon::setTestNow());

function challenger(string $email, bool $citizen = true, array $user = []): User
{
    $account = User::create(['fullname' => 'C', 'email' => $email, 'password' => Hash::make('x')] + $user);
    Profile::create(['userid' => $account->id, 'citizen' => 0]);
    if ($citizen) {
        Feed::create(['userid' => $account->id, 'address' => 'M'.md5($email), 'tag' => 'CT', 'txid' => hash('sha256', $email), 'mined' => now()]);
    }

    return $account;
}

function screeningProposal(User $author, int $screeningHoursLeft = 60): Proposal
{
    return Proposal::create([
        'user_id' => $author->id, 'title' => 'Water rights', 'tier' => 'signal', 'status' => 'screening',
        'mined' => now()->subDay(),
        'screening_ends_at' => now()->addHours($screeningHoursLeft),
        'voting_ends_at' => now()->addHours($screeningHoursLeft)->addDays(7),
    ]);
}

function challenge($test, User $who, Proposal $proposal, string $tier = 'operational')
{
    return $test->actingAsVerified($who)->postJson('/congress/proposal/challenge', [
        'proposalId' => $proposal->id, 'proposedTier' => $tier, 'reason' => 'Spends treasury funds',
    ]);
}

test('only citizens can challenge a tier', function () {
    $proposal = screeningProposal(challenger('author@example.com'));
    $visitor = challenger('gp@example.com', citizen: false);

    challenge($this, $visitor, $proposal)->assertForbidden();

    expect($proposal->refresh()->status)->toBe('screening');
    expect(DB::table('proposal_challenges')->count())->toBe(0);
});

test('an inactive citizen cannot challenge', function () {
    $proposal = screeningProposal(challenger('author@example.com'));

    challenge($this, challenger('gone@example.com', user: ['status' => 'inactive']), $proposal)->assertForbidden();
});

test('the citizenship flag set by the tracker counts', function () {
    $proposal = screeningProposal(challenger('author@example.com'));
    $citizen = challenger('flag@example.com', citizen: false);
    Profile::where('userid', $citizen->id)->update(['citizen' => 1]);

    challenge($this, $citizen, $proposal)->assertOk();
});

test('a citizen challenges once, and the challenge ends after 48 hours', function () {
    $proposal = screeningProposal(challenger('author@example.com'));
    $citizen = challenger('citizen@example.com');

    challenge($this, $citizen, $proposal)->assertOk();
    expect($proposal->refresh()->status)->toBe('challenged');
    $row = DB::table('proposal_challenges')->first();
    expect(Carbon::parse($row->expires_at)->equalTo(now()->addHours(48)))->toBeTrue();

    // Another citizen waits while it is open.
    $second = challenger('second@example.com');
    challenge($this, $second, $proposal)->assertStatus(400);

    Carbon::setTestNow(now()->addHours(48)->addSecond());
    app(ProposalService::class)->syncPhases();
    expect(DB::table('proposal_challenges')->value('status'))->toBe('expired');
    expect($proposal->refresh()->status)->toBe('screening');
    expect($proposal->tier)->toBe('signal');

    // The same citizen does not get a second one; another citizen may.
    challenge($this, $citizen, $proposal)->assertStatus(409);
    challenge($this, $second, $proposal)->assertOk();
});

test('a challenge filed late in screening ends with screening, and voting starts on time', function () {
    $proposal = screeningProposal(challenger('author@example.com'), screeningHoursLeft: 2);

    challenge($this, challenger('citizen@example.com'), $proposal)->assertOk();
    expect(Carbon::parse(DB::table('proposal_challenges')->value('expires_at'))->equalTo(now()->addHours(2)))->toBeTrue();

    Carbon::setTestNow(now()->addHours(2)->addSecond());
    app(ProposalService::class)->syncPhases();

    expect($proposal->refresh()->status)->toBe('voting');
});

test('challenges from before this change no longer hold their proposals', function () {
    $author = challenger('author@example.com');
    // Challenged months ago with the old 48-hour expiry nobody acted on.
    $stuck = Proposal::create(['user_id' => $author->id, 'title' => 'Old', 'tier' => 'signal', 'status' => 'challenged',
        'mined' => now()->subDays(63), 'screening_ends_at' => now()->subDays(60), 'voting_ends_at' => now()->addDays(1)]);
    DB::table('proposal_challenges')->insert(['proposal_id' => $stuck->id, 'challenger_user_id' => 99, 'current_tier' => 'signal',
        'proposed_tier' => 'legislative', 'status' => 'open', 'expires_at' => now()->subDays(58), 'created_at' => now()->subDays(60), 'updated_at' => now()->subDays(60)]);
    // Marked challenged with no challenge row at all.
    $orphan = Proposal::create(['user_id' => $author->id, 'title' => 'Orphan', 'tier' => 'signal', 'status' => 'challenged',
        'screening_ends_at' => now()->addDay(), 'voting_ends_at' => now()->addDays(8)]);

    app(ProposalService::class)->syncPhases();

    expect(DB::table('proposal_challenges')->value('status'))->toBe('expired');
    expect($stuck->refresh()->status)->toBe('voting');
    expect($orphan->refresh()->status)->toBe('screening');
});

test('a majority of challenge votes to reclassify raises the tier', function () {
    $proposal = screeningProposal(challenger('author@example.com'));
    challenge($this, challenger('citizen@example.com'), $proposal, 'legislative')->assertOk();
    $id = DB::table('proposal_challenges')->value('id');
    DB::table('challenge_votes')->insert([
        ['challenge_id' => $id, 'user_id' => 11, 'vote' => 'reclassify'],
        ['challenge_id' => $id, 'user_id' => 12, 'vote' => 'reclassify'],
        ['challenge_id' => $id, 'user_id' => 13, 'vote' => 'keep'],
    ]);
    $screeningEnds = Carbon::parse($proposal->screening_ends_at);

    Carbon::setTestNow(now()->addHours(49));
    app(ProposalService::class)->syncPhases();

    $proposal->refresh();
    expect(DB::table('proposal_challenges')->first())->status->toBe('reclassified')->votes_reclassify->toBe(2)->votes_keep->toBe(1);
    expect($proposal->status)->toBe('screening');
    expect($proposal->tier)->toBe('legislative');
    expect((int) $proposal->threshold)->toBe(66);
    expect(Carbon::parse($proposal->voting_ends_at)->equalTo($screeningEnds->copy()->addDays(30)))->toBeTrue();
});

test('a challenge kept by the votes leaves the tier', function () {
    $proposal = screeningProposal(challenger('author@example.com'));
    challenge($this, challenger('citizen@example.com'), $proposal)->assertOk();
    DB::table('challenge_votes')->insert(['challenge_id' => DB::table('proposal_challenges')->value('id'), 'user_id' => 11, 'vote' => 'keep']);

    Carbon::setTestNow(now()->addHours(49));
    app(ProposalService::class)->syncPhases();

    expect(DB::table('proposal_challenges')->value('status'))->toBe('upheld');
    expect($proposal->refresh()->tier)->toBe('signal');
});

test('the proposer cannot challenge their own proposal', function () {
    $author = challenger('author@example.com');

    challenge($this, $author, screeningProposal($author))->assertStatus(400);
});
