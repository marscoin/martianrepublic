<?php

namespace App\Http\Controllers\Wallet;

use App\Http\Controllers\Controller;
use App\Includes\AppHelper;
use App\Models\Citizen;
use App\Models\CivicMove;
use App\Models\CivicWallet;
use App\Models\HDWallet;
use App\Models\Profile;
use App\Models\Proposal;
use App\Models\RetiredAddress;
use App\Models\User;
use App\Services\AuthenticatorEmailCheck;
use App\Services\CivicMove\CivicMoveService;
use App\Services\TwoFactorSession;
use App\Services\WalletKeyProof;
use BaconQrCode\Renderer\Image\ImagickImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use PragmaRX\Google2FA\Google2FA;

class DashboardController extends Controller
{
    /**
     * Setup the layout used by the controller.
     *
     * @return void
     */
    public function __construct() {}

    public function index()
    {
        return redirect('/wallet/dashboard');
    }

    protected function showLogout()
    {

        if (Auth::check()) {
            $uid = Auth::user()->id;
            $profile = Profile::where('userid', '=', $uid)->first();

            $profile->wallet_open = 0;
            $profile->civic_wallet_open = 0;
            $profile->save();
        }

        Auth::logout();

        return redirect('/login');
    }

    /**
     * Before a first authenticator is bound, an account with a mailbox
     * confirms it with an emailed code (AuthenticatorEmailCheck).
     */
    private function authenticatorEmailStep(Request $request)
    {
        $user = Auth::user();
        $error = null;
        if ($request->isMethod('post') && is_string($request->input('email_code'))) {
            if (AuthenticatorEmailCheck::verify($user, $request->input('email_code'))) {
                return redirect('/twofa');
            }
            $error = 'That code is not right, or it has expired. Check the email, or send a new code.';
        } elseif (! AuthenticatorEmailCheck::pending($user) || ($request->isMethod('post') && $request->boolean('resend'))) {
            if (! AuthenticatorEmailCheck::send($user)) {
                $error = 'We could not send a code just now. Please wait a few minutes and try again.';
            }
        }

        return View::make('wallet.hello2fa', [
            'qrcode_image' => null,
            'isvalid' => null,
            'email_step' => ['hint' => CivicMoveService::emailHint((string) $user->email), 'error' => $error],
        ]);
    }

