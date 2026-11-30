<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CivicWallet;
use App\Services\CivicMove\CivicMoveService;
use App\Services\CivicMove\MoveRequests;
use App\Services\CivicPinningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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

    /**
     * POST /api/civic/move/pin (no sign-in): pins a move request so the
     * person moving can publish it as MV_<cid>. A victim whose old address is
     * retired cannot sign in, so nothing here depends on a session. Only a
     * well-formed request signed by both addresses, whose old address is
     * a known civic address, is pinned, byte for byte as sent.
     */
    public function pin(Request $request): JsonResponse
    {
        $payload = $request->input('payload');
        if (! is_string($payload) || strlen($payload) > 4096) {
            return response()->json(['error' => 'The move request is missing or too large.'], 422);
        }
        $decoded = json_decode($payload, true);
        $data = is_array($decoded) && isset($decoded['data']) && is_array($decoded['data']) ? $decoded['data'] : $decoded;
        if (! is_array($data) || ($data['type'] ?? null) !== 'civic-move' || ($data['version'] ?? null) !== 1
            || ! CivicMoveService::isMarscoinAddress($data['old'] ?? null) || ! CivicMoveService::isMarscoinAddress($data['new'] ?? null)
            || $data['old'] === $data['new'] || ! is_int($data['t'] ?? null) || $data['t'] <= 0
            || (isset($data['note']) && (! is_string($data['note']) || mb_strlen($data['note']) > 200))) {
            return response()->json(['error' => 'This is not a valid move request.'], 422);
        }
        $message = CivicMoveService::message($data['old'], $data['new'], $data['t']);
        if (! CivicMoveService::signedBy($data['old'], $data['sig_old'] ?? null, $message)
            || ! CivicMoveService::signedBy($data['new'], $data['sig_new'] ?? null, $message)) {
            return response()->json(['error' => 'The signatures do not match the move request.'], 422);
        }
        $known = CivicWallet::where('public_addr', $data['old'])->exists()
            || DB::table('civic_wallet_migrations')->where('old_address', $data['old'])->where('new_address', $data['new'])->where('status', 'confirmed')->exists();
        if (! $known) {
            return response()->json(['error' => 'The old address is not a civic identity.'], 422);
        }

        $directory = storage_path('app/private/civic-uploads');
        $path = null;
        try {
            if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
                throw new \RuntimeException('Upload storage is unavailable.');
            }
            $path = $directory.'/'.Str::uuid();
            if (file_put_contents($path, $payload, LOCK_EX) !== strlen($payload)) {
                throw new \RuntimeException('The request could not be saved.');
            }
            chmod($path, 0600);
            $cid = app(CivicPinningService::class)->pin($path, 'civic-move.json');

            return response()->json(['Hash' => $cid])->header('Cache-Control', 'no-store');
        } catch (\Throwable $error) {
            report($error);

            return response()->json(['error' => 'The move request could not be pinned. Try again.'], 503);
        } finally {
            if ($path !== null && is_file($path)) {
                unlink($path);
            }
        }
    }
}
