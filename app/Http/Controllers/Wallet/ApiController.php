<?php

namespace App\Http\Controllers\Wallet;

use App\Http\Controllers\Controller;
use App\Includes\AppHelper;
use App\Includes\GovernanceTiers;
use App\Includes\LegislationRepo;
use App\Models\Citizen;
use App\Models\CivicWallet;
use App\Models\Feed;
use App\Models\HDWallet;
use App\Models\Post;
use App\Models\Profile;
use App\Models\Proposal;
use App\Models\Publication;
use App\Models\RetiredAddress;
use App\Models\Thread;
use App\Models\User;
use App\Services\CivicTransactionVerifier;
use App\Services\PendingCivicRecords;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Validator;

class ApiController extends Controller
{
    /**
     * Setup the layout used by the controller.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * Internal
     *
     * @ignore
     *
     * @hideFromAPIDocumentation
     */
    public function permapinpic(Request $request)
    {
        $uid = Auth::user()->id;
        $hash = '';
        $dataPic = $request->input('picture');
        $type = $request->input('type');
        $public_address = $request->input('address');

        // --- SECURITY: Sanitize the public_address to prevent directory traversal ---
        $safeAddress = AppHelper::sanitizeMarsAddress($public_address);
        if ($safeAddress === null) {
            return response()->json(['error' => 'Invalid address format.'], 400);
        }
        if (! $this->ownsCivicAddress($safeAddress)) {
            Log::warning('permapinpic refused: not the user\'s civic address (user: '.$uid.')');

            return response()->json(['error' => 'Uploads must use your own civic address.'], 403);
        }

        // --- SECURITY: Validate the base64 image data (extension, MIME, size, PHP code) ---
        $validation = AppHelper::validateBase64Image(is_string($dataPic) ? $dataPic : '');
        if (! $validation['valid']) {
            Log::warning('permapinpic upload rejected: '.$validation['error'].' (user: '.$uid.')');

            return response()->json(['error' => $validation['error']], 422);
        }

        $safeExtension = $validation['extension'];
        $decodedData = $validation['data'];

        $file_path = './assets/citizen/'.$safeAddress.'/';
        if (! file_exists($file_path)) {
            mkdir($file_path, 0755, true);
        }

        // --- SECURITY: Write .htaccess to prevent PHP execution in upload dir ---
        AppHelper::writeUploadHtaccess($file_path);

        // Use validated extension, not user-supplied one
        $file_path = './assets/citizen/'.$safeAddress.'/profile_pic.'.$safeExtension;

        file_put_contents($file_path, $decodedData);
        $hash = AppHelper::upload($file_path, config('blockchain.ipfs.api_url').'/api/v0/add?pin=true');

        $citcache = Citizen::where('userid', '=', $uid)->first();
        if (is_null($citcache)) {
            $citcache = new Citizen;
        }
        $citcache->userid = $uid;
        $citcache->avatar_link = config('blockchain.ipfs.gateway_url').$hash;
        $citcache->save();

        return response()->json(['Hash' => $hash], 200);
    }

    /**
     * Internal
     *
     * @ignore
     *
     * @hideFromAPIDocumentation
     */
    public function permapinvideo(Request $request)
    {
        $uid = Auth::user()->id;
        $hash = '';
        $dataPic = $request->input('file');
        $type = $request->input('type');
        $public_address = $request->input('address');

        // --- SECURITY: Sanitize the public_address to prevent directory traversal ---
        $safeAddress = AppHelper::sanitizeMarsAddress($public_address);
        if ($safeAddress === null) {
            return response()->json(['error' => 'Invalid address format.'], 400);
        }
        if (! $this->ownsCivicAddress($safeAddress)) {
            Log::warning('permapinvideo refused: not the user\'s civic address (user: '.$uid.')');

            return response()->json(['error' => 'Uploads must use your own civic address.'], 403);
        }

        if ($request->hasFile('file')) {
            // --- SECURITY: Validate the uploaded file (extension, MIME, size, PHP code) ---
            $uploadedFile = $request->file('file');
            $validation = AppHelper::validateUploadedFile($uploadedFile, [
                'webm' => ['video/webm', 'audio/webm'],
            ]);
            if (! $validation['valid']) {
                Log::warning('permapinvideo upload rejected: '.$validation['error'].' (user: '.$uid.')');

                return response()->json(['error' => $validation['error']], 422);
            }

            $file_path = './assets/citizen/'.$safeAddress.'/';
            if (! file_exists($file_path)) {
                mkdir($file_path, 0755, true);
            }

            // --- SECURITY: Write .htaccess to prevent PHP execution in upload dir ---
            AppHelper::writeUploadHtaccess($file_path);

            $file_path = './assets/citizen/'.$safeAddress.'/';
            $request->file('file')->move($file_path, 'profile_video.webm');
            $file_path = $file_path.'profile_video.webm';
            $hash = AppHelper::upload($file_path, config('blockchain.ipfs.api_url').'/api/v0/add?pin=true');

            $citcache = Citizen::where('userid', '=', $uid)->first();
            if (is_null($citcache)) {
                $citcache = new Citizen;
            }
            $citcache->userid = $uid;
            $citcache->liveness_link = config('blockchain.ipfs.gateway_url').$hash;
            $citcache->save();

            return response()->json(['Hash' => $hash], 200);
        }

        return response()->json(['error' => 'No file uploaded.'], 400);
    }

