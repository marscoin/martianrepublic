<?php

/**
 * Sending back an application from the app (POST /api/applications/reject)
 * and the applicant's view of it (GET /api/application/status). The checks,
 * record, forum notice and email are shared with the website's
 * /api/rejection (ApplicationRejectionTest).
 */

use App\Includes\MarscoinECDSA;
use App\Mail\ApplicationSentBackMail;
use App\Models\ApplicationRejection;
use App\Models\Citizen;
use App\Models\CivicWallet;
use App\Models\Feed;
use App\Models\Profile;
use App\Models\RetiredAddress;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createWalletTables();
    $this->createCitizenTable();
    $this->createFeedTable();
    foreach ([
        '2025_01_26_202544_create_forum_posts_table.php',
        '2026_03_31_000001_create_civic_wallet_migrations_table.php',
        '2026_11_30_000001_create_civic_moves_table.php',
        '2026_11_30_000003_create_retired_addresses_table.php',
        '2026_11_30_000008_create_application_rejections_table.php',
    ] as $file) {
        (require database_path('migrations/'.$file))->up();
    }
    Mail::fake();
    Carbon::setTestNow(Carbon::parse('2026-11-30 12:00:00', 'UTC'));
});

afterEach(fn () => Carbon::setTestNow());

/**
 * A member with a civic address, photo and video: a citizen, an applicant,
 * or a resident who never applied. Email at <address>@martianrepublic.org
 * unless one is given.
 */
function sentBackMember(string $kind, ?string $email = null): array
{
    $key = new MarscoinECDSA;
    $key->generateRandomPrivateKey();
    $address = $key->getAddress();
    $user = User::create(['fullname' => ucfirst($kind), 'email' => $email ?? $address.'@martianrepublic.org', 'password' => Hash::make('x')]);
    Profile::create(['userid' => $user->id, 'has_application' => $kind === 'applicant' ? 1 : 0, 'citizen' => $kind === 'citizen' ? 1 : null]);
    CivicWallet::create(['user_id' => $user->id, 'wallet_type' => 'MARS', 'public_addr' => $address]);
    (new Citizen)->forceFill([
        'userid' => $user->id, 'public_address' => $address, 'firstname' => ucfirst($kind), 'lastname' => 'Example',
        'avatar_link' => 'https://ipfs.marscoin.org/ipfs/QmPhoto'.$user->id, 'liveness_link' => 'https://ipfs.marscoin.org/ipfs/QmVideo'.$user->id,
    ])->save();
    if ($kind === 'applicant') {
        // An open application is mined on the chain.
        (new Feed)->forceFill(['userid' => $user->id, 'address' => $address, 'tag' => 'GP', 'txid' => 'gp'.$user->id, 'mined' => now()])->save();
    }

    return ['user' => $user, 'address' => $address];
}

function sendBack($test, array $reporter, mixed $applicant, mixed $reason = 'photo')
{
    return $test->actingAs($reporter['user'], 'sanctum')->postJson('/api/applications/reject', ['applicant' => $applicant, 'reason' => $reason]);
}

function sentBackStatus($test, array $member)
{
    return $test->actingAs($member['user'], 'sanctum')->getJson('/api/application/status');
}

// ============================================================
// POST /api/applications/reject
// ============================================================

test('sending back needs a sign-in', function () {
    $applicant = sentBackMember('applicant');

    $this->postJson('/api/applications/reject', ['applicant' => $applicant['address'], 'reason' => 'photo'])->assertStatus(401);
    expect(ApplicationRejection::count())->toBe(0);
});