    protected function show2FA(Request $request)
    {

        if (Auth::check()) {
            $email = Auth::user()->email;
            $uid = Auth::user()->id;
            if (! TwoFactorSession::hasAuthenticator(Profile::where('userid', '=', $uid)->first())
                && AuthenticatorEmailCheck::required(Auth::user()) && ! AuthenticatorEmailCheck::confirmed(Auth::user())) {
                return $this->authenticatorEmailStep($request);
            }
            $google2fa = app(Google2FA::class);
            $secret = $request->input('secret');
            if ($secret) {
                // Rate limit 2FA attempts: 5 per 15 minutes
                $cacheKey = '2fa_attempts:'.Auth::id();
                $attempts = (int) Cache::get($cacheKey, 0);
                if ($attempts >= 5) {
                    return redirect('/twofa')->with('error', 'Too many failed attempts. Please wait 15 minutes.');
                }

                $view = View::make('wallet.hello2fa');
                $view->qrcode_image = null;
                $profile = Profile::where('userid', '=', Auth::user()->id)->first();
                $google2fa_secret = $profile->twofakey;
                $valid = $google2fa->verifyKey($google2fa_secret, $secret);

                if ($valid) {
                    Cache::forget($cacheKey);
                    $profile->twofaset = 1;
                    $profile->save();
                    AuthenticatorEmailCheck::forget();
                    $view->isvalid = 'Success';
                    // A valid code from the authenticator passes this session.
                    TwoFactorSession::markPassed(TwoFactorSession::BY_CODE);
                    session()->regenerate();

                    return redirect('wallet/dashboard')->with('success', 'Two-factor authentication enabled! Your account is now secured.');
                } else {
                    Cache::put($cacheKey, $attempts + 1, now()->addMinutes(15));
                    $view->isvalid = 'Failed';
                }

                return $view;
            } else {
                $profile = Profile::where('userid', '=', Auth::user()->id)->first();

                if (! $profile) {
                    $key = $google2fa->generateSecretKey();
                    $g2faUrl = $google2fa->getQRCodeUrl(
                        'marscoinwallet',
                        $email,
                        $key
                    );

                    $profile = new Profile;
                    $profile->userid = $uid;
                    $profile->twofaset = 0;
                    $profile->twofakey = $key;
                    $profile->save();
                    $writer = new Writer(
                        new ImageRenderer(
                            new RendererStyle(300),
                            new ImagickImageBackEnd
                        )
                    );

                    $view = View::make('wallet.hello2fa');
                    $view->isvalid = null;
                    $view->qrcode_image = base64_encode($writer->writeString($g2faUrl));

                    return $view;
                } elseif ($profile && $profile->twofaset == 0) {

                    $key = $google2fa->generateSecretKey();
                    $g2faUrl = $google2fa->getQRCodeUrl(
                        'marscoinwallet',
                        $email,
                        $key
                    );

                    $profile->userid = $uid;
                    $profile->twofakey = $key;
                    $profile->save();

                    $writer = new Writer(
                        new ImageRenderer(
                            new RendererStyle(300),
                            new ImagickImageBackEnd
                        )
                    );
                    $view = View::make('wallet.hello2fa');
                    $view->isvalid = null;
                    $view->qrcode_image = base64_encode($writer->writeString($g2faUrl));

                    return $view;
                }
                // else
                // {
                // 	return redirect('wallet/dashboard');
                // }
            }
        } else {
            return redirect('/login');
        }
    }

    protected function show2FAChallenge(Request $request)
    {
        if (Auth::check()) {
            $email = Auth::user()->email;
            $uid = Auth::user()->id;
            $google2fa = app(Google2FA::class);
            $secret = $request->input('secret');

            if ($secret) {
                // Rate limit 2FA attempts: 5 per 15 minutes
                $cacheKey = '2fa_attempts:'.Auth::id();
                $attempts = (int) Cache::get($cacheKey, 0);
                if ($attempts >= 5) {
                    return redirect('/twofachallenge')->with('error', 'Too many failed attempts. Please wait 15 minutes.');
                }

                $profile = Profile::where('userid', '=', Auth::user()->id)->first();
                if (! TwoFactorSession::hasAuthenticator($profile)) {
                    return redirect('/twofa');
                }
                $google2fa_secret = $profile->twofakey;
                $valid = $google2fa->verifyKey($google2fa_secret, $secret);
                if ($valid) {
                    Cache::forget($cacheKey);

                    // Kept for older code paths only; access is decided by
                    // the session (TwoFactorSession), never by this flag.
                    $profile->openchallenge = 0;
                    $profile->save();

                    TwoFactorSession::markPassed(TwoFactorSession::BY_CODE);
                    session()->regenerate();

                    return redirect()->intended('/wallet/dashboard');
                } else {
                    Cache::put($cacheKey, $attempts + 1, now()->addMinutes(15));
                    $view = View::make('wallet.challenge2fa');

                    return $view;
                }
            } else {
                // No authenticator set up yet: set one up first.
                if (! TwoFactorSession::hasAuthenticator(Profile::where('userid', '=', $uid)->first())) {
                    return redirect('/twofa');
                }
                $view = View::make('wallet.challenge2fa');

                return $view;
            }
        } else {
            return redirect('/login');
        }
    }

