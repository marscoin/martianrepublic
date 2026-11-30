<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CivicWallet;
use App\Services\CivicMove\CivicMoveService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Civic identity move requests from the app. See CivicMoveService.
 */
class CivicMoveApiController extends Controller
{
    public function __construct(private CivicMoveService $moves) {}

    public function store(Request $request): JsonResponse
    {
        if (! config('civic.move_enabled')) {
            return response()->json(['error' => 'Moving a civic identity is not available yet.'], 503)
                ->header('Cache-Control', 'private, no-store');
        }

        [$status, $body] = $this->moves->request($request->user(), $request->all(), $request->ip(), $request->userAgent());

        return response()->json($body, $status)->header('Cache-Control', 'private, no-store');
    }

    /**
     * GET /api/civic/identity: the civic address the signed-in account uses
     * now, so the app can tell whether its key is still the account's.
     */
    public function identity(Request $request): JsonResponse
    {
        $address = CivicWallet::where('user_id', $request->user()->id)->value('public_addr');

        return response()->json(['civic_address' => is_string($address) && $address !== '' ? $address : null])
            ->header('Cache-Control', 'private, no-store');
    }

    public function status(string $ref): JsonResponse
    {
        $answer = $this->moves->status($ref);
        if (! $answer) {
            return response()->json(['error' => 'There is no such move request.'], 404);
        }

        return response()->json($answer)->header('Cache-Control', 'no-store');
    }
}