test('a citizen sends back an applicant\'s photo: cleared, recorded, posted, and the applicant is emailed', function () {
    $citizen = sentBackMember('citizen');
    $applicant = sentBackMember('applicant', 'ada@example.com');

    $response = sendBack($this, $citizen, $applicant['address'])->assertOk()->assertExactJson(['status' => 'sent_back', 'part' => 'photo']);

    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    $row = Citizen::where('userid', $applicant['user']->id)->first();
    expect($row->avatar_link)->toBeNull();
    expect($row->liveness_link)->not->toBeNull();
    expect(ApplicationRejection::sole()->only(['applicant_user_id', 'field', 'reason', 'reporter_user_id']))->toBe([
        'applicant_user_id' => $applicant['user']->id, 'field' => 'avatar_link',
        'reason' => 'Photo is missing or not a real person', 'reporter_user_id' => $citizen['user']->id,
    ]);
    $post = DB::table('forum_posts')->sole();
    expect($post->thread_id)->toBe(27);
    expect($post->author_id)->toBe($citizen['user']->id);
    expect($post->content)->toBe("The application of {$applicant['address']} has been rejected due to Missing Personal Image.");
    Mail::assertSent(ApplicationSentBackMail::class, fn ($mail) => $mail->hasTo('ada@example.com') && $mail->part === 'photo'
        && str_contains($mail->render(), 'Photo is missing or not a real person') && str_contains($mail->render(), 'sent it back'));
    Mail::assertSentCount(1);
});

test('a citizen sends back an applicant\'s video', function () {
    $citizen = sentBackMember('citizen');
    $applicant = sentBackMember('applicant', 'ada@example.com');

    sendBack($this, $citizen, $applicant['address'], 'video')->assertOk()->assertExactJson(['status' => 'sent_back', 'part' => 'video']);

    $row = Citizen::where('userid', $applicant['user']->id)->first();
    expect($row->liveness_link)->toBeNull();
    expect($row->avatar_link)->not->toBeNull();
    expect(ApplicationRejection::sole()->reason)->toBe('Video is missing or incomplete');
    Mail::assertSent(ApplicationSentBackMail::class, fn ($mail) => $mail->part === 'video' && str_contains($mail->render(), 'record your video again'));
});

test('an applicant without a real mailbox is not emailed', function () {
    $citizen = sentBackMember('citizen');
    $applicant = sentBackMember('applicant');  // <address>@martianrepublic.org

    sendBack($this, $citizen, $applicant['address'])->assertOk();

    expect(ApplicationRejection::count())->toBe(1);
    Mail::assertNothingSent();
});

test('a part already sent back and not uploaded again is not sent back twice', function () {
    $citizen = sentBackMember('citizen');
    $other = sentBackMember('citizen');
    $applicant = sentBackMember('applicant', 'ada@example.com');

    sendBack($this, $citizen, $applicant['address'])->assertOk();
    sendBack($this, $other, $applicant['address'])->assertOk()->assertExactJson(['status' => 'already_sent_back', 'part' => 'photo']);

    expect(ApplicationRejection::count())->toBe(1);
    expect(DB::table('forum_posts')->count())->toBe(1);
    Mail::assertSentCount(1);

    // A new photo can be sent back again.
    Citizen::where('userid', $applicant['user']->id)->update(['avatar_link' => 'https://ipfs.marscoin.org/ipfs/QmNew']);
    sendBack($this, $other, $applicant['address'])->assertOk()->assertJsonPath('status', 'sent_back');
    expect(ApplicationRejection::count())->toBe(2);
});

test('only an active citizen sends back an application', function (string $kind) {
    $reporter = sentBackMember($kind);
    $applicant = sentBackMember('applicant');

    sendBack($this, $reporter, $applicant['address'])->assertForbidden()->assertJsonPath('error', 'Only citizens can send back an application.');

    expect(Citizen::where('userid', $applicant['user']->id)->value('avatar_link'))->not->toBeNull();
    expect(ApplicationRejection::count())->toBe(0);
})->with(['applicant', 'resident']);

test('an inactive citizen cannot send back an application', function () {
    $citizen = sentBackMember('citizen');
    User::where('id', $citizen['user']->id)->update(['status' => 'inactive']);
    $applicant = sentBackMember('applicant');

    sendBack($this, ['user' => User::find($citizen['user']->id)], $applicant['address'])->assertForbidden();
    expect(ApplicationRejection::count())->toBe(0);
});

