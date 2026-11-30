<?php

namespace App\Services;

use App\Mail\ApplicationSentBackMail;
use App\Models\ApplicationRejection;
use App\Models\Citizen;
use App\Models\CivicWallet;
use App\Models\Feed;
use App\Models\Post;
use App\Models\Profile;
use App\Models\RetiredAddress;
use App\Models\User;
use App\Services\CivicMove\CivicMoveService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * A citizen sends back an open application whose photo (avatar_link) or
 * video (liveness_link) is unusable: that part is cleared so the applicant
 * uploads it again, the reason is recorded for the applicant's status, a
 * public notice goes to the forum, and the applicant is emailed when their
 * account has a real mailbox. Only for open applications: never an existing
 * citizen, never one's own. Used by the website (POST /api/rejection) and the
 * app (POST /api/applications/reject). See docs/APPLICATION_SENT_BACK.md.
 */
class ApplicationRejections
{
    /** What happened, for the controllers to answer. */
    public const SENT_BACK = 'sent_back';

    public const ALREADY_SENT_BACK = 'already_sent_back';

    public const NOT_A_CITIZEN = 'not_a_citizen';

    public const OWN_APPLICATION = 'own_application';

    public const NOT_OPEN = 'not_open';

    /** The parts that can be sent back, by citizen column, as the app names them. */
    public const PARTS = ['avatar_link' => 'photo', 'liveness_link' => 'video'];

    /** The reason the applicant is shown. */
    public const REASONS = [
        'avatar_link' => 'Photo is missing or not a real person',
        'liveness_link' => 'Video is missing or incomplete',
    ];

    /** The forum notice's wording, unchanged from the website's. */
    private const FORUM_REASONS = [
        'avatar_link' => 'Missing Personal Image',
        'liveness_link' => 'Incomplete Video',
    ];

    public const FORUM_THREAD = 27;

    /**
     * Sends back the applicant's photo or video. $field is a key of PARTS;
     * the caller checks it. Returns one of the outcome constants.
     */
    public function reject(User $reporter, int $applicantUserId, string $field): string
    {
        if (! isset(self::PARTS[$field])) {
            throw new \InvalidArgumentException('Unknown application part.');
        }
        if ($reporter->status === 'inactive' || ! self::isCitizen((int) $reporter->id)) {
            return self::NOT_A_CITIZEN;
        }
        if ($applicantUserId === (int) $reporter->id) {
            Log::warning('Application rejection refused: own application', ['reporter' => $reporter->id, 'field' => $field]);

            return self::OWN_APPLICATION;
        }
        // Only an open application: someone who applied and is not (yet) a citizen.
        $profile = Profile::where('userid', $applicantUserId)->first();
        $applicant = Citizen::where('userid', $applicantUserId)->first();
        // Applied: the profile says so, or the application is mined on the chain
        // (the same rule Home's endorse to-do uses to list someone).
        $applied = ($profile && (int) $profile->has_application === 1)
            || Feed::where('userid', $applicantUserId)->where('tag', 'GP')->whereNotNull('mined')->exists();
        if (! $applied || ! $applicant || self::isCitizen($applicantUserId)) {
            Log::warning('Application rejection refused: not an open application', ['reporter' => $reporter->id, 'target' => $applicantUserId, 'field' => $field]);

            return self::NOT_OPEN;
        }

        $recorded = DB::transaction(function () use ($reporter, $applicantUserId, $field) {
            $current = Citizen::where('userid', $applicantUserId)->lockForUpdate()->value($field);
            // Sent back already and not uploaded again since: nothing new to tell anyone.
            if (self::blank($current) && ApplicationRejection::where('applicant_user_id', $applicantUserId)->where('field', $field)->exists()) {
                return false;
            }
            Citizen::where('userid', $applicantUserId)->update([$field => null]);
            ApplicationRejection::create([
                'applicant_user_id' => $applicantUserId,
                'field' => $field,
                'reason' => self::REASONS[$field],
                'reporter_user_id' => (int) $reporter->id,
                'created_at' => now(),
            ]);

            return true;
        });
        if (! $recorded) {
            return self::ALREADY_SENT_BACK;
        }

        Log::warning('Application rejected', ['reporter' => $reporter->id, 'applicant' => $applicantUserId, 'field' => $field]);
        $this->postNotice($reporter, $applicant, $field);
        $this->tellApplicant($applicantUserId, $field);

        return self::SENT_BACK;
    }

    /**
     * The account whose open application a civic address names, or null. A
     * retired address no longer stands for anyone.
     */
    public function applicantForAddress(string $address): ?int
    {
        if (RetiredAddress::isRetired($address)) {
            return null;
        }
        $id = CivicWallet::where('public_addr', $address)->value('user_id')
            ?? Citizen::where('public_address', $address)->value('userid');

        return $id === null ? null : (int) $id;
    }

    /**
     * The newest time the user's application was sent back that they have
     * not answered yet: {field: photo|video, reason, at}, or null. Uploading
     * that part again answers it.
     */
    public function status(User $user): ?array
    {
        $citizen = Citizen::where('userid', $user->id)->first();
        if (! $citizen || self::isCitizen((int) $user->id)) {
            return null;
        }
        $open = ApplicationRejection::where('applicant_user_id', $user->id)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(20)->get()
            ->first(fn (ApplicationRejection $rejection) => isset(self::PARTS[$rejection->field]) && self::blank($citizen->{$rejection->field}));

        return $open ? [
            'field' => self::PARTS[$open->field],
            'reason' => $open->reason,
            'at' => $open->created_at?->copy()->utc()->toIso8601ZuluString(),
        ] : null;
    }

    /**
     * A citizen as the chain tracker counts them: a mined citizenship
     * record, or the profile flag the tracker sets.
     */
    public static function isCitizen(int $userId): bool
    {
        return Feed::where('userid', $userId)->where('tag', 'CT')->whereNotNull('mined')->exists()
            || (int) Profile::where('userid', $userId)->value('citizen') === 1;
    }

    private function postNotice(User $reporter, Citizen $applicant, string $field): void
    {
        $citizen = Citizen::where('userid', $reporter->id)->first();
        $address = $applicant->public_address ?: 'Unknown';
        Post::create([
            'thread_id' => self::FORUM_THREAD,
            'author_id' => $reporter->id,
            'content' => "The application of {$address} has been rejected due to ".self::FORUM_REASONS[$field].'.',
            'authorName' => $citizen ? ($citizen->firstname.' '.$citizen->lastname) : $reporter->fullname,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function tellApplicant(int $applicantUserId, string $field): void
    {
        $user = User::find($applicantUserId);
        $email = $user ? CivicMoveService::usableEmail($user) : null;
        if (! $email) {
            return;
        }
        try {
            Mail::to($email)->send(new ApplicationSentBackMail(self::PARTS[$field], self::REASONS[$field]));
        } catch (\Throwable $error) {
            report($error);
        }
    }

    private static function blank(mixed $value): bool
    {
        return ! is_string($value) || trim($value) === '';
    }
}