    /**
     * Internal
     *
     * @hideFromAPIDocumentation
     */
    public function permapinlog(Request $request)
    {
        $public_address = $request->input('address');
        $title = $request->input('title');
        $entry = $request->input('entry');
        $uid = Auth::user()->id;

        // --- SECURITY: Sanitize the public_address to prevent directory traversal ---
        $safeAddress = AppHelper::sanitizeMarsAddress($public_address);
        if ($safeAddress === null) {
            return response()->json(['error' => 'Invalid address format.'], 400);
        }
        if (! $this->ownsCivicAddress($safeAddress)) {
            Log::warning('permapinlog refused: not the user\'s civic address (user: '.$uid.')');

            return response()->json(['error' => 'Uploads must use your own civic address.'], 403);
        }

        // --- SECURITY: Sanitize title for use in path (md5 hash is safe, but validate title exists) ---
        if (empty($title) || ! is_string($title) || (! is_null($entry) && ! is_string($entry))) {
            return response()->json(['error' => 'Title is required.'], 400);
        }

        // --- SECURITY: Check the content and the files before anything is
        // written: a refused entry leaves no directory behind. ---
        $logContent = $title."\n\n".$entry;
        if (AppHelper::containsPhpCode($logContent)) {
            Log::warning('permapinlog rejected: content contains PHP code (user: '.$uid.')');

            return response()->json(['error' => 'Content contains potentially dangerous code.'], 422);
        }

        // --- SECURITY: Check content size (max 5MB) ---
        if (strlen($logContent) > 5242880) {
            return response()->json(['error' => 'Content exceeds maximum size of 5MB.'], 422);
        }

        $accepted = [];
        $files = $request->file('filenames');
        if ($files && is_array($files)) {
            foreach ($files as $f) {
                // --- SECURITY: Validate each uploaded file ---
                $validation = AppHelper::validateUploadedFile($f);
                if (! $validation['valid']) {
                    Log::warning('permapinlog file rejected: '.$validation['error'].' (user: '.$uid.')');

                    // Skip invalid files but continue processing valid ones
                    continue;
                }

                $name = $f->hashName(); // Generates a unique, random name...

                // --- SECURITY: Ensure the generated filename does not have a dangerous extension ---
                $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                if (AppHelper::isExtensionBlocked($ext)) {
                    Log::warning('permapinlog blocked dangerous file extension: '.$ext.' (user: '.$uid.')');

                    continue;
                }
                $accepted[] = [$f, $name];
            }
        }

        $file_path = './assets/citizen/'.$safeAddress.'/logbook/'.md5($title);

        if (! file_exists($file_path)) {
            mkdir($file_path, 0755, true); // More secure permissions
        }

        // --- SECURITY: Write .htaccess to prevent PHP execution in upload dir ---
        AppHelper::writeUploadHtaccess($file_path);

        $file = $file_path.'/log.markdown';
        file_put_contents($file, $logContent);

        foreach ($accepted as [$f, $name]) {
            $f->move($file_path, $name);
        }

        try {
            $hash = AppHelper::uploadFolder($file_path, config('blockchain.ipfs.api_url').'/api/v0/add?pin=true&recursive=true&wrap-with-directory=true&quieter'); // Example: use a config value or env variable
            AppHelper::insertPublicationCache($uid, $file_path, $hash, $title);
        } catch (\Exception $e) {
            // Handle error; possibly log it and return a user-friendly message
            return response()->json(['error' => $e->getMessage()], 500);
        }

        return response()->json(['Hash' => $hash, 'Path' => $file_path], 200)
            ->header('Content-Type', 'application/json;');
    }

    /**
     * Unpin one of the user's own logbook publications. Only a publication
     * recorded for this user can be removed, and its content stays pinned
     * while any other user's publication still refers to it.
     */
    public function removepinlog(Request $request)
    {
        $cid = $request->input('cid'); // The CID to unpin

        if (! $cid || ! is_string($cid)) {
            return response()->json(['error' => 'CID is required'], 400);
        }

        // Validate CID format to prevent injection into the IPFS API URL
        if (! AppHelper::isValidCID($cid)) {
            return response()->json(['error' => 'Invalid CID format'], 400);
        }

        $uid = Auth::user()->id;
        $publication = Publication::where('ipfs_hash', $cid)->where('userid', $uid)->first();
        if (! $publication) {
            Log::warning('removelog refused: no publication of this user', ['user' => $uid, 'cid' => $cid]);

            return response()->json(['error' => 'Publication not found.'], 404);
        }

        $sharedWithOthers = Publication::where('ipfs_hash', $cid)->where('userid', '!=', $uid)->exists();
        if (! $sharedWithOthers) {
            $ipfsApiUrl = config('blockchain.ipfs.api_url').'/api/v0/pin/rm?arg='.urlencode($cid).'&recursive=true';
            try {
                $response = Http::timeout(30)->post($ipfsApiUrl);
                // Content that is no longer pinned is as good as unpinned.
                if (! $response->successful() && ! str_contains((string) $response->json('Message'), 'not pinned')) {
                    Log::warning('removelog: IPFS refused to unpin', ['user' => $uid, 'cid' => $cid, 'status' => $response->status()]);

                    return response()->json(['error' => 'Failed to unpin the publication. Please try again later.'], 502);
                }
            } catch (\Throwable $e) {
                report($e);

                return response()->json(['error' => 'Failed to unpin the publication. Please try again later.'], 502);
            }
        }

        Publication::where('ipfs_hash', $cid)->where('userid', $uid)->delete();

        return response()->json(['message' => "Successfully unpinned CID: $cid"], 200)
            ->header('Content-Type', 'application/json;');
    }

