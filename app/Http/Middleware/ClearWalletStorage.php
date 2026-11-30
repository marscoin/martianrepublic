<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds a small script to every web page that removes the wallet secrets
 * earlier versions of the site kept in localStorage (the plaintext mnemonic
 * under "key", the decrypted mnemonics, derived password hashes), where they
 * stayed on disk and readable by any script on the origin indefinitely.
 *
 * The unlocked wallet now lives in the tab's sessionStorage
 * (resources/views/partials/wallet-key.blade.php). On pages shown to a
 * signed-out visitor (after logout, or when the session expired) the script
 * clears that as well, and tells the site's other open tabs to lock.
 */
class ClearWalletStorage
{
    private const LEGACY_KEYS = ['key', 'Key', 'wk_enc', '_walletHashedPw', '_walletHashedPwLegacy', '_allMnemonics'];

    private const SESSION_KEYS = ['key', '_allMnemonics'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->isRedirection() || ! $this->isHtml($response)) {
            return $response;
        }
        $content = $response->getContent();
        if (! is_string($content) || ! str_contains($content, '</head>')) {
            return $response;
        }

        $snippet = $this->snippet(! Auth::guard('web')->check());
        $response->setContent(preg_replace('~</head>~', $snippet."\n</head>", $content, 1));

        return $response;
    }

    private function isHtml(Response $response): bool
    {
        $type = (string) $response->headers->get('Content-Type', '');

        return $type === '' || str_contains($type, 'text/html');
    }

    private function snippet(bool $guest): string
    {
        $legacy = json_encode(self::LEGACY_KEYS);
        $script = 'try{'.$legacy.'.forEach(function(k){localStorage.removeItem(k)})}catch(e){}';
        if ($guest) {
            $script .= 'try{'.json_encode(self::SESSION_KEYS).'.forEach(function(k){sessionStorage.removeItem(k)})}catch(e){}';
            // And every other open tab (partials/wallet-key.blade.php listens).
            $script .= 'try{new BroadcastChannel("mr-wallet-key").postMessage({type:"lock"})}catch(e){}';
        }

        return '<script>'.$script.'</script>';
    }
}