    protected function showChallenge()
    {
        if (Auth::check()) {
            // check if 2FA is on. If not, go to 2FA screen first
            $uid = Auth::user()->id;
            $profile = Profile::where('userid', '=', $uid)->first();
            if (! $profile) {
                return redirect('/twofa');
            } else {
                $is2faset = $profile->twofaset;
                $profile->openchallenge = 1;
                $profile->wallet_open = 0;
                $profile->save();
                if (! $is2faset) {
                    return redirect('/twofa');
                } else {
                    return redirect('/twofachallenge');
                }
            }
        } else {
            return redirect('/login');
        }
    }

    protected function showDashboard()
    {
        if (Auth::check()) {
            $uid = Auth::user()->id;
            $profile = Profile::where('userid', '=', $uid)->first();
            $wallet = HDWallet::where('user_id', '=', $uid)->get();
            $civic_wallet = CivicWallet::where('user_id', '=', $uid)->first();
            if (! $profile) {
                return redirect('/twofa');
            } else {
                if (! TwoFactorSession::passed()) {
                    return redirect('/twofachallenge');
                }
            }
            $view = View::make('wallet.dashboard');
            $view->public_addr = '';

            // Collect ALL wallet addresses for this user
            $allAddresses = [];
            if ($civic_wallet) {
                $allAddresses[] = $civic_wallet->public_addr;
            }
            $hdWallets = HDWallet::where('user_id', '=', $uid)->get();
            foreach ($hdWallets as $hw) {
                if (! in_array($hw->public_addr, $allAddresses)) {
                    $allAddresses[] = $hw->public_addr;
                }
            }

            $isWalletOpen = ($profile->civic_wallet_open > 0 || $profile->wallet_open > 0);

            if ($isWalletOpen && count($allAddresses) > 0) {
                // Primary address for transaction display (civic first)
                $view->public_addr = $civic_wallet ? $civic_wallet->public_addr : $allAddresses[0];
                // Pass all addresses for aggregated transaction view
                $view->all_addresses = $allAddresses;
                $view->has_civic_wallet = ($civic_wallet !== null);
                $view->has_wallet = true;
                $view->wallet_open = true;
            } else {
                $view->public_addr = '';
                $view->all_addresses = [];
                $view->has_civic_wallet = ($civic_wallet !== null);
                $view->has_wallet = count($allAddresses) > 0;
                $view->wallet_open = false;
            }

            $view->transactions = [];

            // Cache dashboard stats to reduce DB/API calls on every page load
            $view->coincount = AppHelper::getMarscoinTotalAmount();
            $view->forum_count = Cache::remember('forum_recent_count', 300, function () {
                return AppHelper::checkForRecentPosts();
            });
            $view->proposal_count = Cache::remember('proposal_open_count', 300, function () {
                return Proposal::countOpenProposals();
            });
            $citizenStatus = AppHelper::getCitizenStatus($uid);
            $view->citizen_status = $citizenStatus ? $citizenStatus->type : 'GP';

            return $view;
        } else {
            return redirect('/login');
        }
    }

    // Wallet history

    // Create Wallet Wizard (full-page, replaces modal)
    public function showCreateWallet()
    {
        if (! Auth::check()) {
            return redirect('/login');
        }
        $uid = Auth::user()->id;
        $profile = Profile::where('userid', $uid)->first();
        if (! $profile) {
            return redirect('/twofa');
        }
        if (! TwoFactorSession::passed()) {
            return redirect('/twofachallenge');
        }

        $view = View::make('wallet.create');
        $data = json_decode(file_get_contents('/home/mars/constitution/marswallet.json'), true);
        $view->SALT = $data['salt'];
        $view->iv = $data['iv'];

        return $view;
    }