test('a citizen cannot send back their own application', function () {
    $citizen = sentBackMember('citizen');
    Profile::where('userid', $citizen['user']->id)->update(['has_application' => 1]);

    sendBack($this, $citizen, $citizen['address'])->assertForbidden()->assertJsonPath('error', 'You cannot send back your own application.');
    expect(Citizen::where('userid', $citizen['user']->id)->value('avatar_link'))->not->toBeNull();
});

test('a citizen, a resident who never applied, and an unknown or retired address cannot be sent back', function () {
    $citizen = sentBackMember('citizen');
    $other = sentBackMember('citizen');
    Profile::where('userid', $other['user']->id)->update(['has_application' => 1]);  // an old flag left behind
    $mined = sentBackMember('applicant');
    Profile::where('userid', $mined['user']->id)->update(['citizen' => null]);
    (new Feed)->forceFill(['userid' => $mined['user']->id, 'address' => $mined['address'], 'tag' => 'CT', 'txid' => 'ct-mined', 'mined' => now()])->save();
    $resident = sentBackMember('resident');
    $retired = sentBackMember('applicant');
    RetiredAddress::create(['address' => $retired['address'], 'reason' => 'key stolen', 'retired_at' => now()]);
    $key = new MarscoinECDSA;
    $key->generateRandomPrivateKey();

    foreach ([$other['address'], $mined['address'], $resident['address'], $retired['address'], $key->getAddress()] as $address) {
        Cache::flush();  // past the rate limit
        sendBack($this, $citizen, $address)->assertForbidden()->assertJsonPath('error', 'Only an open application can be sent back.');
    }

    expect(Citizen::whereNull('avatar_link')->count())->toBe(0);
    expect(ApplicationRejection::count())->toBe(0);
    expect(DB::table('forum_posts')->count())->toBe(0);
});

test('a reason other than photo or video, or something that is not an address, is refused', function () {
    $citizen = sentBackMember('citizen');
    $applicant = sentBackMember('applicant');

    foreach ([
        [$applicant['address'], 'avatar_link'], [$applicant['address'], 'duplicate'], [$applicant['address'], ['photo']],
        [$applicant['user']->id, 'photo'], [[$applicant['address']], 'photo'], ['M'.str_repeat('x', 33), 'photo'],
    ] as [$who, $reason]) {
        Cache::flush();  // past the rate limit
        sendBack($this, $citizen, $who, $reason)->assertStatus(422);
    }

    expect(ApplicationRejection::count())->toBe(0);
});

test('the app and the website share one rate limit', function () {
    $citizen = sentBackMember('citizen');
    $applicants = [sentBackMember('applicant'), sentBackMember('applicant'), sentBackMember('applicant'), sentBackMember('applicant')];

    sendBack($this, $citizen, $applicants[0]['address'])->assertOk();
    $this->actingAsVerified($citizen['user'])->postJson('/api/rejection', ['applicantUserId' => $applicants[1]['user']->id, 'field' => 'avatar_link'])->assertOk();
    sendBack($this, $citizen, $applicants[2]['address'])->assertOk();
    sendBack($this, $citizen, $applicants[3]['address'])->assertStatus(429);

    expect(ApplicationRejection::count())->toBe(3);
});

// ============================================================
// GET /api/application/status
// ============================================================

test('the status needs a sign-in', function () {
    $this->getJson('/api/application/status')->assertStatus(401);
});

