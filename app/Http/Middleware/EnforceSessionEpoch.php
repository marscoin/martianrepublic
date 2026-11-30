<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Ends web sessions that were signed in before the account's session epoch
 * (set when a civic identity move is confirmed or refused). Sessions record
 * when they signed in ('auth_since', see EventServiceProvider). Accounts
 * without an epoch are not affected, so sessions from before this check
 * existed keep working.
 */
class EnforceSessionEpoch
{
    public function handle(Request $request, Closure $next)
    {
        $guard = Auth::guard('web');
        $user = $guard->user();
        $epoch = $user?->session_epoch;

        if ($epoch) {
            $since = $request->session()->get('auth_since');
            if (! is_int($since) || $since <= $epoch->getTimestamp()) {
                $guard->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return $request->expectsJson()
                    ? response()->json(['message' => 'Your session has ended. Please sign in again.'], 401)
                    : redirect('/login');
            }
        }

        return $next($request);
    }
}
