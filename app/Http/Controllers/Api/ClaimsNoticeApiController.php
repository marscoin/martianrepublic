<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Claims\ClaimsNotice;
use Illuminate\Http\JsonResponse;

/**
 * Public: whether the app should show the "file a claim" notice, and on
 * which wallet addresses. See ClaimsNotice.
 */
class ClaimsNoticeApiController extends Controller
{
    public function __invoke(ClaimsNotice $notice): JsonResponse
    {
        try {
            $answer = $notice->current();
        } catch (\Throwable $error) {
            report($error);
            $answer = ClaimsNotice::OFF;
        }

        return response()->json($answer)->header('Cache-Control', 'public, max-age=60');
    }
}