    // Show HD Wallet (Not Open)
    // /wallet/dashboard/hd
    protected function listHDWallet(Request $request)
    {
        if (Auth::check()) {
            $uid = Auth::user()->id;
            $profile = Profile::where('userid', '=', $uid)->first();

            // if wallet currently open, redirect to hd-open
            if ($profile->wallet_open > 0) {
                return redirect('/wallet/dashboard/hd-open');
            }
            if ($profile->civic_wallet_open > 0) {
                return redirect('/wallet/dashboard/hd-open');
            }

            // list of all user wallets.
            $wallets = HDWallet::where('user_id', '=', $uid)->get();

            // only one civic wallet ever...
            $civic_wallet = CivicWallet::where('user_id', '=', $uid)->first();

            // get balance of wallets.
            foreach ($wallets as $wallet) {
                $wallet->balance = AppHelper::getMarscoinBalance($wallet->public_addr);
            }

            // handle redirects...
            if (! $profile) {
                return redirect('/twofa');
            } else {
                if (! TwoFactorSession::passed()) {
                    return redirect('/twofachallenge');
                }
            }
            if ($profile->wallet_open >= 1 && ! is_null($wallets)) {
                return redirect('/wallet/dashboard/hd-open');
            }

            $view = View::make('wallet.hd');

            if (! is_null($civic_wallet)) {
                $view->civic_balance = AppHelper::getMarscoinBalance($civic_wallet->public_addr);
                $view->network = AppHelper::getMarscoinNetworkInfo();
                $view->user = Auth::user();
                $view->citizen = Citizen::where('userid', '=', $uid)->first();
                $view->profile = $profile;
                $view->public_addr = $civic_wallet->public_addr;

                $view->general_public = $profile->general_public;
                $view->citizen = $profile->citizen;
                $view->applied = $profile->has_application;
                $view->wallet_open = $profile->civic_wallet_open;
            }

            if (is_null($civic_wallet)) {
                $view->wallet_open = 0;
                $view->wallets = null;
                $view->encrypted_seed = null;
                $view->civic_wallet = null;
                $view->public_addr = null;
                $view->citizen = null;
                $view->applied = null;
            } else {
                $view->civic_wallet = $civic_wallet;
                $view->wallet_open = $profile->wallet_open;
                $view->encrypted_seed = $civic_wallet->encrypted_seed;
                $view->wallets = $wallets;
                $view->citizen = null;
                $view->applied = null;
            }

            $data = json_decode(file_get_contents('/home/mars/constitution/marswallet.json'), true);
            $view->SALT = $data['salt'];
            $view->iv = $data['iv'];

            // Pre-compute all wallet seeds for multi-wallet discovery
            $allSeeds = [];
            if ($wallets) {
                foreach ($wallets as $w) {
                    if ($w->encrypted_seed && $w->public_addr) {
                        $allSeeds[] = ['s' => $w->encrypted_seed, 'a' => $w->public_addr, 't' => 'hd'];
                    }
                }
            }
            if ($civic_wallet && $civic_wallet->encrypted_seed) {
                $allSeeds[] = ['s' => $civic_wallet->encrypted_seed, 'a' => $civic_wallet->public_addr, 't' => 'civic'];
            }
            $view->all_seeds_json = json_encode($allSeeds);

            return $view;
        } else {
            return redirect('/login');
        }
    }

