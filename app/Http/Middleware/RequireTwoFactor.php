<?php

namespace App\Http\Middleware;

use App\Services\TwoFactorSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Signed-in web requests must come from a session that passed the second
 * sign-in step (see TwoFactorSession). Put after 'auth'. The 2FA pages
 * themselves and logout stay outside it.
 */
class RequireTwoFactor
{
    public function handle(Request $request, Closure $next)
    {
        if (! Auth::check() || TwoFactorSession::passed()) {
            return $next($request);
        }

        $url = TwoFactorSession::challengeUrl();
        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['error' => 'Enter your two-factor code first.', 'redirect' => $url], 403);
        }

        return redirect()->guest($url);
    }
}
