<?php

/**
 * /api/setfullname and /api/cacheonboarding write the user's own citizen
 * record: within its column sizes, and rate limited.
 */

use App\Models\Citizen;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createCitizenTable();
    $this->user = User::create(['fullname' => 'A', 'email' => 'a@example.com', 'password' => Hash::make('x')]);
});

test('names are at most 50 characters each', function () {
    $this->actingAsVerified($this->user)->postJson('/api/setfullname', ['firstname' => str_repeat('a', 51), 'lastname' => 'Vance'])->assertStatus(400);
    $this->actingAsVerified($this->user)->postJson('/api/setfullname', ['firstname' => ['Ada'], 'lastname' => 'Vance'])->assertStatus(400);
    $this->actingAsVerified($this->user)->postJson('/api/setfullname', ['firstname' => "A\x00da", 'lastname' => 'Vance'])->assertStatus(400);
    expect(Citizen::count())->toBe(0);

    $this->actingAsVerified($this->user)->postJson('/api/setfullname', ['firstname' => ' Ada ', 'lastname' => str_repeat('V', 50)])->assertOk();
    expect(Citizen::where('userid', $this->user->id)->value('firstname'))->toBe('Ada');
    expect($this->user->fresh()->fullname)->toBe('Ada '.str_repeat('V', 50));
});

test('the display name and bio fit their columns', function () {
    $this->actingAsVerified($this->user)->postJson('/api/cacheonboarding', ['displayname' => str_repeat('d', 51)])->assertStatus(422);
    $this->actingAsVerified($this->user)->postJson('/api/cacheonboarding', ['shortbio' => str_repeat('b', 801)])->assertStatus(422);
    $this->actingAsVerified($this->user)->postJson('/api/cacheonboarding', ['shortbio' => ['x']])->assertStatus(422);
    expect(Citizen::count())->toBe(0);

    $this->actingAsVerified($this->user)->postJson('/api/cacheonboarding', ['displayname' => 'Ada', 'shortbio' => str_repeat('b', 800)])->assertOk();
    expect(Citizen::where('userid', $this->user->id)->value('displayname'))->toBe('Ada');
});

test('both are rate limited', function (string $path, array $body) {
    for ($i = 0; $i < 10; $i++) {
        $this->actingAsVerified($this->user)->postJson($path, $body)->assertOk();
    }
    $this->actingAsVerified($this->user)->postJson($path, $body)->assertStatus(429);
})->with([
    'names' => ['/api/setfullname', ['firstname' => 'Ada', 'lastname' => 'Vance']],
    'onboarding' => ['/api/cacheonboarding', ['displayname' => 'Ada']],
]);
