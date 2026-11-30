<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('X-XSS-Protection', '1; mode=block');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(self), microphone=(self), geolocation=()');
        $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload');

        // Content-Security-Policy
        //
        // 'unsafe-inline' stays in script-src: the pages use inline <script>
        // blocks and onclick= handlers throughout, so an injected script or
        // handler would still run. 'unsafe-eval' stays for Alpine/Livewire.
        // What the policy does limit is where pages load code from and where
        // they can send data: fetch/XHR/WebSocket only to the hosts below
        // (the only WebSocket is the ballot shuffle on this host), forms
        // only to this site, no plugins, no <base> rewriting, no framing.
        $websockets = 'wss://martianrepublic.org';
        if (app()->environment('local')) {
            $websockets .= ' wss://127.0.0.1:3678';
        }
        $csp = implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'unsafe-inline' 'unsafe-eval' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://unpkg.com https://browser.sentry-cdn.com",
            "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdn.jsdelivr.net https://cdnjs.cloudflare.com",
            "font-src 'self' https://fonts.gstatic.com https://cdn.jsdelivr.net https://cdnjs.cloudflare.com data:",
            "img-src 'self' data: blob: https://ipfs.marscoin.org https://*.tile.openstreetmap.org https://trek.nasa.gov https://upload.wikimedia.org",
            "media-src 'self' blob: https://ipfs.marscoin.org",
            "connect-src 'self' https://ipfs.marscoin.org https://explore1.marscoin.org https://explore.marscoin.org https://pebas.marscoin.org https://price.marscoin.org https://trek.nasa.gov https://upload.wikimedia.org https://*.ingest.us.sentry.io {$websockets}",
            "object-src 'none'",
            "frame-ancestors 'self'",
            "base-uri 'self'",
            "form-action 'self'",
        ]);
        $response->headers->set('Content-Security-Policy', $csp);

        return $response;
    }
}