    // Show HD Wallet (Open)
    // /wallet/dashboard/hd-open
    protected function showHDOpen(Request $request)
    {
        if (Auth::check()) {
            $uid = Auth::user()->id;
            $profile = Profile::where('userid', '=', $uid)->first();
            $wallets = HDWallet::where('user_id', '=', $uid)->get();
            $civic_wallet = CivicWallet::where('user_id', '=', $uid)->first();

            if (! $profile) {
                return redirect('/twofa');
            } else {
                if (! TwoFactorSession::passed()) {
                    return redirect('/twofachallenge');
                }
            }
            // The posted wallet only names which of the user's own wallets to open.
            // Always load it from the database, scoped to this user.
            $data = null;
            $requested = json_decode((string) $request->input('wallet'));
            if (is_object($requested) && isset($requested->id)) {
                $requestedAddr = $requested->public_addr ?? null;
                if ($civic_wallet && (int) $civic_wallet->id === (int) $requested->id
                    && ($requestedAddr === null || $requestedAddr === $civic_wallet->public_addr)) {
                    $data = $civic_wallet;
                } else {
                    $data = HDWallet::where('id', (int) $requested->id)->where('user_id', $uid)->first();
                }
                if (is_null($data)) {
                    return redirect('/wallet/dashboard/hd');
                }
            }

            if ($data || ($wallets || $civic_wallet)) {
                // Fetch wallet info from profile if this is not a newly unlocked wallet
                if (is_null($data) && $profile->wallet_open) {
                    $data = HDWallet::where('id', '=', $profile->wallet_open)->where('user_id', $uid)->first();
                }
                if (is_null($data)) {
                    $data = $civic_wallet;
                }
                if (is_null($data)) {
                    $profile->wallet_open = 0;
                    $profile->civic_wallet_open = 0;
                    $profile->save();

                    return redirect('/wallet/dashboard/hd');
                }

                $view = View::make('wallet.hd-open');

                $codes = json_decode(file_get_contents('/home/mars/constitution/marswallet.json'), true);
                $view->SALT = $codes['salt'];
                $view->iv = $codes['iv'];

                $view->public_addr = $data->public_addr;
                $view->encrypted_seed = $data->encrypted_seed;
                $view->fullname = Auth::user()->fullname;
                $view->wallet_open = $data->id;

                $isCivicWalletOpen = $data instanceof CivicWallet;

                if ($isCivicWalletOpen) {
                    $profile->wallet_open = 0;
                    $profile->civic_wallet_open = $civic_wallet->id;
                    $view->is_civic_wallet = $isCivicWalletOpen;
                } else {
                    $profile->wallet_open = $data->id;
                    $profile->civic_wallet_open = 0;
                    $view->is_civic_wallet = 0;
                }
                $profile->save();

                // Pass civic wallet address for HD discovery linking
                $view->civic_addr = $civic_wallet ? $civic_wallet->public_addr : '';

                // Pass ALL wallet encrypted seeds for multi-wallet discovery
                // Some wallets were encrypted with legacy 1-round PBKDF2
                $allWallets = [];
                foreach ($wallets as $w) {
                    if ($w->encrypted_seed && $w->public_addr) {
                        $allWallets[] = [
                            'encrypted_seed' => $w->encrypted_seed,
                            'public_addr' => $w->public_addr,
                            'type' => 'hd',
                        ];
                    }
                }
                if ($civic_wallet && $civic_wallet->encrypted_seed) {
                    $allWallets[] = [
                        'encrypted_seed' => $civic_wallet->encrypted_seed,
                        'public_addr' => $civic_wallet->public_addr,
                        'type' => 'civic',
                    ];
                }
                $view->all_wallets = json_encode($allWallets);

                return $view;
            } else {
                return redirect('/wallet/dashboard/hd');
            }

        } else {
            return redirect('/login');
        }
    }

    // Show HD Wallet (Close)
    protected function showHDClose(Request $request)
    {
        if (Auth::check()) {
            $uid = Auth::user()->id;
            $profile = Profile::where('userid', '=', $uid)->first();

            if (! $profile) {
                return redirect('/twofa');
            } else {
                if (! TwoFactorSession::passed()) {
                    return redirect('/twofachallenge');
                }
            }
            Log::info('set open wallet to zero');
            $profile->wallet_open = 0;
            $profile->civic_wallet_open = 0;
            $profile->save();

            // Render the close view so client-side JS can clear localStorage,
            // then redirect via JS. Previously this was a server redirect which
            // meant the close() JS function never ran and keys persisted.
            // 'tab': this tab had no key; other tabs keep theirs.
            $view = View::make('wallet.hd-close', ['lock_scope' => $request->input('scope') === 'tab' ? 'tab' : 'all']);
            $view->wallet_open = 0;

            return $view;

        } else {
            return redirect('/login');
        }
    }

