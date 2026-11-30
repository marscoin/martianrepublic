<?php

/**
 * Behind Cloudflare, $request->ip() is the visitor, so rate limits count
 * people rather than Cloudflare data centres; nobody else can choose it.
 */

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

uses(TestCase::class)->beforeEach(function () {
    Route::get('/__probe/ip', fn (Request $request) => response()->json([
        'ip' => $request->ip(), 'host' => $request->getHost(), 'secure' => $request->isSecure(),
    ]));
    Route::middleware('throttle:2,1')->get('/__probe/limited', fn () => 'ok');
});

function viaCloudflare($test, string $visitor, string $edge = '172.64.10.20')
{
    return $test->withServerVariables(['REMOTE_ADDR' => $edge])->withHeader('X-Forwarded-For', $visitor);
}

test('a request through Cloudflare is counted under the visitor\'s address', function () {
    viaCloudflare($this, '198.51.100.7')->getJson('/__probe/ip')->assertJsonPath('ip', '198.51.100.7');
    viaCloudflare($this, '2001:db8::7', '2606:4700::6810:1')->getJson('/__probe/ip')->assertJsonPath('ip', '2001:db8::7');
    // A visitor's own X-Forwarded-For entries come first; Cloudflare appends the real one.
    viaCloudflare($this, '10.0.0.1, 203.0.113.9, 198.51.100.7')->getJson('/__probe/ip')->assertJsonPath('ip', '198.51.100.7');
});

test('anyone else cannot choose their address with the header', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])->withHeader('X-Forwarded-For', '198.51.100.7')
        ->getJson('/__probe/ip')->assertJsonPath('ip', '203.0.113.50');
});

test('the host is never taken from a forwarded header', function () {
    viaCloudflare($this, '198.51.100.7')->withHeader('X-Forwarded-Host', 'evil.example')
        ->withHeader('X-Forwarded-Proto', 'https')
        ->getJson('http://martianrepublic.org/__probe/ip')
        ->assertJsonPath('host', 'martianrepublic.org')->assertJsonPath('secure', true);
});

test('visitors behind the same Cloudflare edge have their own rate limits', function () {
    viaCloudflare($this, '198.51.100.7')->get('/__probe/limited')->assertOk();
    viaCloudflare($this, '198.51.100.7')->get('/__probe/limited')->assertOk();
    viaCloudflare($this, '198.51.100.7')->get('/__probe/limited')->assertStatus(429);

    viaCloudflare($this, '198.51.100.8')->get('/__probe/limited')->assertOk();
});