test('an application never sent back has no status to show', function () {
    $applicant = sentBackMember('applicant');

    $response = sentBackStatus($this, $applicant)->assertOk()->assertExactJson(['sent_back' => null]);
    expect($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});

test('the applicant sees that their photo was sent back, and why, until they upload a new one', function () {
    $citizen = sentBackMember('citizen');
    $applicant = sentBackMember('applicant');
    sendBack($this, $citizen, $applicant['address'])->assertOk();

    sentBackStatus($this, $applicant)->assertOk()->assertExactJson(['sent_back' => [
        'field' => 'photo', 'reason' => 'Photo is missing or not a real person', 'at' => '2026-11-30T12:00:00Z',
    ]]);

    Citizen::where('userid', $applicant['user']->id)->update(['avatar_link' => 'https://ipfs.marscoin.org/ipfs/QmNew']);
    sentBackStatus($this, $applicant)->assertOk()->assertExactJson(['sent_back' => null]);
});

test('the newest part still not uploaded again is shown', function () {
    $citizen = sentBackMember('citizen');
    $applicant = sentBackMember('applicant');
    sendBack($this, $citizen, $applicant['address'], 'video')->assertOk();
    Carbon::setTestNow(Carbon::parse('2026-11-30 13:00:00', 'UTC'));
    sendBack($this, $citizen, $applicant['address'], 'photo')->assertOk();

    sentBackStatus($this, $applicant)->assertJsonPath('sent_back.field', 'photo');

    // A new photo answers the newest; the video is still waiting.
    Citizen::where('userid', $applicant['user']->id)->update(['avatar_link' => 'https://ipfs.marscoin.org/ipfs/QmNew']);
    sentBackStatus($this, $applicant)->assertExactJson(['sent_back' => [
        'field' => 'video', 'reason' => 'Video is missing or incomplete', 'at' => '2026-11-30T12:00:00Z',
    ]]);
});

test('each applicant sees only their own application\'s status', function () {
    $citizen = sentBackMember('citizen');
    $applicant = sentBackMember('applicant');
    $other = sentBackMember('applicant');
    sendBack($this, $citizen, $applicant['address'])->assertOk();

    sentBackStatus($this, $other)->assertExactJson(['sent_back' => null]);
    sentBackStatus($this, $citizen)->assertExactJson(['sent_back' => null]);
});

test('someone who has become a citizen has nothing to fix', function () {
    $citizen = sentBackMember('citizen');
    $applicant = sentBackMember('applicant');
    sendBack($this, $citizen, $applicant['address'])->assertOk();
    Profile::where('userid', $applicant['user']->id)->update(['citizen' => 1]);

    sentBackStatus($this, $applicant)->assertExactJson(['sent_back' => null]);
});

test('the status is rate limited per account', function () {
    $applicant = sentBackMember('applicant');
    for ($i = 0; $i < 30; $i++) {
        sentBackStatus($this, $applicant)->assertOk();
    }
    sentBackStatus($this, $applicant)->assertStatus(429);
});

test('saved details without an application on the chain are a draft and cannot be sent back', function () {
    $citizen = sentBackMember('citizen');
    $draft = sentBackMember('resident');
    Profile::where('userid', $draft['user']->id)->update(['has_application' => 1]);

    sendBack($this, $citizen, $draft['address'])->assertForbidden()->assertJsonPath('error', 'Only an open application can be sent back.');
    expect(Citizen::where('userid', $draft['user']->id)->value('avatar_link'))->not->toBeNull();
    expect(ApplicationRejection::count())->toBe(0);
});

test('an application mined on the chain can be sent back even when the profile flag is missing', function () {
    $citizen = sentBackMember('citizen');
    $applicant = sentBackMember('resident');  // has_application = 0, as on older accounts
    (new Feed)->forceFill(['userid' => $applicant['user']->id, 'address' => $applicant['address'], 'tag' => 'GP', 'txid' => 'gp'.$applicant['user']->id, 'mined' => now()])->save();

    sendBack($this, $citizen, $applicant['address'])->assertOk();
    expect(Citizen::where('userid', $applicant['user']->id)->value('avatar_link'))->toBeNull();
});

test('the public citizen lookup finds an account whose citizen record carries another address', function () {
    $applicant = sentBackMember('applicant');
    Citizen::where('userid', $applicant['user']->id)->update(['public_address' => 'MOlderApplicationAddress']);

    $this->getJson('/api/citizen/'.$applicant['address'])->assertOk()
        ->assertJsonPath('citizen.avatar_link', 'https://ipfs.marscoin.org/ipfs/QmPhoto'.$applicant['user']->id);
});
