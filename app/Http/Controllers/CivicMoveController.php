<?php

namespace App\Http\Controllers;

use App\Models\CivicMove;
use App\Services\CivicMove\CivicMoveService;
use Illuminate\Http\Response;

/**
 * The pages behind the link mailed for a civic identity move. No sign-in:
 * the token in the link is the secret. Opening the link only shows the
 * request; the move happens on the "Confirm move" form post.
 */
class CivicMoveController extends Controller
{
    public function __construct(private CivicMoveService $moves) {}

    public function show(string $token): Response
    {
        $move = $this->moves->findByToken($token);
        if (! $move) {
            return $this->page('invalid', null, null, 404);
        }
        $move->expireIfDue();

        $state = match ($move->status) {
            CivicMove::AWAITING_EMAIL => 'open',
            CivicMove::EXPIRED => 'expired',
            CivicMove::CONFIRMED => 'confirmed_before',
            default => 'cancelled_before',
        };

        return $this->page($state, $move, $token);
    }

    public function confirm(string $token): Response
    {
        $move = $this->moves->findByToken($token);
        if (! $move) {
            return $this->page('invalid', null, null, 404);
        }

        $state = match ($this->moves->confirm($move)) {
            CivicMove::CONFIRMED => 'confirmed',
            'confirmed_before' => 'confirmed_before',
            CivicMove::EXPIRED => 'expired',
            'unavailable' => 'unavailable',
            default => 'cancelled_before',
        };

        return $this->page($state, $move->fresh(), $token);
    }

    public function cancel(string $token): Response
    {
        $move = $this->moves->findByToken($token);
        if (! $move) {
            return $this->page('invalid', null, null, 404);
        }

        $state = match ($this->moves->cancel($move)) {
            CivicMove::CANCELLED => 'cancelled',
            'confirmed_before' => 'confirmed_before',
            default => 'cancelled_before',
        };

        return $this->page($state, $move->fresh(), $token);
    }

    private function page(string $state, ?CivicMove $move, ?string $token, int $status = 200): Response
    {
        return response()
            ->view('civic.move', ['state' => $state, 'move' => $move, 'token' => $token], $status)
            ->header('Cache-Control', 'no-store, private')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