    protected function forgetWallet(Request $request)
    {
        if (Auth::check()) {
            $uid = Auth::user()->id;
            $walletid = $request->input('hdwallet_id');

            // Civic wallet reset: only for an account with no civic history
            // (no on-chain civic activity, no migration or move ever). Anything
            // else moves only through the app, confirmed by email.
            if ($request->input('civic_reset')) {
                if (CivicMove::accountHasCivicHistory($uid)) {
                    return response()->json(['error' => 'Cannot reset: this civic identity has on-chain activity or has been moved before. Use "Move to a new wallet" in the Martian Republic app.'], 403);
                }
                $civic = CivicWallet::where('id', $walletid)->where('user_id', $uid)->first();
                if ($civic) {
                    Log::warning("Civic wallet reset on the website: user {$uid}, address {$civic->public_addr}");
                    $profile = Profile::where('userid', $uid)->first();
                    if ($profile) {
                        $profile->civic_wallet_open = 0;
                        $profile->has_application = 0;
                        $profile->save();
                    }
                    Citizen::where('userid', $uid)->delete();
                    $civic->delete();

                    return response()->json(['success' => 'Civic wallet reset successfully']);
                }
            }

            // Regular HD wallet delete
            $wallet = HDWallet::where('id', $walletid)->where('user_id', $uid)->firstOrFail();
            $wallet->delete();

            return response()->json(['success' => 'Wallet deleted successfully']);
        }

        return response()->json(['error' => 'Unauthorized'], 403);
    }

    /**
     * A one-time challenge for the browser to sign with the key of the
     * address it is about to register (WalletKeyProof).
     */
    public function walletKeyChallenge(Request $request)
    {
        $address = AppHelper::sanitizeMarsAddress($request->input('address'));
        if ($address === null) {
            return response()->json(['error' => 'Invalid wallet address.'], 422);
        }

        return response()->json(app(WalletKeyProof::class)->issue(Auth::user(), $address));
    }

