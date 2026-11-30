<?php

use App\Includes\MarscoinECDSA;
use App\Services\Claims\ClaimsNotice;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class)->beforeEach(function () {
    $this->claimsDir = sys_get_temp_dir().'/claims-test-'.bin2hex(random_bytes(6));
    config(['claims.notice_file' => $this->claimsDir.'/notice.json']);
})->afterEach(function () {
    array_map('unlink', glob($this->claimsDir.'/*') ?: []);
    @rmdir($this->claimsDir);
});

/** Fresh test addresses; never real wallets. */
function claimAddresses(int $count): array
{
    $addresses = [];
    for ($i = 0; $i < $count; $i++) {
        $key = new MarscoinECDSA;
        $key->generateRandomPrivateKey();
        $addresses[] = $key->getAddress();
    }

    return $addresses;
}

function writeNotice($test, mixed $data): void
{
    @mkdir($test->claimsDir, 0755, true);
    file_put_contents($test->claimsDir.'/notice.json', is_string($data) ? $data : json_encode($data));
}

function openNotice(array $addresses, array $override = []): array
{
    return array_merge([
        'open' => true, 'incident' => '2026-11', 'title' => 'Coins taken from this wallet can be claimed',
        'message' => 'Read how to file a claim.', 'url' => 'https://martianrepublic.org/claims', 'addresses' => $addresses,
    ], $override);
}

test('the notice is off by default', function () {
    $this->getJson('/api/claims/notice')->assertOk()->assertExactJson(['open' => false]);
});

test('an open notice is published with its addresses', function () {
    $addresses = claimAddresses(2);
    writeNotice($this, openNotice([$addresses[0], $addresses[1], $addresses[0]], ['extra' => 'not published']));

    $response = $this->getJson('/api/claims/notice')->assertOk();

    expect($response->json())->toBe([
        'open' => true, 'incident' => '2026-11', 'title' => 'Coins taken from this wallet can be claimed',
        'message' => 'Read how to file a claim.', 'url' => 'https://martianrepublic.org/claims', 'addresses' => $addresses,
    ]);
    expect($response->headers->get('Cache-Control'))->toContain('max-age=60');
});

test('a closed notice is off', function () {
    writeNotice($this, ['open' => false]);
    $this->getJson('/api/claims/notice')->assertExactJson(['open' => false]);
});

test('an invalid notice file is off and logged', function (mixed $data) {
    Log::spy();
    writeNotice($this, $data);

    $this->getJson('/api/claims/notice')->assertOk()->assertExactJson(['open' => false]);
    Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'Claims notice is off'));
})->with([
    'not json' => ['{"open": tru'],
    'open not a boolean' => fn () => openNotice(claimAddresses(1), ['open' => 'yes']),
    'link to another site' => fn () => openNotice(claimAddresses(1), ['url' => 'https://evil.example/claims']),
    'link that only looks right' => fn () => openNotice(claimAddresses(1), ['url' => 'https://martianrepublic.org.evil.example/']),
    'plain http link' => fn () => openNotice(claimAddresses(1), ['url' => 'http://martianrepublic.org/claims']),
    'title too long' => fn () => openNotice(claimAddresses(1), ['title' => str_repeat('x', 81)]),
    'message too long' => fn () => openNotice(claimAddresses(1), ['message' => str_repeat('x', 401)]),
    'bad incident' => fn () => openNotice(claimAddresses(1), ['incident' => 'November']),
    'invalid address' => fn () => openNotice([...claimAddresses(1), 'MNotARealAddressAtAll1234567890xyz']),
    'bitcoin address' => fn () => openNotice(['1BvBMSEYstWetqTFn5Au4m4GFg7xJaNVN2']),
    'no addresses' => fn () => openNotice([]),
    'too many addresses' => fn () => openNotice(array_fill(0, 5001, 'MLVcSocnecoZqXuk8Hy7DXvXHmnSwcBj4J')),
]);

test('the command opens and closes the notice', function () {
    $addresses = claimAddresses(3);
    $list = $this->claimsDir.'-list.txt';
    file_put_contents($list, "# theft inputs\n{$addresses[0]}\n\n{$addresses[1]}\n{$addresses[2]}\n{$addresses[0]}\n");

    $this->artisan('claims:notice', ['--open' => true, '--addresses' => $list])->assertSuccessful();
    $this->getJson('/api/claims/notice')->assertJsonPath('open', true)->assertJsonPath('addresses', $addresses)
        ->assertJsonPath('url', 'https://martianrepublic.org/claims')->assertJsonPath('incident', '2026-11');
    expect(decoct(fileperms($this->claimsDir.'/notice.json') & 0777))->toBe('644');

    $this->artisan('claims:notice', ['--close' => true])->assertSuccessful();
    $this->getJson('/api/claims/notice')->assertExactJson(['open' => false]);

    // Reopening keeps nothing from the closed file, so it needs the list again.
    $this->artisan('claims:notice', ['--open' => true])->assertFailed();
    $this->artisan('claims:notice', ['--open' => true, '--addresses' => $list, '--title' => 'Claim your coins'])->assertSuccessful();
    $this->getJson('/api/claims/notice')->assertJsonPath('title', 'Claim your coins');

    unlink($list);
});

test('the command refuses a bad list or bad text and writes nothing', function () {
    $list = $this->claimsDir.'-list.txt';
    file_put_contents($list, implode("\n", [...claimAddresses(1), 'not-an-address']));

    $this->artisan('claims:notice', ['--open' => true, '--addresses' => $list])->assertFailed();
    expect(file_exists($this->claimsDir.'/notice.json'))->toBeFalse();

    file_put_contents($list, implode("\n", claimAddresses(1)));
    $this->artisan('claims:notice', ['--open' => true, '--addresses' => $list, '--url' => 'https://evil.example/'])->assertFailed();
    $this->artisan('claims:notice', ['--open' => true, '--close' => true])->assertFailed();
    expect(file_exists($this->claimsDir.'/notice.json'))->toBeFalse();
    $this->getJson('/api/claims/notice')->assertExactJson(['open' => false]);

    unlink($list);
});

test('checking a list writes nothing', function () {
    $list = $this->claimsDir.'-list.txt';
    file_put_contents($list, implode("\n", claimAddresses(2)));

    $this->artisan('claims:notice', ['--addresses' => $list])->expectsOutputToContain('2 valid addresses')->assertSuccessful();
    expect(file_exists($this->claimsDir.'/notice.json'))->toBeFalse();

    unlink($list);
});

test('the validator caps addresses at 5000', function () {
    expect(ClaimsNotice::MAX_ADDRESSES)->toBe(5000);
});
