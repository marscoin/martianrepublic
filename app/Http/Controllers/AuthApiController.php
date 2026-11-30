<?php

namespace App\Http\Controllers;

use App\Includes\MarscoinECDSA;
use App\Models\Citizen;
use App\Models\CivicMove;
use App\Models\CivicMoveRequest;
use App\Models\CivicWallet;
use App\Models\MSession;
use App\Models\Profile;
use App\Models\RetiredAddress;
use App\Models\User;
use App\Services\NewAccountLimit;
use App\Services\TwoFactorSession;
use App\Services\WalletKeyProof;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AuthApiController extends Controller
{
    public function marsAuth(Request $request)
    {
        // Native wallet app only — no browser calls this, so no CORS header.
        if (! $request->isMethod('post')) {
            return $this->fastcode(400, 'bad request');
        }

        $challenge = (string) $request->query('c');
        $session_string = (string) $request->query('sid');
        $timestampHex = (string) $request->query('t');
        $timestamp = hexdec($timestampHex);
        $msg = $request->input('msg');
        $sig = $request->input('sig');
        $address = $request->input('addr');

        if ($timestamp < (time() - 600)) {
            return $this->fastcode(408, 'request timed out');
        }
        // Nor from the future: a code is stamped when the page shows it.
        if ($timestamp > (time() + 60)) {
            return $this->fastcode(400, 'bad request');
        }

        // The wallet must sign exactly this canonical, domain-bound message,
        // built from the request's own query values (t is the hex string as
        // produced by dechex(time())). Without this binding marsAuth would
        // accept any signature an address ever produced — including sample
        // signatures published in the repo, or any a citizen posted publicly —
        // and let it be replayed to log in as that citizen.
        $expected = "Martian Republic login\n"
            ."domain: martianrepublic.org\n"
            ."sid: {$session_string}\n"
            ."challenge: {$challenge}\n"
            ."issued: {$timestampHex}";

        if (! is_string($msg) || ! hash_equals($expected, $msg)) {
            return $this->fastcode(406, "couldn't verify message");
        }

        $session = MSession::where('sid', $session_string)->first();

        // A code expires a few minutes after the page showed it, and is
        // signed once: a signed code is not signed again by anyone else.
        if ($session && $session->acceptsSignature() && in_array($challenge, explode(',', (string) $session->v), true)) {
            try {
                $valid = is_string($address) && is_string($sig)
                    && (new MarscoinECDSA)->checkSignatureForMessage($address, $sig, $msg);
            } catch (\Throwable) {
                $valid = false;
            }
            if ($valid) {
                // Single-use: consume the challenge so a captured request
                // cannot be replayed within the freshness window.
                $remaining = array_values(array_filter(
                    explode(',', (string) $session->v),
                    fn ($c) => $c !== $challenge
                ));
                $signed = MSession::where('sid', $session->sid)->whereNull('s')->update([
                    's' => $address,
                    'signed_at' => now(),
                    'v' => implode(',', $remaining),
                ]);
                if ($signed !== 1) {
                    return $this->fastcode(409, 'already signed');
                }

                return $this->fastcode(200, 'successfully authenticated');
            } else {
                return $this->fastcode(406, "couldn't verify message");
            }
        } else {
            return $this->fastcode(404, 'no challenge found');
        }
    }

    /**
     * For the app, before it signs a QR code: which kind of browser asked
     * for the code, when, and until when. See docs/QR_LOGIN.md.
     */
    public function qrLoginInfo(Request $request)
    {
        $sid = $request->query('sid');
        $info = is_string($sid) && preg_match('/^\d{1,12}_[0-9a-f]{20}$/', $sid) ? MSession::infoFor($sid) : null;

        return $info
            ? response()->json($info)
            : response()->json(['error' => 'No such sign-in code.'], 404);
    }

    /**
     * Polled by the login page: has the app signed this browser's code?
     * Only the browser session that asked for the code learns the answer.
     */
    public function checkAuth(Request $request)
    {
        $query = $request->query('sid');
        $session = MSession::boundToThisBrowser(is_string($query) && $query !== '' ? $query : null);

        return response()->json([
            'sid' => $session ? $session->sid : '',
            'authenticated' => $session !== null && $session->readyForBrowser(),
        ]);
    }

    /**
     * Last step of the QR sign-in, in the browser that showed the code. The
     * code is bound to this browser session, used once, and only shortly
     * after the app signed it. The account is the one whose civic wallet
     * is the signing address.
     */
    public function wauth(Request $request)
    {
        $query = $request->query('sid');
        $session = MSession::boundToThisBrowser(is_string($query) && $query !== '' ? $query : null);
        if (! $session || ! $session->readyForBrowser()) {
            return redirect('/login')->withErrors('This sign-in code has expired or was shown in another browser. Please scan a new code.');
        }

        // Single use: only the request that deletes the signed code signs in.
        $address = (string) $session->s;
        if (MSession::where('sid', $session->sid)->where('s', $address)->delete() !== 1) {
            return redirect('/login')->withErrors('This sign-in code has already been used. Please scan a new code.');
        }
        session()->forget(MSession::SESSION_KEY);

        if (CivicMove::addressMovedAway($address)) {
            return redirect('/login')->withErrors('This civic address has moved to a new wallet.');
        }
        if (RetiredAddress::where('address', $address)->exists()) {
            return redirect('/login')->withErrors('This address has been retired and can no longer sign in.');
        }

        $wallet = CivicWallet::where('public_addr', $address)->first();
        if ($wallet) {
            $user = $wallet->user;
        } elseif (($citizenAccount = $this->citizenAccount($address)) !== null) {
            if ($citizenAccount === false) {
                return redirect('/login')->withErrors(self::OTHER_CIVIC_WALLET);
            }
            $user = $citizenAccount;
        } else {
            // The new address of an open move request must not become
            // another account, or the move could never apply.
            if (CivicMoveRequest::awaitedAddress($address)) {
                return redirect('/login')->withErrors('This address is waiting for a civic identity move to be approved. Sign in with your current civic wallet until then.');
            }
            if ($this->wouldCreateAccount($address) && ! NewAccountLimit::take($request->ip())) {
                return redirect('/login')->withErrors(NewAccountLimit::MESSAGE);
            }
            $user = $this->accountForNewAddress($address);
        }

        if (! $user) {
            Log::warning('QR sign-in: a civic wallet without an account', ['wallet' => $wallet?->id]);

            return redirect('/login')->withErrors('Could not find the account for this address.');
        }
        if ($user->status === 'inactive') {
            return redirect('/login')->withErrors('This account is not active.');
        }

        // The wallet pages need a profile; an app sign-in needs no
        // authenticator set-up (see TwoFactorSession).
        if (! Profile::where('userid', $user->id)->exists()) {
            Profile::create(['userid' => $user->id, 'wallet_open' => 0, 'civic_wallet_open' => 0, 'has_application' => 0]);
        }

        WalletKeyProof::record($address, (int) $user->id, WalletKeyProof::BY_QR_SIGN_IN);
        Auth::login($user);
        // Signed by the civic key in the app: no authenticator code on top.
        TwoFactorSession::markPassed(TwoFactorSession::BY_APP_SIGNATURE);
        session()->save();

        return redirect('/wallet/dashboard');
    }

    public function token(Request $request)
    {
        $payload = $request->input('data');
        if (! is_array($payload)) {
            $payload = $request->all();
        }
        $data = Validator::make($payload, [
            'a' => ['required', 'string', 'regex:/^M[1-9A-HJ-NP-Za-km-z]{24,34}$/'],
            'm' => 'required|string|max:256', 's' => 'required|string|max:128',
            't' => 'required|integer|min:0|max:4102444800',
        ])->validate();
        $publicAddress = $data['a'];
        $msg = $data['m'];
        $sig = $data['s'];
        $timestamp = $data['t'];
        // The timestamp and identity must be inside the signed message. Merely
        // checking an unsigned `t` lets an old signature mint fresh sessions.
        $expected = 'https://martianrepublic.org/api/token?a='.$publicAddress.'&t='.$timestamp;
        if (! hash_equals($expected, $msg) || abs(time() - (int) $timestamp) > 600) {
            return response()->json(['message' => 'The sign-in request has expired or does not match this identity.'], 401);
        }
        try {
            $valid = (new MarscoinECDSA)->checkSignatureForMessage($publicAddress, $sig, $msg);
        } catch (\Throwable) {
            $valid = false;
        }
        if ($valid) {
            // An address the account has moved away from must not sign in, nor
            // be turned into a fresh account: its key may be in other hands.
            if (CivicMove::addressMovedAway($publicAddress)) {
                // Tells the app which address the account uses now (public anyway).
                return response()->json([
                    'error' => 'This civic address has moved to a new wallet.',
                    'moved_to' => CivicMove::movedTo($publicAddress),
                ], 403);
            }
            // Nor an address retired because its key is known to someone else.
            if (RetiredAddress::where('address', $publicAddress)->exists()) {
                return response()->json(['error' => 'This address has been retired and can no longer sign in.'], 403);
            }

            $wallet = CivicWallet::where('public_addr', $publicAddress)->first();

            if ($wallet) {
                // Wallet found, get the associated user
                $user = $wallet->user;
            } elseif (($citizenAccount = $this->citizenAccount($publicAddress)) !== null) {
                if ($citizenAccount === false) {
                    return response()->json(['error' => self::OTHER_CIVIC_WALLET], 403);
                }
                $user = $citizenAccount;
            } else {
                // The new address of an open move request must not become
                // another account, or the move could never apply.
                if (CivicMoveRequest::awaitedAddress($publicAddress)) {
                    return response()->json(['error' => 'This address is waiting for a civic identity move to be approved. Sign in with your current civic wallet until then.'], 403);
                }
                if ($this->wouldCreateAccount($publicAddress) && ! NewAccountLimit::take($request->ip())) {
                    return response()->json(['error' => NewAccountLimit::MESSAGE], 429);
                }
                $user = $this->accountForNewAddress($publicAddress);
            }
            if (! $user) {
                return response()->json(['error' => 'Could not find the account for this address.'], 403);
            }
            if ($user->status == 'inactive') {
                return response()->json(['token' => 'inactive']);
            }
            WalletKeyProof::record($publicAddress, (int) $user->id, WalletKeyProof::BY_APP_SIGN_IN);

            $token = $user->createToken('authToken')->plainTextToken;

            return response()->json(['token' => $token]);
        } else {
            return response()->json(['message' => 'couldnt verify message'], 406);
        }
    }

    /** Whether accountForNewAddress would create a new user. */
    private function wouldCreateAccount(string $publicAddress): bool
    {
        return ! User::where('email', $publicAddress.'@martianrepublic.org')->exists();
    }

    /**
     * The account for an address that has no civic wallet yet, created on
     * its first signed sign-in (the app's token, or the QR code).
     */
    private const OTHER_CIVIC_WALLET = 'This address is not the civic wallet of its account. Sign in with that account\'s civic wallet.';

    /**
     * The account of a citizen whose application address this is, for an
     * address with no civic wallet row. Such a citizen signs in to their own
     * account, as QR sign-in always did. When that account signs in with a
     * different civic wallet, the address is refused (false) rather than
     * made into a second account. Null when no citizen has this address.
     */
    private function citizenAccount(string $address): User|false|null
    {
        $citizen = Citizen::where('public_address', $address)->first();
        if (! $citizen) {
            return null;
        }
        if (CivicWallet::where('user_id', $citizen->userid)->exists()) {
            return false;
        }

        return $citizen->user ?? false;
    }

    private function accountForNewAddress(string $publicAddress): User
    {
        // Wallet not found, create a new user without a wallet
        $user = User::where('email', $publicAddress.'@martianrepublic.org')->first();
        if (! $user) {
            $user = User::create([
                'fullname' => 'UserWithoutWallet', // Or any other default or generated name
                'email' => $publicAddress.'@martianrepublic.org',
                'password' => Hash::make(Str::random(10)), // Random password
            ]);
            Log::debug('..created user');
        }
        $profile = Profile::where('userid', $user->id)->first();
        if (! $profile) {
            $profile = Profile::create([
                'userid' => $user->id,
                'wallet_open' => 0,
                'civic_wallet_open' => 0,
                'has_application' => 0,
            ]);
            Log::debug('..created profile');
        }
        // create a citcache entry
        $citcache = Citizen::where('userid', $user->id)->first();
        if (! $citcache) {
            $citizen = Citizen::create([
                'userid' => $user->id,
                'public_address' => $publicAddress,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            Log::debug('..created citizen cache');
        }
        // register civic wallet for the new user
        $wallet = CivicWallet::create([
            'user_id' => $user->id,
            'wallet_type' => 'MARS',
            'backup' => 0,
            'encrypted_seed' => '',
            'public_addr' => $publicAddress,
            'created_at' => now(),
            'opened_at' => now(),
        ]);
        Log::debug('..created civic wallet');

        return $user;
    }

    private function fastcode($status, $message)
    {
        return response()->json(['status' => $status, 'message' => $message], $status);
    }
}
