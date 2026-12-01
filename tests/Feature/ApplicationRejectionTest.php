<?php

/**
 * /api/rejection: a citizen clears an applicant's picture or video so they
 * upload it again. Only for open applications, never an existing citizen.
 * The app's POST /api/applications/reject shares it (ApplicationSentBackTest).
 */

use App\Mail\ApplicationSentBackMail;
use App\Models\ApplicationRejection;
use App\Models\Citizen;
use App\Models\Feed;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createCitizenTable();
    $this->createFeedTable();
    (require database_path('migrations/2025_01_26_202544_create_forum_posts_table.php'))->up();
    (require database_path('migrations/2026_11_30_000008_create_application_rejections_table.php'))->up();
    Mail::fake();
});

function registryMember(string $email, string $kind): User
{
    $user = User::create(['fullname' => 'Member', 'email' => $email, 'password' => Hash::make('x')]);
    Profile::create(['userid' => $user->id, 'has_application' => $kind === 'applicant' ? 1 : 0, 'citizen' => $kind === 'flagged-citizen' ? 1 : 0]);
    (new Citizen)->forceFill([
        'userid' => $user->id, 'public_address' => 'M'.substr(md5($email), 0, 30), 'firstname' => 'M',
        'avatar_link' => 'https://ipfs.marscoin.org/ipfs/avatar', 'liveness_link' => 'https://ipfs.marscoin.org/ipfs/video',
    ])->save();
    if ($kind === 'applicant') {
        // An open application is mined on the chain.
        Feed::create(['userid' => $user->id, 'address' => 'M'.substr(md5($email), 0, 30), 'tag' => 'GP', 'txid' => hash('sha256', 'gp'.$email), 'mined' => now()]);
    }
    if ($kind === 'citizen') {
        Feed::create(['userid' => $user->id, 'address' => 'M'.substr(md5($email), 0, 30), 'tag' => 'CT', 'txid' => hash('sha256', $email), 'mined' => now()]);
    }

    return $user;
}

function reject($test, User $reporter, $applicantId, string $field = 'avatar_link')
{
    return $test->actingAsVerified($reporter)->postJson('/api/rejection', ['applicantUserId' => $applicantId, 'field' => $field]);
}

test('a citizen clears an applicant\'s picture and the rejection is posted', function () {
    $citizen = registryMember('citizen@example.com', 'citizen');
    $applicant = registryMember('applicant@example.com', 'applicant');

    reject($this, $citizen, $applicant->id)->assertOk();

    expect(Citizen::where('userid', $applicant->id)->value('avatar_link'))->toBeNull();
    expect(Citizen::where('userid', $applicant->id)->value('liveness_link'))->not->toBeNull();
    expect(DB::table('forum_posts')->where('author_id', $citizen->id)->count())->toBe(1);
});

test('the rejection is recorded for the applicant\'s status, and the applicant is emailed', function () {
    $citizen = registryMember('citizen@example.com', 'citizen');
    $applicant = registryMember('applicant@example.com', 'applicant');

    reject($this, $citizen, $applicant->id, 'liveness_link')->assertOk();

    expect(ApplicationRejection::sole()->only(['applicant_user_id', 'field', 'reason', 'reporter_user_id']))->toBe([
        'applicant_user_id' => $applicant->id, 'field' => 'liveness_link', 'reason' => 'Video is missing or incomplete', 'reporter_user_id' => $citizen->id,
    ]);
    expect(DB::table('forum_posts')->value('content'))->toEndWith('has been rejected due to Incomplete Video.');
    Mail::assertSent(ApplicationSentBackMail::class, fn ($mail) => $mail->hasTo('applicant@example.com') && $mail->part === 'video');
});

test('rejecting a part again before a new upload posts and mails nothing new', function () {
    $citizen = registryMember('citizen@example.com', 'citizen');
    $applicant = registryMember('applicant@example.com', 'applicant');

    reject($this, $citizen, $applicant->id)->assertOk();
    reject($this, $citizen, $applicant->id)->assertOk();

    expect(ApplicationRejection::count())->toBe(1);
    expect(DB::table('forum_posts')->count())->toBe(1);
    Mail::assertSentCount(1);
});

test('an existing citizen\'s links cannot be cleared', function (string $kind) {
    $citizen = registryMember('citizen@example.com', 'citizen');
    $other = registryMember('other@example.com', $kind);
    // Even when an old application flag was left behind.
    Profile::where('userid', $other->id)->update(['has_application' => 1]);

    reject($this, $citizen, $other->id)->assertForbidden();
    reject($this, $citizen, $other->id, 'liveness_link')->assertForbidden();

    expect(Citizen::where('userid', $other->id)->first()->only(['avatar_link', 'liveness_link']))
        ->toBe(['avatar_link' => 'https://ipfs.marscoin.org/ipfs/avatar', 'liveness_link' => 'https://ipfs.marscoin.org/ipfs/video']);
    expect(DB::table('forum_posts')->count())->toBe(0);
})->with(['citizen', 'flagged-citizen']);

test('someone who has not applied cannot be rejected', function () {
    $citizen = registryMember('citizen@example.com', 'citizen');
    $member = registryMember('gp@example.com', 'general-public');

    reject($this, $citizen, $member->id)->assertForbidden();
    reject($this, $citizen, 999)->assertForbidden();

    expect(Citizen::where('userid', $member->id)->value('avatar_link'))->not->toBeNull();
});

test('only citizens reject, and not by a malformed id', function () {
    $applicant = registryMember('applicant@example.com', 'applicant');
    $other = registryMember('applicant2@example.com', 'applicant');
    $citizen = registryMember('citizen@example.com', 'citizen');

    reject($this, $other, $applicant->id)->assertForbidden();
    reject($this, $citizen, [$applicant->id])->assertStatus(400);
    reject($this, $citizen, $applicant->id.' OR 1=1')->assertStatus(400);

    expect(Citizen::where('userid', $applicant->id)->value('avatar_link'))->not->toBeNull();
});

test('rejections are rate limited', function () {
    $citizen = registryMember('citizen@example.com', 'citizen');
    $applicant = registryMember('applicant@example.com', 'applicant');

    for ($i = 0; $i < 3; $i++) {
        reject($this, $citizen, $applicant->id)->assertOk();
    }
    reject($this, $citizen, $applicant->id)->assertStatus(429);
});
