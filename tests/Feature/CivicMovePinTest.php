<?php

use App\Includes\MarscoinECDSA;
use App\Models\CivicWallet;
use App\Models\User;
use App\Services\CivicMove\CivicMoveService;
use App\Services\CivicPinningService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createWalletTables();
    (require database_path('migrations/2026_03_31_000001_create_civic_wallet_migrations_table.php'))->up();
    $this->pinned = [];
    $pinned = &$this->pinned;
    $this->mock(CivicPinningService::class, function ($mock) use (&$pinned) {
        $mock->shouldReceive('pin')->andReturnUsing(function ($path) use (&$pinned) {
            $pinned[] = file_get_contents($path);

            return 'QmTestCid'.count($pinned);
        });
    });
});

/** A fresh test key. Never a real user's key. */
function pinKey(): MarscoinECDSA
{
    $key = new MarscoinECDSA;
    $key->generateRandomPrivateKey();

    return $key;
}

/** A civic identity on a test key, and the app's pinned JSON for a move to a second test key. */
function signedMove(array $override = [], bool $known = true): array
{
    $old = pinKey();
    $new = pinKey();
    if ($known) {
        $user = User::create(['fullname' => 'Ada Vance', 'email' => 'ada.'.uniqid().'@example.com', 'password' => Hash::make('x')]);
        CivicWallet::create(['user_id' => $user->id, 'wallet_type' => 'MARS', 'public_addr' => $old->getAddress(), 'encrypted_seed' => 'UNSET']);
    }
    $t = time();
    $message = CivicMoveService::message($old->getAddress(), $new->getAddress(), $t);
    $data = array_merge([
        'type' => 'civic-move',
        'version' => 1,
        'old' => $old->getAddress(),
        'new' => $new->getAddress(),
        't' => $t,
        'sig_old' => $old->signMessage($message, true),
        'sig_new' => $new->signMessage($message, true),
    ], $override);

    return ['data' => $data, 'payload' => json_encode(['data' => $data, 'meta' => ['hash' => 'x']])];
}

test('a move request signed by both addresses is pinned exactly as sent, without a sign-in', function () {
    $move = signedMove();
    $this->postJson('/api/civic/move/pin', ['payload' => $move['payload']])->assertOk()->assertJson(['Hash' => 'QmTestCid1']);
    expect($this->pinned)->toBe([$move['payload']]);
});

test('a retired old address can still be moved away from', function () {
    $move = signedMove();
    DB::table('civic_wallet_migrations')->insert([
        'user_id' => 1, 'old_address' => $move['data']['old'], 'new_address' => $move['data']['new'],
        'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->postJson('/api/civic/move/pin', ['payload' => $move['payload']])->assertOk();
});

test('a request with a wrong signature is refused and nothing is pinned', function () {
    $move = signedMove(['sig_new' => pinKey()->signMessage('something else', true)]);
    $this->postJson('/api/civic/move/pin', ['payload' => $move['payload']])->assertStatus(422);
    expect($this->pinned)->toBe([]);
});

test('an old address that is no civic identity is refused', function () {
    $move = signedMove([], false);
    $this->postJson('/api/civic/move/pin', ['payload' => $move['payload']])->assertStatus(422)
        ->assertJson(['error' => 'The old address is not a civic identity.']);
    expect($this->pinned)->toBe([]);
});

test('anything that is not a move request is refused', function () {
    foreach ([null, 'not json', json_encode(['data' => ['type' => 'endorsement']]), str_repeat('x', 5000)] as $payload) {
        $this->postJson('/api/civic/move/pin', ['payload' => $payload])->assertStatus(422);
    }
    $move = signedMove(['note' => str_repeat('n', 201)]);
    $this->postJson('/api/civic/move/pin', ['payload' => $move['payload']])->assertStatus(422);
    expect($this->pinned)->toBe([]);
});
