<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CivicMove\MoveRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Citizen-approved civic identity moves, for the app (MarsWallet
 * docs/CIVIC_MOVE_SPEC.md). Read only: the requests, approvals and
 * objections are chain records the tracker writes.
 */
class CivicMoveRequestApiController extends Controller
{
    public function __construct(private MoveRequests $moves) {}

    /**
     * GET /api/civic/move-requests (signed in): the open requests the
     * citizen may approve or object to, newest first, with their own vote.
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json($this->moves->forCitizen($request->user()))
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * GET /api/civic/move-requests/{txid} (public): one request, in any
     * state. Everything in it is public on the chain and IPFS.
     */
    public function show(string $txid): JsonResponse
    {
        $answer = preg_match('/^[0-9a-f]{64}$/', $txid) ? $this->moves->one($txid) : null;
        if ($answer === null) {
            return response()->json(['error' => 'There is no such move request.'], 404)->header('Cache-Control', 'no-store');
        }

        return response()->json($answer)->header('Cache-Control', 'no-store');
    }

    /**
     * GET /api/civic/todo (signed in): the citizen's top actions, most
     * urgent first.
     */
    public function todo(Request $request): JsonResponse
    {
        return response()->json($this->moves->todo($request->user()))
            ->header('Cache-Control', 'private, no-store');
    }
}
