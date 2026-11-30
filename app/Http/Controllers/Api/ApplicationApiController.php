<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ApplicationRejections;
use App\Services\CivicMove\CivicMoveService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sending back an application from the app, and the applicant's view of it.
 * The checks, record, forum notice and email are the website's, in
 * App\Services\ApplicationRejections. See docs/APPLICATION_SENT_BACK.md.
 */
class ApplicationApiController extends Controller
{
    private const PARTS = ['photo' => 'avatar_link', 'video' => 'liveness_link'];

    public function __construct(private ApplicationRejections $rejections) {}

    /**
     * POST /api/applications/reject (signed in, citizens only):
     * {applicant: <civic address>, reason: photo|video}.
     */
    public function reject(Request $request): JsonResponse
    {
        $address = $request->input('applicant');
        $reason = $request->input('reason');
        if (! is_string($reason) || ! isset(self::PARTS[$reason])) {
            return $this->answer(['error' => 'Say which part to send back: photo or video.'], 422);
        }
        if (! CivicMoveService::isMarscoinAddress($address)) {
            return $this->answer(['error' => 'This is not a civic address.'], 422);
        }

        $applicantUserId = $this->rejections->applicantForAddress($address);
        $outcome = $applicantUserId === null
            ? ApplicationRejections::NOT_OPEN
            : $this->rejections->reject($request->user(), $applicantUserId, self::PARTS[$reason]);

        return match ($outcome) {
            ApplicationRejections::NOT_A_CITIZEN => $this->answer(['error' => 'Only citizens can send back an application.'], 403),
            ApplicationRejections::OWN_APPLICATION => $this->answer(['error' => 'You cannot send back your own application.'], 403),
            ApplicationRejections::NOT_OPEN => $this->answer(['error' => 'Only an open application can be sent back.'], 403),
            default => $this->answer(['status' => $outcome, 'part' => $reason]),
        };
    }

    /**
     * GET /api/application/status (signed in): the newest time the user's own
     * application was sent back that they have not answered by uploading
     * that part again, or null.
     */
    public function status(Request $request): JsonResponse
    {
        return $this->answer(['sent_back' => $this->rejections->status($request->user())]);
    }

    private function answer(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'private, no-store');
    }
}
