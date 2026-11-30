<?php

/**
 * A member's photo and video links come from their application on the
 * chain. They are rendered as links only when they point to the
 * Republic's IPFS gateway: never a javascript: URL or another host.
 */

use App\Includes\AppHelper;
use App\Livewire\CivicActivityFeed;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

const LINK_CID = 'Qmaow2cUCwQoYmKM37cgXLCFAtJFXz7h2xSrKCQDt6nrxw';

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createCitizenTable();
    $this->createFeedTable();
});

test('only links to the Republic\'s IPFS gateway are links', function () {
    expect(AppHelper::ipfsLink('https://ipfs.marscoin.org/ipfs/'.LINK_CID))->toBe('https://ipfs.marscoin.org/ipfs/'.LINK_CID);
    expect(AppHelper::ipfsLink(LINK_CID))->toBe('https://ipfs.marscoin.org/ipfs/'.LINK_CID);
    expect(AppHelper::ipfsLink('javascript:alert(document.domain)'))->toBeNull();
    expect(AppHelper::ipfsLink('https://evil.example/ipfs/'.LINK_CID))->toBeNull();
    expect(AppHelper::ipfsLink('https://ipfs.marscoin.org/ipfs/'.LINK_CID.'/../../x'))->toBeNull();
    expect(AppHelper::ipfsLink(''))->toBeNull();
    expect(AppHelper::ipfsLink(null))->toBeNull();
});

test('the activity feed does not render a member\'s javascript: link', function () {
    DB::table('citizen')->insert([
        'userid' => 7, 'firstname' => 'Mallory', 'lastname' => 'M', 'public_address' => 'Mmallory',
        'avatar_link' => 'https://ipfs.marscoin.org/ipfs/'.LINK_CID,
        'liveness_link' => 'javascript:alert(document.domain)',
    ]);
    DB::table('feed')->insert(['userid' => 7, 'address' => 'Mmallory', 'tag' => 'GP', 'message' => 'General Application',
        'embedded_link' => 'https://ipfs.marscoin.org/ipfs/'.LINK_CID, 'txid' => str_repeat('a', 64), 'mined' => now()]);

    Livewire::test(CivicActivityFeed::class, ['userId' => 7])
        ->assertSee('href="https://ipfs.marscoin.org/ipfs/'.LINK_CID.'"', false)
        ->assertDontSee('javascript:', false)
        ->assertDontSee('Liveness');
});