    /**
     * Record a wallet the browser holds the key of: the first one becomes
     * the civic wallet, later ones (and imported ones) web wallets. Posting
     * an address the user already has stores a new encrypted backup of it
     * (re-encryption, upgrade) and opens it.
     *
     * The browser must sign a one-time challenge with the address's key
     * (WalletKeyProof). An address registered to another account is refused.
     */
    public function postCreateWallet(Request $request)
    {
        if (! Auth::check()) {
            return redirect('/login');
        }
        $user = Auth::user();
        $uid = $user->id;
        $wantsJson = $request->expectsJson() || $request->ajax();
        $refuse = fn (string $message, int $status) => $wantsJson
            ? response()->json(['error' => $message], $status)
            : redirect('/wallet/dashboard/hd')->with('error', $message);

        $address = AppHelper::sanitizeMarsAddress($request->input('public_addr'));
        if ($address === null) {
            return $refuse('Invalid wallet address.', 422);
        }
        if (! app(WalletKeyProof::class)->verify($user, $address, $request->input('key_signature'))) {
            return $refuse('Could not confirm that this wallet is yours. Please try again.', 403);
        }

        // Never an address another account has.
        $takenByOther = CivicWallet::where('public_addr', $address)->where('user_id', '!=', $uid)->exists()
            || HDWallet::where('public_addr', $address)->where('user_id', '!=', $uid)->exists();
        if ($takenByOther) {
            Log::warning("Refused a wallet registered to another account: user {$uid}");

            return $refuse('This address belongs to another account.', 409);
        }

        $profile = Profile::where('userid', '=', $uid)->first()
            ?? Profile::create(['userid' => $uid, 'wallet_open' => 0, 'civic_wallet_open' => 0, 'has_application' => 0]);
        $walletName = is_string($request->input('wallet_name')) ? mb_substr($request->input('wallet_name'), 0, 50) : 'MARS';
        $encryptedSeed = is_string($request->input('password')) && $request->input('password') !== '' ? $request->input('password') : null;
        $opened = fn () => $wantsJson
            ? response()->json(['success' => true])
            : redirect('/wallet/dashboard/hd-open')->with('message', 'Wallet Successfully Opened!');

        // One of the user's own wallets: a new encrypted backup of the same key.
        $own = CivicWallet::where('user_id', $uid)->where('public_addr', $address)->first()
            ?? HDWallet::where('user_id', $uid)->where('public_addr', $address)->first();
        if ($own) {
            if ($encryptedSeed !== null) {
                $own->encrypted_seed = $encryptedSeed;
                $own->save();
            }
            $isCivic = $own instanceof CivicWallet;
            $profile->civic_wallet_open = $isCivic ? $own->id : 0;
            $profile->wallet_open = $isCivic ? 0 : $own->id;
            $profile->save();

            return $opened();
        }

        // Check if the user has a Civic wallet already, even if it's not opened
        $civicExists = CivicWallet::where('user_id', '=', $uid)->exists();

        // 3 States of Wallets:
        // 1) NO civic + No wallets
        // 2) Civic + No wallets
        // 3) Civic + wallets
        if ($walletName == 'Imported') {
            $new_wallet = new HDWallet;
            $new_wallet->encrypted_seed = 'ADHOC';
            $new_wallet->public_addr = $address;
            $new_wallet->backup = 1;
            $new_wallet->user_id = $uid;
            $new_wallet->wallet_type = $walletName;
            $new_wallet->save();
            $profile->wallet_open = $new_wallet->id;
            $profile->civic_wallet_open = 0;
            $profile->save();

            return $opened();
        } elseif (! $civicExists && $profile->civic_wallet_open == 0 && $profile->wallet_open == 0) {
            // A civic identity that existed before is never re-created at
            // another address here; that is a move, done in the app.
            if (CivicMove::accountHasCivicHistory($uid)) {
                Log::warning("Refused re-creating a civic wallet on the website: user {$uid}");
                $notice = 'This account already had a civic identity. To move it to a new wallet, use "Move to a new wallet" in the Martian Republic app.';

                return $wantsJson
                    ? response()->json(['error' => $notice], 403)
                    : redirect('/wallet/migrate')->with('civic_notice', $notice);
            }
            // Nor at an address that was moved away from or retired.
            if (CivicMove::addressMovedAway($address) || RetiredAddress::where('address', $address)->exists()) {
                return $refuse('This address can no longer be used as a civic wallet.', 409);
            }
            $new_civic_wallet = new CivicWallet;
            $new_civic_wallet->encrypted_seed = $encryptedSeed ?? 'UNSET';
            $new_civic_wallet->public_addr = $address;
            $new_civic_wallet->backup = 1;
            $new_civic_wallet->user_id = $uid;
            $new_civic_wallet->wallet_type = $walletName;
            $new_civic_wallet->save();

            $profile->civic_wallet_open = $new_civic_wallet->id;
            $profile->wallet_open = 0;
            $profile->save();

            return $opened();
        } elseif ($civicExists || $profile->civic_wallet_open == 1) {
            $new_wallet = new HDWallet;
            $new_wallet->encrypted_seed = $encryptedSeed ?? 'ADHOC';
            $new_wallet->public_addr = $address;
            $new_wallet->backup = 1;
            $new_wallet->user_id = $uid;
            $new_wallet->wallet_type = $walletName;
            $new_wallet->save();

            $profile->wallet_open = $new_wallet->id;
            $profile->civic_wallet_open = 0;
            $profile->save();

            return $opened();
        }

        Log::debug('no wallet entry created in local db cache');

        return redirect('/wallet/dashboard/hd');
    }