    /**
     * Handles JSON storage and pinning to a distributed file system.
     *
     * @hideFromAPIDocumentation
     */
    public function permapinjson(Request $request)
    {
        $public_address = $request->input('address');
        $type = $request->input('type');
        $json = $request->input('payload');
        $uid = Auth::user()->id;

        // --- SECURITY: Sanitize the public_address to prevent directory traversal ---
        $safeAddress = AppHelper::sanitizeMarsAddress($public_address);
        if ($safeAddress === null) {
            return response()->json(['error' => 'Invalid address format.'], 400);
        }
        if (! $this->ownsCivicAddress($safeAddress)) {
            Log::warning('permapinjson refused: not the user\'s civic address (user: '.$uid.')');

            return response()->json(['error' => 'Uploads must use your own civic address.'], 403);
        }

        // --- SECURITY: Sanitize the type parameter to prevent path traversal ---
        $safeType = is_string($type) ? AppHelper::sanitizePathSegment($type) : null;
        if ($safeType === null) {
            return response()->json(['error' => 'Invalid type format.'], 400);
        }
        if (! is_string($json)) {
            return response()->json(['error' => 'Invalid JSON payload.'], 422);
        }

        // --- SECURITY: Check file size (max 5MB) ---
        if (strlen($json) > 5242880) {
            return response()->json(['error' => 'Payload exceeds maximum size of 5MB.'], 422);
        }

        // --- SECURITY: Reject payloads containing PHP code ---
        if (AppHelper::containsPhpCode($json)) {
            Log::warning('permapinjson rejected: payload contains PHP code');

            return response()->json(['error' => 'Payload contains potentially dangerous content.'], 422);
        }

        // --- SECURITY: Validate that payload is valid JSON ---
        $decodedJson = json_decode($json);
        if ($json !== '' && json_last_error() !== JSON_ERROR_NONE) {
            return response()->json(['error' => 'Invalid JSON payload.'], 422);
        }

        $projectRoot = config('app.project_root', base_path());
        $base_path = $projectRoot.'/assets/citizen/'.$safeAddress;

        // Check and create the directory if it doesn't exist
        Log::info($base_path);
        clearstatcache();
        if (! is_dir($base_path)) {
            Log::info('Trying to create directory: '.$base_path);
            if (! mkdir($base_path, 0755, true)) {
                Log::error('Failed to create directory: '.$base_path);

                return response()->json(['error' => 'Failed to create directory. Check permissions.'], 500);
            }
            Log::info('Directory created: '.$base_path);
        }

        // Check if the directory is writable, regardless of whether it was just created or already existed
        if (! is_writable($base_path)) {
            Log::error('Directory not writable: '.$base_path);

            return response()->json(['error' => 'Directory is not writable. Check permissions.'], 500);
        }

        // --- SECURITY: Write .htaccess to prevent PHP execution in upload dir ---
        AppHelper::writeUploadHtaccess($base_path);

        $file_path = $base_path.'/'.$safeType.'.json';

        // Attempt to write the JSON data to the file
        if (file_put_contents($file_path, $json) === false) {
            return response()->json(['error' => 'Failed to write to file.'], 500);
        }

        try {
            Log::info('PermaJson: '.$file_path);

            // Check if the type contains the word 'log'
            if (strpos($safeType, 'log') !== false) {
                // The type contains 'log', use uploadFolder
                $apiResponse = AppHelper::uploadFolder($file_path, config('blockchain.ipfs.api_url').'/api/v0/add?pin=true&recursive=true&wrap-with-directory=true&quieter');
            } else {
                // The type does not contain 'log', use upload
                $apiResponse = AppHelper::upload($file_path, config('blockchain.ipfs.api_url').'/api/v0/add?pin=true');
            }

            if (is_string($apiResponse)) {
                $formattedResponse = ['Hash' => $apiResponse];
            } else {
                Log::error('Upload error: Formatting');

                return response()->json(['error' => 'formatting error'], 500);
            }

            return response()->json($formattedResponse, 200)->header('Content-Type', 'application/json;');
        } catch (\Exception $e) {
            // Handle exceptions during the upload and pinning process
            Log::error('Upload error: '.$e->getMessage());

            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Internal
     *
     * @hideFromAPIDocumentation
     */
    public function setfeed(Request $request)
    {
        $uid = Auth::user()->id;
        $txid = $request->input('txid');
        // The join page sends the kind of record as `tag`, the other pages as `type`.
        $action_tag = $request->input('type') ?? $request->input('tag');
        $public_address = $request->input('address');
        $message = $request->input('message');

        // The browser reports a civic record it has just broadcast. Nothing is
        // written to the feed here, and no status is granted: the chain
        // tracker records the transaction, and applies its rules, once it is
        // mined. This only remembers, for the user's own pages, that it is
        // on its way. It accepts the records the site itself publishes, and
        // only from the user's own addresses.
        if (! in_array($action_tag, ['GP', 'SP', 'ED', 'LB', 'PR'], true)) {
            return response()->json(['error' => 'Unknown record type.'], 422);
        }
        if (! is_string($txid) || ! preg_match('/^[0-9a-f]{64}$/', $txid)) {
            return response()->json(['error' => 'Invalid transaction ID.'], 422);
        }
        if (! is_string($public_address) || ! in_array($public_address, $this->ownAddresses($uid), true)) {
            return response()->json(['error' => 'Records must use your own address.'], 403);
        }
        if ($action_tag === 'GP' && ! CivicWallet::where('user_id', $uid)->where('public_addr', $public_address)->exists()) {
            return response()->json(['error' => 'An application must be signed with your civic address.'], 422);
        }

        PendingCivicRecords::remember($uid, $action_tag, $txid, $action_tag === 'ED' && is_string($message) ? $message : null);

        $profile = Profile::where('userid', '=', $uid)->first();
        if ($profile && $action_tag === 'GP' && ! $profile->general_public) {
            // An application on its way. Membership of the general public is
            // granted by the chain tracker when the transaction is mined.
            $profile->has_application = 1;
            $profile->save();
        }

        return response()->json(['Hash' => $txid, 'status' => 'pending'], 200);
    }

    /**
     * Whether the address is the signed-in user's own civic address. Website
     * uploads are stored under public/assets/citizen/<address>/ and set the
     * user's avatar and liveness links, so they take no one else's address
     * (as ContentApiController::ownedAddress for the app).
     */
    private function ownsCivicAddress(string $address): bool
    {
        $user = Auth::user();

        return $user && $user->status !== 'inactive'
            && CivicWallet::where('user_id', $user->id)->where('public_addr', $address)->exists();
    }

    /**
     * Every address the account holds: civic, web wallets, and the address on
     * its citizen record.
     *
     * @return string[]
     */
    private function ownAddresses(int $uid): array
    {
        return array_values(array_unique(array_filter(array_merge(
            CivicWallet::where('user_id', $uid)->pluck('public_addr')->all(),
            HDWallet::where('user_id', $uid)->pluck('public_addr')->all(),
            Citizen::where('userid', $uid)->pluck('public_address')->all(),
        ), fn ($address) => is_string($address) && $address !== '')));
    }

    /**
     * Internal
     *
     * @hideFromAPIDocumentation
     */
    public function getBalance($address)
    {
        $balance = AppHelper::getMarscoinBalance($address);

        return response()->json(['balance' => $balance], 200);
    }

    /**
     * Internal
     *
     * @hideFromAPIDocumentation
     */
    public function dismissAlert(Request $request)
    {
        $alertType = $request->input('alertType');

        // Only allow known alert types to prevent session key injection
        $allowedAlerts = ['wallet_alert', 'citizen_alert', 'onboarding_alert', 'backup_alert', 'endorsement_alert'];
        if (! in_array($alertType, $allowedAlerts, true)) {
            return response()->json(['error' => 'Invalid alert type.'], 400);
        }

        session()->put($alertType, true);

        return response()->json(['success' => true]);
    }

    /**
     * Internal
     *
     * @hideFromAPIDocumentation
     */
    public function getPrice(Request $request)
    {
        $price = AppHelper::getMarscoinPrice();

        return response()->json(['mars_price' => $price], 200);
    }

    /**
     * Internal
     *
     * @hideFromAPIDocumentation
     */
    public function getTransactions(Request $request)
    {
        $address = $request->input('address');

        // Validate Marscoin address to prevent URL injection
        if (! $address || ! AppHelper::isValidMarscoinAddress($address)) {
            return response()->json(['error' => 'Invalid Marscoin address.'], 400);
        }

        $json = AppHelper::file_get_contents_curl(config('blockchain.explorer.fallback_url').'/api/txs/?address='.urlencode($address));

        return response($json)->header('Content-Type', 'application/json');
    }

    /**
     * Internal
     *
     * @hideFromAPIDocumentation
     */
    public function setfullname(Request $request)
    {
        $uid = Auth::user()->id;
        // The citizen record holds at most 50 characters for each name.
        $names = Validator::make($request->only('firstname', 'lastname'), [
            'firstname' => ['required', 'string', 'max:50', 'regex:/^[^\p{Cc}]+$/u'],
            'lastname' => ['required', 'string', 'max:50', 'regex:/^[^\p{Cc}]+$/u'],
        ]);
        if ($names->fails()) {
            return response()->json(['error' => 'First and last name are required, at most 50 characters each.'], 400);
        }
        $firstname = trim($request->input('firstname'));
        $lastname = trim($request->input('lastname'));

        $fullname = $firstname.' '.$lastname;

        $citcache = Citizen::where('userid', '=', $uid)->first();
        if (is_null($citcache)) {
            $citcache = new Citizen;
        }

        $citcache->userid = $uid;
        $citcache->firstname = $firstname;
        $citcache->lastname = $lastname;
        $citcache->save();

        $user = User::where('id', '=', $uid)->first();
        if ($user) {
            $user->fullname = $fullname;
            $user->save();
        }

        return response()->json(['success' => true]);
    }

    /**
     * @hideFromAPIDocumentation
     */
    public function cacheonboarding(Request $request)
    {
        $uid = Auth::user()->id;
        // As long as the citizen record's columns allow.
        $fields = Validator::make($request->only('shortbio', 'displayname'), [
            'shortbio' => ['nullable', 'string', 'max:800'],
            'displayname' => ['nullable', 'string', 'max:50', 'regex:/^[^\p{Cc}]*$/u'],
        ]);
        if ($fields->fails()) {
            return response()->json(['error' => 'The display name can be at most 50 characters and the short bio at most 800.'], 422);
        }
        $shortbio = $request->input('shortbio');
        $displayname = $request->input('displayname');

        $citcache = Citizen::where('userid', '=', $uid)->first();
        if (is_null($citcache)) {
            $citcache = new Citizen;
        }

        // The address on a citizen record is never taken from the browser:
        // the chain tracker resolves who signed a record through it. It is
        // set from the civic address when the application is mined.
        $citcache->userid = $uid;
        $citcache->shortbio = $shortbio;
        $citcache->displayname = $displayname;
        $citcache->save();

        return response()->json(['success' => true]);
    }

    /**
     * A citizen flags an applicant's picture or video as unusable: the link
     * is cleared so the applicant uploads it again, and the rejection is
     * posted in the forum. Only for applicants, never an existing citizen,
     * and never one's own application.
     */
    public function rejectApplication(Request $request)
    {
        $user = Auth::user();
        $reporter = Citizen::where('userid', '=', $user->id)->first();

        $rejectionReasons = [
            'avatar_link' => 'Missing Personal Image',
            'liveness_link' => 'Incomplete Video',
            'duplicate' => 'Duplicate Entry',
        ];

        if ($user->status === 'inactive' || ! $this->isCitizen((int) $user->id)) {
            return response()->json(['error' => 'Unauthorized access.'], 403);
        }

        $applicantUserId = $request->input('applicantUserId');
        $fieldToUpdate = $request->input('field');

        // Validate the field to update
        if (! in_array($fieldToUpdate, ['avatar_link', 'liveness_link'], true)) {
            return response()->json(['error' => 'Invalid field specified.'], 400);
        }
        if (! is_scalar($applicantUserId) || ! ctype_digit((string) $applicantUserId)) {
            return response()->json(['error' => 'Invalid applicant.'], 400);
        }
        $applicantUserId = (int) $applicantUserId;

        // Only an open application: someone who applied and is not (yet) a citizen.
        $applicantProfile = Profile::where('userid', $applicantUserId)->first();
        $applicant = Citizen::where('userid', '=', $applicantUserId)->first();
        if ($applicantUserId === (int) $user->id || ! $applicantProfile || (int) $applicantProfile->has_application !== 1
            || ! $applicant || $this->isCitizen($applicantUserId)) {
            Log::warning('Application rejection refused: not an open application', ['reporter' => $user->id, 'target' => $applicantUserId, 'field' => $fieldToUpdate]);

            return response()->json(['error' => 'Only an open application can be rejected.'], 403);
        }

        // Update the citizen table, setting the specified field to NULL for the applicant
        Citizen::where('userid', $applicantUserId)->update([$fieldToUpdate => null]);

        $applicantAddress = $applicant->public_address ?: 'Unknown';
        Log::warning('Application rejected', ['reporter' => $user->id, 'applicant' => $applicantUserId, 'field' => $fieldToUpdate]);

        $content = "The application of {$applicantAddress} has been rejected due to ".$rejectionReasons[$fieldToUpdate].'.';

        $fullname = $reporter ? ($reporter->firstname.' '.$reporter->lastname) : $user->fullname;
        Post::create([
            'thread_id' => 27,
            'author_id' => $user->id,
            'content' => $content,
            'authorName' => $fullname,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => 'Application has been rejected and recorded.']);
    }

    /**
     * A citizen as the chain tracker counts them: a mined citizenship
     * record, or the profile flag the tracker sets.
     */
    private function isCitizen(int $userId): bool
    {
        return Feed::where('userid', $userId)->where('tag', 'CT')->whereNotNull('mined')->exists()
            || (int) Profile::where('userid', $userId)->value('citizen') === 1;
    }

    /**
     * @hideFromAPIDocumentation
     */
    /**
     * Proxy for price.marscoin.org - avoids Cloudflare CSP
     */
    public function marsPrice()
    {
        try {
            $response = Http::timeout(5)->get(config('blockchain.price.marscoin_url'));
            if ($response->successful()) {
                return response($response->body())->header('Content-Type', 'application/json');
            }
        } catch (\Exception $e) {
        }

        return response()->json(['error' => 'Price unavailable'], 500);
    }

    /** The most sender addresses one UTXO request may name. */
    private const MAX_UTXO_ADDRESSES = 100;

    /**
     * UTXO selection for a send: the outputs of the user's addresses that
     * cover the amount. Scans the UTXO set on the node, so it is limited
     * (see RouteServiceProvider) and takes only well-formed addresses.
     */
    public function marsUtxoMulti(Request $request)
    {
        $receiver = $request->input('receiver_address');
        $amount = $request->input('amount');
        $addresses = $request->input('addresses', []);
        $xpub = $request->input('xpub');

        if (! is_string($receiver) || ! AppHelper::isValidMarscoinAddress($receiver)) {
            return response()->json(['error' => 'Missing or invalid receiver_address'], 400);
        }
        if (! is_numeric($amount) || (float) $amount <= 0 || (float) $amount > 1e10) {
            return response()->json(['error' => 'Missing or invalid amount'], 400);
        }
        if (! is_array($addresses) || count($addresses) > self::MAX_UTXO_ADDRESSES) {
            return response()->json(['error' => 'At most '.self::MAX_UTXO_ADDRESSES.' sender addresses'], 400);
        }
        $addresses = array_values(array_unique($addresses, SORT_REGULAR));
        foreach ($addresses as $address) {
            if (! is_string($address) || ! AppHelper::isValidMarscoinAddress($address)) {
                return response()->json(['error' => 'Invalid sender address'], 400);
            }
        }
        if ($xpub !== null && (! is_string($xpub) || ! preg_match('/^[1-9A-HJ-NP-Za-km-z]{100,120}$/', $xpub))) {
            return response()->json(['error' => 'Invalid xpub'], 400);
        }

        try {
            // Direct RPC — pass all discovered addresses for multi-UTXO selection
            if (! empty($addresses)) {
                $result = app(\App\Services\BlockchainRpc::class)->getUtxosForTx($addresses, (float) $amount, $receiver);

                return response()->json($result);
            }

            // Fallback: Pebas with xpub
            if ($xpub) {
                $response = Http::timeout(15)->get(config('blockchain.pebas.url').'/api/mars/utxo-multi', [
                    'xpub' => $xpub, 'receiver_address' => $receiver, 'amount' => (string) $amount,
                ]);
                if ($response->successful()) {
                    return response($response->body())->header('Content-Type', 'application/json');
                }
            }

            return response()->json(['error' => 'No sender address or xpub'], 400);
        } catch (\Throwable $e) {
            Log::warning('UTXO selection failed', ['user' => Auth::id(), 'error' => $e->getMessage()]);

            return response()->json(['error' => 'UTXO selection failed. Please try again.'], 500);
        }
    }

    public function marsTxHistory(Request $request)
    {
        $address = $request->input('address');
        if (! is_string($address) || ! AppHelper::isValidMarscoinAddress($address)) {
            return response()->json(['error' => 'Invalid address'], 400);
        }

        // Try Pebas first (has full Electrum history)
        try {
            $response = Http::timeout(5)
                ->get(config('blockchain.pebas.url').'/api/mars/txhistory/', ['address' => $address]);
            if ($response->successful()) {
                $data = $response->json();
                if (! isset($data['error'])) {
                    return response()->json($data);
                }
            }
        } catch (\Exception $e) {
        }

        // Fallback: marscoind scantxoutset + getrawtransaction (txindex=1)
        try {
            $cli = config('blockchain.rpc.cli_path');
            $dataDir = config('blockchain.rpc.data_dir');
            $descriptors = json_encode(['addr('.$address.')']);

            $result = Process::timeout(30)->run([
                $cli, '-datadir='.$dataDir, 'scantxoutset', 'start', $descriptors,
            ]);

            if (! $result->successful()) {
                return response()->json(['error' => 'Transaction history unavailable'], 500);
            }

            $scan = json_decode($result->output(), true);
            $utxos = $scan['unspents'] ?? [];
            $transactions = [];

            foreach (array_slice($utxos, 0, 50) as $utxo) {
                try {
                    $txResult = Process::timeout(10)->run([
                        $cli, '-datadir='.$dataDir, 'getrawtransaction', $utxo['txid'], '1',
                    ]);
                    if ($txResult->successful()) {
                        $tx = json_decode($txResult->output(), true);
                        $transactions[] = [
                            'txid' => $utxo['txid'],
                            'amount' => $utxo['amount'],
                            'confirmations' => $utxo['confirmations'] ?? 0,
                            'height' => $utxo['height'] ?? null,
                            'time' => $tx['time'] ?? null,
                            'blocktime' => $tx['blocktime'] ?? null,
                        ];
                    }
                } catch (\Exception $e) {
                    continue;
                }
            }

            return response()->json([
                'address' => $address,
                'balance' => $scan['total_amount'] ?? 0,
                'txs' => $transactions,
                'source' => 'marscoind',
            ]);
        } catch (\Throwable $e) {
            Log::warning('Transaction history failed', ['user' => Auth::id(), 'error' => $e->getMessage()]);

            return response()->json(['error' => 'Transaction history unavailable'], 500);
        }
    }

    public function closewallet(Request $request)
    {
        $uid = Auth::user()->id;
        $profile = Profile::where('userid', '=', $uid)->first();
        if ($profile) {
            $profile->wallet_open = 0;
            $profile->save();
        }

        return response()->json(['success' => true]);
    }

    /**
     * @hideFromAPIDocumentation
     */
    /**
     * Called after HD discovery finds an address matching the user's civic wallet.
     * Links the HD session to the civic wallet so civic-only features are accessible.
     */
    /**
     * Proxy for pebas HD discovery - avoids CSP issues with Cloudflare
     */
    public function discoverAddresses(Request $request)
    {
        $xpub = $request->input('xpub');
        $gapLimit = $request->input('gap_limit', 20);

        if (! $xpub) {
            return response()->json(['error' => 'xpub required'], 400);
        }

        try {
            $response = Http::timeout(30)
                ->get(config('blockchain.pebas.url').'/api/mars/discover', [
                    'xpub' => $xpub,
                    'gap_limit' => $gapLimit,
                ]);

            return response()->json($response->json());
        } catch (\Exception $e) {
            return response()->json(['error' => 'Discovery failed: '.$e->getMessage()], 500);
        }
    }

    public function linkCivicWallet(Request $request)
    {
        $uid = Auth::user()->id;
        $address = $request->input('address');

        if (! $address || ! AppHelper::isValidMarscoinAddress($address)) {
            return response()->json(['error' => 'Invalid address'], 400);
        }

        $civicWallet = CivicWallet::where('user_id', $uid)
            ->where('public_addr', $address)
            ->first();

        if (! $civicWallet) {
            return response()->json(['error' => 'No matching civic wallet found'], 404);
        }

        $profile = Profile::where('userid', $uid)->first();
        if ($profile) {
            $profile->civic_wallet_open = $civicWallet->id;
            $profile->save();
            Log::info("Civic wallet linked for user {$uid}: {$address}");
        }

        return response()->json([
            'success' => true,
            'civic_wallet_id' => $civicWallet->id,
            'address' => $address,
        ]);
    }

    public function renameWallet(Request $request)
    {
        $request->validate([
            'hdwallet_id' => 'required',
            'new_name' => 'required|string|max:500',
        ]);

        $wallet = HDWallet::where('id', $request->hdwallet_id)
            ->where('user_id', Auth::id())
            ->firstOrFail();
        $wallet->wallet_type = $request->new_name;
        $wallet->save();

        return response()->json(['success' => 'Wallet renamed successfully']);
    }

    /**
     * @hideFromAPIDocumentation
     */
    public function cacheproposal(Request $request)
    {
        $uid = Auth::user()->id;
        $txid = $request->input('txid');
        $public_address = $request->input('address');
        $embedded_link = $request->input('embedded_link');
        $json = $request->input('message');
        $data = json_decode($json);

        if (! $data || ! isset($data->data)) {
            return response()->json(['error' => 'Invalid message payload.'], 400);
        }

        $citcache = Citizen::where('userid', '=', $uid)->first();

        // The page sends the gateway link; the record is stored in that form
        // everywhere (ballot rooms and vote records derive the CID from it).
        $cid = AppHelper::cidFromLink($embedded_link ?? '');
        if ($cid === null) {
            return response()->json(['error' => 'Invalid IPFS hash'], 400);
        }
        $embedded_link = 'https://ipfs.marscoin.org/ipfs/'.$cid;

        if (! is_string($txid) || ! preg_match('/^[0-9a-f]{64}$/', $txid)) {
            return response()->json(['error' => 'Invalid transaction ID'], 400);
        }

        // Recording is repeatable: a retry, or the chain tracker having seen
        // the transaction first, must not create a second proposal.
        $existing = Proposal::where('txid', $txid)->orWhere('ipfs_hash', $embedded_link)->first();
        if ($existing) {
            return response()->json(['Proposal' => $existing->id, 'Discussion' => $existing->discussion], 200);
        }

        // A proposal is recorded ahead of its block only when the node knows
        // the transaction (in its mempool or on chain), it carries this
        // proposal, and it is signed by the user's civic address, which is
        // not retired. (Web wallet addresses can be imported without proof
        // of the key, so they do not count here.) The chain tracker confirms
        // it when mined, and creates it itself if this step was refused.
        $civic = CivicWallet::where('user_id', $uid)->pluck('public_addr')->all();
        if (! is_string($public_address) || ! in_array($public_address, $civic, true) || RetiredAddress::isRetired($public_address)) {
            return response()->json(['error' => 'Proposals must be signed with your civic address.'], 403);
        }
        if (! app(CivicTransactionVerifier::class)->carries($txid, 'PR_'.$cid, [$public_address])) {
            return response()->json(['error' => 'The node does not know this proposal transaction. It will be recorded once it is mined.'], 422);
        }

        $category = $data->data->category ?? '';
        $tier = GovernanceTiers::categoryToTier($category);
        $tierConfig = GovernanceTiers::get($tier);

        $proposal = new Proposal;
        $proposal->user_id = $uid;
        $proposal->title = $data->data->title ?? '';
        $proposal->description = $data->data->description ?? '';
        $proposal->category = $category;
        $proposal->tier = $tier;
        $proposal->author = Auth::user()->fullname;
        $proposal->ipfs_hash = $embedded_link;
        $proposal->participation = $data->data->participation ?? $tierConfig['quorum_percent'];
        $proposal->threshold = $data->data->threshold ?? $tierConfig['threshold'];
        $proposal->duration = $data->data->duration ?? $tierConfig['duration_sols'];
        $proposal->expiration = $data->data->expiration ?? $tierConfig['sunset_sols'];
        $proposal->txid = $txid;
        $proposal->public_address = $public_address;
        $proposal->status = 'screening';

        // Calculate lifecycle timestamps
        $timestamps = GovernanceTiers::calculateTimestamps($tier);
        $proposal->screening_ends_at = $timestamps['screening_ends_at'];
        $proposal->voting_ends_at = $timestamps['voting_ends_at'];
        $proposal->timelock_ends_at = $timestamps['timelock_ends_at'];
        $proposal->sunset_at = $timestamps['sunset_at'];

        $proposal->save();

        // Commit to LegislationRepo
        try {
            $repo = new LegislationRepo;
            $gitHash = $repo->submitProposal(
                $proposal->id,
                $proposal->title,
                $proposal->description,
                $proposal->author,
                $tier,
                [
                    'participation' => $proposal->participation.'%',
                    'threshold' => $proposal->threshold.'%',
                    'duration' => $proposal->duration.' sols',
                    'expiration' => $proposal->expiration > 0 ? $proposal->expiration.' sols' : 'never',
                    'txid' => $txid,
                ]
            );
            $proposal->git_hash = $gitHash;
            $proposal->save();
        } catch (\Exception $e) {
            Log::warning('LegislationRepo commit failed: '.$e->getMessage());
        }
        $prop_id = $proposal->id;

        $authorName = $citcache ? ($citcache->firstname.' '.$citcache->lastname) : Auth::user()->fullname;

        $post = new Post;
        $post->thread_id = 2;
        $post->author_id = $uid;
        $post->content = $proposal->description;
        $post->authorName = $authorName;
        $post->save();

        $post_id = $post->id;

        $threads = new Thread;
        $threads->category_id = 2;
        $threads->author_id = $uid;
        $threads->title = $data->data->title ?? '';
        $threads->first_post_id = $post_id;
        $threads->proposal_id = $prop_id;
        $threads->save();

        $thd_id = $threads->id;

        Proposal::where('id', $prop_id)->update(['discussion' => $thd_id]);

        return response()->json(['Proposal' => $prop_id, 'Discussion' => $thd_id], 200);
    }

    /**
     * Broadcast a signed raw transaction via local marscoind.
     * No Pebas/Electrum dependency. The node's reason for refusing a
     * transaction (one line) goes back to the page, which explains mempool
     * conflicts; anything else is logged, not returned.
     */
    public function broadcastTx(Request $request)
    {
        $rawTx = $request->input('rawtx');
        if (! is_string($rawTx) || $rawTx === '' || strlen($rawTx) > 200000 || strlen($rawTx) % 2 !== 0 || ! ctype_xdigit($rawTx)) {
            return response()->json(['error' => 'rawtx must be a signed transaction in hex'], 400);
        }

        try {
            $result = app(\App\Services\BlockchainRpc::class)->broadcast($rawTx);
        } catch (\Throwable $e) {
            Log::warning('Broadcast failed', ['user' => Auth::id(), 'error' => $e->getMessage()]);

            return response()->json(['error' => 'Broadcast failed'], 500);
        }

        if (! empty($result['txid'])) {
            return response()->json(['txid' => $result['txid']]);
        }

        return response()->json(['error' => $this->nodeRejection((string) ($result['error'] ?? ''))], 500);
    }

    /**
     * The node's reason for refusing a transaction ("txn-mempool-conflict",
     * "min relay fee not met, ..."), without the CLI's "error code" lines.
     * Anything that looks like a connection or configuration problem, which
     * could name paths or hosts, becomes a plain "Broadcast failed".
     */
    private function nodeRejection(string $error): string
    {
        $lines = array_filter(array_map('trim', preg_split('/\R/', $error) ?: []),
            fn ($line) => $line !== '' && ! preg_match('/^error (code: -?\d+|message:)$/i', $line));
        $reason = implode(' ', $lines);
        if ($reason === '' || strlen($reason) > 200 || ! preg_match('/^[\x20-\x7E]+$/', $reason)
            || preg_match('#[/\\\\@]|rpc|credential|could not connect|datadir|\.conf|password|cookie#i', $reason)) {
            return 'Broadcast failed';
        }

        return $reason;
    }
}
