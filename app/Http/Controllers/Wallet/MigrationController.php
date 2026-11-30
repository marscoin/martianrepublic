<?php

namespace App\Http\Controllers\Wallet;

use App\Http\Controllers\Controller;
use App\Models\Citizen;
use App\Models\CivicWallet;
use App\Models\Profile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MigrationController extends Controller
{
    /**
     * The civic identity page. Moving now happens in the app, confirmed by
     * email; the page shows the current address and the history.
     */
    public function show()
    {
        if (! Auth::check()) {
            return redirect('/login');
        }

        $uid = Auth::user()->id;
        $profile = Profile::where('userid', $uid)->first();

        if (! $profile) {
            return redirect('/twofa');
        }
        if ($profile->openchallenge == 1 || is_null($profile->openchallenge)) {
            return redirect('/twofachallenge');
        }

        $civic = CivicWallet::where('user_id', $uid)->first();
        $citizen = Citizen::where('userid', $uid)->first();

        $migrations = DB::table('civic_wallet_migrations')
            ->where('user_id', $uid)
            ->orderBy('created_at', 'desc')
            ->get();

        return view('wallet.migrate', [
            'civic_wallet' => $civic,
            'citizen' => $citizen,
            'migrations' => $migrations,
        ]);
    }

    /**
     * Retired. A civic identity moves only through the app's "Move to a new
     * wallet", confirmed from a link mailed to the account (CivicMoveService).
     * A website session alone, which the old key can open, must not move it.
     */
    public function initiate(Request $request)
    {
        return $this->retired();
    }

    /**
     * Retired, see initiate().
     */
    public function confirm(Request $request)
    {
        return $this->retired();
    }

    private function retired()
    {
        if (! Auth::check()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        Log::warning('Refused a website civic wallet migration for user '.Auth::id());

        $message = 'Moving your civic identity is no longer possible on the website. Open the Martian Republic app and use "Move to a new wallet"; the move is confirmed from a link we email to you.';

        return response()->json(['error' => $message, 'message' => $message], 403);
    }

    /**
     * Get migration history for the current user.
     */
    public function history()
    {
        if (! Auth::check()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $migrations = DB::table('civic_wallet_migrations')
            ->where('user_id', Auth::id())
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json($migrations);
    }
}