    // GET
    // Open Pre-Existing Wallet
    public function getWallet(Request $request)
    {
        if (Auth::check()) {

            $uid = Auth::user()->id;
            $profile = Profile::where('userid', '=', $uid)->first();

            // Try HD wallet first, then civic wallet
            $hd_wallet = HDWallet::where('user_id', '=', $uid)->first();
            $civic_wallet = CivicWallet::where('user_id', '=', $uid)->first();

            if ($hd_wallet) {
                $profile->wallet_open = $hd_wallet->id;
            } elseif ($civic_wallet) {
                $profile->civic_wallet_open = $civic_wallet->id;
            }
            $profile->save();

            return redirect('wallet/dashboard/hd-open')->with('message', 'Wallet Successfully Open!');
        } else {
            return redirect('/login');
        }
    }

    public function failWallet()
    {

        return redirect('wallet/dashboard/hd')->with('error', 'Wallet unlock failed. Please check your credentials and try again.');
    }

    // Logout of Wallet ONLY
    public function walletLogout()
    {
        if (Auth::check()) {

            $uid = Auth::user()->id;
            $profile = Profile::where('userid', '=', $uid)->first();
            $profile->wallet_open = 0;
            $profile->civic_wallet_open = 0;
            $profile->save();

            return redirect('/wallet/dashboard');
        }

    }

    protected function showProfile()
    {
        if (Auth::check()) {
            $uid = Auth::user()->id;
            $profile = Profile::where('userid', '=', $uid)->first();
            if (! $profile) {
                return redirect('/twofa');
            } else {
                if (! TwoFactorSession::passed()) {
                    return redirect('/twofachallenge');
                }
            }
            $user = Auth::user();
            $citizen = $user->citizen;
            $view = View::make('wallet.profile');
            $view->network = AppHelper::getMarscoinNetworkInfo();
            $view->user = $user;
            $view->citizen = $citizen;
            $view->profile = $profile;

            return $view;
        } else {
            return redirect('/login');
        }
    }

    protected function showReports()
    {
        if (Auth::check()) {
            $uid = Auth::user()->id;
            $profile = Profile::where('userid', '=', $uid)->first();
            if (! $profile) {
                return redirect('/twofa');
            } else {
                if (! TwoFactorSession::passed()) {
                    return redirect('/twofachallenge');
                }
            }
            $user = Auth::user();
            $citizen = $user->citizen;
            $view = View::make('wallet.reports');
            $view->network = AppHelper::getMarscoinNetworkInfo();
            $view->user = $user;
            $view->citizen = $citizen;
            $view->profile = $profile;

            return $view;
        } else {
            return redirect('/login');
        }
    }

    protected function anchor()
    {

        if (Auth::check()) {
            $uid = Auth::user()->id;
            $profile = Profile::where('userid', '=', $uid)->first();
            $wallet = HDWallet::where('user_id', '=', $uid)->first();

            if (! $profile) {
                return redirect('/twofa');
            } else {
                if (! TwoFactorSession::passed()) {
                    return redirect('/twofachallenge');
                }
            }
            $view = View::make('wallet.anchor');

            if ($wallet) {
                $view->public_address = $wallet['public_addr'];
            } else {
                $view->balance = 0;
                $view->public_address = '';
            }

            return $view;
        } else {
            return redirect('/login');
        }
    }

    protected function showCamera()
    {
        if (Auth::check()) {
            $uid = Auth::user()->id;
            $profile = Profile::where('userid', '=', $uid)->first();
            if (! $profile) {
                return redirect('/twofa');
            } else {
                if (! TwoFactorSession::passed()) {
                    return redirect('/twofachallenge');
                }
            }
            $user = Auth::user();
            $citizen = $user->citizen;
            $view = View::make('wallet.camera');
            $view->email = Auth::user()->email;
            $view->network = AppHelper::getMarscoinNetworkInfo();
            $view->user = $user;
            $view->citizen = $citizen;
            $view->profile = $profile;

            return $view;
        } else {
            return redirect('/login');
        }
    }
}
