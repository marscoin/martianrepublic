<?php

/**
 * /api/removelog unpins a logbook publication from IPFS. Only the user's
 * own publication can be removed.
 */

use App\Models\Publication;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createWalletTables();
    $this->createCitizenTable();
    $this->createPublicationTable();
    config(['blockchain.ipfs.api_url' => 'http://ipfs.test:5001']);
});

function ipfsAnswers(int $status = 200, array $body = ['Pins' => []]): void
{
    Http::preventStrayRequests();
    Http::fake(['ipfs.test:5001/*' => Http::response($body, $status)]);
}

function logAuthor(string $email): User
{
    return User::create(['fullname' => 'Author', 'email' => $email, 'password' => Hash::make('x')]);
}

function logCid(string $seed): string
{
    return 'Qm'.substr(str_repeat(strtr(base64_encode(md5($seed, true)), ['+' => 'a', '/' => 'b', '=' => 'c', '0' => 'd', 'O' => 'e', 'I' => 'f', 'l' => 'g']), 4), 0, 44);
}

function publish(User $user, string $cid): Publication
{
    return Publication::create(['userid' => $user->id, 'ipfs_hash' => $cid, 'title' => 'Log']);
}

test('another user\'s publication cannot be unpinned', function () {
    ipfsAnswers();
    $owner = logAuthor('owner@example.com');
    $intruder = logAuthor('intruder@example.com');
    $cid = logCid('owner');
    publish($owner, $cid);

    $this->actingAsVerified($intruder)->postJson('/api/removelog', ['cid' => $cid])->assertNotFound();

    Http::assertNothingSent();
    expect(Publication::where('ipfs_hash', $cid)->where('userid', $owner->id)->exists())->toBeTrue();
});

test('content nobody published here cannot be unpinned', function () {
    ipfsAnswers();
    $user = logAuthor('someone@example.com');

    $this->actingAsVerified($user)->postJson('/api/removelog', ['cid' => logCid('anything pinned on the node')])->assertNotFound();

    Http::assertNothingSent();
});

test('the author removes their own publication', function () {
    ipfsAnswers();
    $user = logAuthor('author@example.com');
    $cid = logCid('mine');
    publish($user, $cid);

    $this->actingAsVerified($user)->postJson('/api/removelog', ['cid' => $cid])->assertOk();

    Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v0/pin/rm?arg='.$cid));
    expect(Publication::where('ipfs_hash', $cid)->exists())->toBeFalse();
});

test('content another user also published stays pinned', function () {
    ipfsAnswers();
    $user = logAuthor('author@example.com');
    $other = logAuthor('other@example.com');
    $cid = logCid('shared');
    publish($user, $cid);
    publish($other, $cid);

    $this->actingAsVerified($user)->postJson('/api/removelog', ['cid' => $cid])->assertOk();

    Http::assertNothingSent();
    expect(Publication::where('ipfs_hash', $cid)->pluck('userid')->all())->toBe([$other->id]);
});

test('a failed unpin keeps the record', function () {
    ipfsAnswers(500, ['Message' => 'node is down']);
    $user = logAuthor('author@example.com');
    $cid = logCid('mine');
    publish($user, $cid);

    $this->actingAsVerified($user)->postJson('/api/removelog', ['cid' => $cid])->assertStatus(502);

    expect(Publication::where('ipfs_hash', $cid)->exists())->toBeTrue();
});
