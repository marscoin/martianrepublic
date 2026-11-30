<?php

/**
 * php artisan civic:retire: addresses the chain tracker must ignore.
 */

use App\Includes\MarscoinECDSA;
use App\Models\CivicMove;
use App\Models\CivicWallet;
use App\Models\RetiredAddress;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createWalletTables();
    $this->createCitizenTable();
    foreach ([
        '2026_03_31_000001_create_civic_wallet_migrations_table.php',
        '2026_11_30_000001_create_civic_moves_table.php',
        '2026_11_30_000003_create_retired_addresses_table.php',
    ] as $file) {
        (require database_path('migrations/'.$file))->up();
    }
});

/** A fresh test address; never a real wallet. */
function retireAddress(): string
{
    $key = new MarscoinECDSA;
    $key->generateRandomPrivateKey();

    return $key->getAddress();
}

test('addresses are retired with their account and reason', function () {
    $user = User::create(['fullname' => 'Ada', 'email' => 'ada@example.com', 'password' => Hash::make('x')]);
    [$first, $second] = [retireAddress(), retireAddress()];

    $this->artisan('civic:retire', ['address' => [$first, $second], '--user' => $user->id, '--reason' => 'key exposed in the November theft'])
        ->expectsOutputToContain('Retired 2 address(es).')
        ->assertSuccessful();

    $row = RetiredAddress::where('address', $first)->first();
    expect($row->user_id)->toBe($user->id);
    expect($row->reason)->toBe('key exposed in the November theft');
    expect($row->retired_at)->not->toBeNull();
    expect(RetiredAddress::isRetired($second))->toBeTrue();
});

test('retiring twice keeps the first record', function () {
    $address = retireAddress();
    $this->artisan('civic:retire', ['address' => [$address], '--reason' => 'first'])->assertSuccessful();

    $this->artisan('civic:retire', ['address' => [$address], '--reason' => 'second'])
        ->expectsOutputToContain('already retired')
        ->expectsOutputToContain('Retired 0 address(es).')
        ->assertSuccessful();

    expect(RetiredAddress::count())->toBe(1);
    expect(RetiredAddress::first()->reason)->toBe('first');
});

test('nothing is retired when any address is invalid', function (string $invalid) {
    $valid = retireAddress();

    $this->artisan('civic:retire', ['address' => [$valid, $invalid]])
        ->expectsOutputToContain('Nothing was retired.')
        ->assertFailed();

    expect(RetiredAddress::count())->toBe(0);
})->with([
    'bad checksum' => fn () => substr($a = retireAddress(), 0, -1).($a[-1] === 'z' ? 'y' : 'z'),
    'a Bitcoin address' => '1BoatSLRHtKNngkdXEeobR76b53LETtpyT',
    'not an address' => 'M; DROP TABLE retired_addresses',
]);

test('an unknown account or an overlong reason retires nothing', function () {
    $this->artisan('civic:retire', ['address' => [retireAddress()], '--user' => 999])->assertFailed();
    $this->artisan('civic:retire', ['address' => [retireAddress()], '--user' => 'abc'])->assertFailed();
    $this->artisan('civic:retire', ['address' => [retireAddress()], '--reason' => str_repeat('x', 256)])->assertFailed();

    expect(RetiredAddress::count())->toBe(0);
});

test('an address or --list is required, not both', function () {
    $this->artisan('civic:retire')->assertFailed();
    $this->artisan('civic:retire', ['address' => [retireAddress()], '--list' => true])->assertFailed();
});

test('the operator is told when an address is an account\'s current civic address', function () {
    $user = User::create(['fullname' => 'Ada', 'email' => 'ada@example.com', 'password' => Hash::make('x')]);
    $address = retireAddress();
    CivicWallet::create(['user_id' => $user->id, 'wallet_type' => 'MARS', 'public_addr' => $address]);

    $this->artisan('civic:retire', ['address' => [$address]])
        ->expectsOutputToContain("current civic address of account {$user->id}")
        ->assertSuccessful();
});

test('--list shows listed addresses and the old addresses of confirmed moves', function () {
    $listed = retireAddress();
    $moved = retireAddress();
    $migrated = retireAddress();
    $open = retireAddress();
    RetiredAddress::create(['address' => $listed, 'reason' => 'key exposed', 'retired_at' => now()]);
    CivicMove::create(['user_id' => 7, 'old_address' => $moved, 'new_address' => retireAddress(), 'ref' => bin2hex(random_bytes(16)), 'status' => 'confirmed', 'confirmed_at' => now()]);
    CivicMove::create(['user_id' => 8, 'old_address' => $open, 'new_address' => retireAddress(), 'ref' => bin2hex(random_bytes(16)), 'status' => 'awaiting_email']);
    DB::table('civic_wallet_migrations')->insert(['user_id' => 9, 'old_address' => $migrated, 'new_address' => retireAddress(), 'status' => 'confirmed', 'confirmed_at' => now()]);

    $this->artisan('civic:retire', ['--list' => true])
        ->expectsOutputToContain($listed)
        ->expectsOutputToContain($moved)
        ->expectsOutputToContain($migrated)
        ->doesntExpectOutputToContain($open)
        ->expectsOutputToContain('3 retired address(es).')
        ->assertSuccessful();

    expect(RetiredAddress::isRetired($moved))->toBeTrue();
    expect(RetiredAddress::isRetired($migrated))->toBeTrue();
    expect(RetiredAddress::isRetired($open))->toBeFalse();
});

test('--list with nothing retired says so', function () {
    $this->artisan('civic:retire', ['--list' => true])->expectsOutputToContain('No address is retired.')->assertSuccessful();
});
