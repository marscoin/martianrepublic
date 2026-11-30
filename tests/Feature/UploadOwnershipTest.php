<?php

/**
 * Website uploads are stored under public/assets/citizen/<address>/ and set
 * the uploader's avatar and liveness links. They take only the user's own
 * civic address, are scanned whole for PHP, and are rate limited.
 */

use App\Includes\AppHelper;
use App\Models\Citizen;
use App\Models\CivicWallet;
use App\Models\HDWallet;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createWalletTables();
    $this->createCitizenTable();
    $this->createPublicationTable();
});

const VICTIM_ADDRESS = 'MVictimxxxxxxxxxxxxxxxxxxxxxxxxxxx';
const UPLOADER_ADDRESS = 'MUpxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx';
const PNG_1PX = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

function uploader(string $email, string $address, array $user = []): User
{
    $account = User::create(['fullname' => 'Uploader', 'email' => $email, 'password' => Hash::make('x')] + $user);
    CivicWallet::create(['user_id' => $account->id, 'wallet_type' => 'MARS', 'public_addr' => $address, 'encrypted_seed' => 'enc']);
    (new Citizen)->forceFill(['userid' => $account->id, 'public_address' => $address, 'avatar_link' => 'https://ipfs.marscoin.org/ipfs/original'])->save();

    return $account;
}

function victimFiles(): array
{
    return array_filter([
        base_path('assets/citizen/'.VICTIM_ADDRESS),
        public_path('assets/citizen/'.VICTIM_ADDRESS),
    ], 'file_exists');
}

test('no upload takes another citizen\'s address', function (string $route, Closure $body) {
    uploader('victim@example.com', VICTIM_ADDRESS);
    $mallory = uploader('mallory@example.com', UPLOADER_ADDRESS);

    $this->actingAsVerified($mallory)->post($route, $body(VICTIM_ADDRESS), ['Accept' => 'application/json'])
        ->assertForbidden()->assertJsonPath('error', 'Uploads must use your own civic address.');

    expect(victimFiles())->toBe([]);
    expect(Citizen::whereNotNull('liveness_link')->count())->toBe(0);
    expect(Citizen::where('public_address', VICTIM_ADDRESS)->value('avatar_link'))->toBe('https://ipfs.marscoin.org/ipfs/original');
})->with([
    'picture' => ['/api/permapinpic', fn ($a) => ['picture' => 'data:image/png;base64,'.PNG_1PX, 'address' => $a]],
    'video' => ['/api/permapinvideo', fn ($a) => ['file' => UploadedFile::fake()->create('v.webm', 4, 'video/webm'), 'address' => $a]],
    'logbook' => ['/api/permapinlog', fn ($a) => ['title' => 'Notes', 'entry' => 'Hello', 'address' => $a]],
    'json' => ['/api/permapinjson', fn ($a) => ['type' => 'data', 'payload' => '{"a":1}', 'address' => $a]],
]);

test('a web wallet address is not a civic address', function () {
    $user = uploader('user@example.com', UPLOADER_ADDRESS);
    HDWallet::create(['user_id' => $user->id, 'wallet_type' => 'MARS', 'public_addr' => VICTIM_ADDRESS, 'encrypted_seed' => 'enc']);

    $this->actingAsVerified($user)->postJson('/api/permapinjson', ['type' => 'data', 'payload' => '{}', 'address' => VICTIM_ADDRESS])->assertForbidden();
});

test('an inactive account cannot upload', function () {
    $user = uploader('user@example.com', UPLOADER_ADDRESS, ['status' => 'inactive']);

    $this->actingAsVerified($user)->postJson('/api/permapinjson', ['type' => 'data', 'payload' => '{}', 'address' => UPLOADER_ADDRESS])->assertForbidden();
});

test('a picture with PHP after its first 256 bytes is refused', function () {
    $user = uploader('user@example.com', UPLOADER_ADDRESS);
    $polyglot = base64_decode(PNG_1PX).str_repeat("\0", 300).'<?php system($_GET["c"]); ?>';

    // The own address passes; the content does not.
    $this->actingAsVerified($user)->postJson('/api/permapinpic', ['picture' => 'data:image/png;base64,'.base64_encode($polyglot), 'address' => UPLOADER_ADDRESS])
        ->assertStatus(422)->assertJsonPath('error', 'Image contains potentially dangerous content.');
    expect(file_exists(public_path('assets/citizen/'.UPLOADER_ADDRESS.'/profile_pic.png')))->toBeFalse();
    expect(file_exists(base_path('assets/citizen/'.UPLOADER_ADDRESS.'/profile_pic.png')))->toBeFalse();
});

test('a JSON record with PHP anywhere in it is refused', function () {
    $user = uploader('user@example.com', UPLOADER_ADDRESS);
    $payload = json_encode(['text' => str_repeat('x', 1000).'<?= `id` ?>']);

    $this->actingAsVerified($user)->postJson('/api/permapinjson', ['type' => 'data', 'payload' => $payload, 'address' => UPLOADER_ADDRESS])
        ->assertStatus(422);
});

test('uploads are rate limited per user', function () {
    $user = uploader('user@example.com', UPLOADER_ADDRESS);
    $bad = ['type' => 'data', 'payload' => '<?php', 'address' => UPLOADER_ADDRESS];

    for ($i = 0; $i < 10; $i++) {
        $this->actingAsVerified($user)->postJson('/api/permapinjson', $bad)->assertStatus(422);
    }
    $this->actingAsVerified($user)->postJson('/api/permapinjson', $bad)->assertStatus(429);
});

test('the PHP scan reads the whole content', function () {
    $noise = random_bytes(4096);
    $noise = str_ireplace(['<?php', '<?='], '', $noise);

    // Text: any opening tag, anywhere.
    expect(AppHelper::containsPhpCode(str_repeat('a', 5000).'<?php echo 1;'))->toBeTrue();
    expect(AppHelper::containsPhpCode(str_repeat('a', 5000).'<?= 1 ?>'))->toBeTrue();
    expect(AppHelper::containsPhpCode('{"ok": "<? not a tag"}'))->toBeFalse();

    // Binary: "<?php" anywhere, "<?=" where it starts code.
    expect(AppHelper::containsPhpCode($noise.'<?PhP '.$noise, true))->toBeTrue();
    expect(AppHelper::containsPhpCode($noise.'<?=`id`?>'.$noise, true))->toBeTrue();
    expect(AppHelper::containsPhpCode($noise.'<?=system($_GET[0]);', true))->toBeTrue();
    expect(AppHelper::containsPhpCode('<?='.$noise, true))->toBeTrue();
    // ...but not the three bytes turning up by chance in compressed data.
    expect(AppHelper::containsPhpCode($noise."<?=\x00\x91".$noise, true))->toBeFalse();
});

test('a refused logbook entry leaves no directory behind', function (string $entry) {
    $user = uploader('user@example.com', UPLOADER_ADDRESS);

    $this->actingAsVerified($user)->postJson('/api/permapinlog', ['title' => 'Notes', 'entry' => $entry, 'address' => UPLOADER_ADDRESS])
        ->assertStatus(422);

    expect(file_exists(base_path('assets/citizen/'.UPLOADER_ADDRESS)))->toBeFalse();
    expect(file_exists(public_path('assets/citizen/'.UPLOADER_ADDRESS)))->toBeFalse();
})->with([
    'PHP' => ['Hello <?php system($_GET[1]); ?>'],
    'too large' => [str_repeat('a', 5242881)],
]);
