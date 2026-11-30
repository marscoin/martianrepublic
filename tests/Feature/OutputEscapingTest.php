<?php

use App\Livewire\BlockchainActivityFeed;
use App\Livewire\CivicStatusFeed;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

function callPrivate(string $class, string $method, array $args)
{
    $reflection = new ReflectionMethod($class, $method);
    $reflection->setAccessible(true);

    return $reflection->invokeArgs($reflection->isStatic() ? null : (new ReflectionClass($class))->newInstanceWithoutConstructor(), $args);
}

test('activity feed links only to the IPFS gateway, escaped', function () {
    $evil = (object) ['tag' => 'GP', 'embedded_link' => "x'><img src=x onerror=alert(document.domain)>"];
    $html = callPrivate(BlockchainActivityFeed::class, 'formatActivityDescription', [$evil]);
    expect($html)->not->toContain('<img')->not->toContain('onerror')->not->toContain('href');

    $script = (object) ['tag' => 'LB', 'embedded_link' => 'javascript:alert(1)'];
    expect(callPrivate(BlockchainActivityFeed::class, 'formatActivityDescription', [$script]))->not->toContain('javascript:');

    $good = (object) ['tag' => 'LB', 'embedded_link' => 'https://ipfs.marscoin.org/ipfs/QmYwAPJzv5CZsnA625s3Xf2nemtYgPpHdWEz79ojWnPbdG'];
    expect(callPrivate(BlockchainActivityFeed::class, 'formatActivityDescription', [$good]))
        ->toContain("href='https://ipfs.marscoin.org/ipfs/QmYwAPJzv5CZsnA625s3Xf2nemtYgPpHdWEz79ojWnPbdG'");
});

test('status feed accepts only gateway links', function () {
    expect(callPrivate(CivicStatusFeed::class, 'safeLink', ["'><x-canary2>"]))->toBeNull()
        ->and(callPrivate(CivicStatusFeed::class, 'safeLink', ['https://x.test']))->toBeNull()
        ->and(callPrivate(CivicStatusFeed::class, 'safeLink', ['https://ipfs.marscoin.org/ipfs/QmAbc123']))->toBe('https://ipfs.marscoin.org/ipfs/QmAbc123');
});

test('a ballot link with anything but a number is not found', function () {
    $this->get('/congress/ballot/1,x:alert(1)')->assertNotFound();
});

test('forum posts render Markdown without raw HTML or script links', function () {
    $html = Str::markdown("**hi** <img src=x onerror=alert(1)> [x](javascript:alert(2))", ['html_input' => 'escape', 'allow_unsafe_links' => false]);
    expect($html)->toContain('<strong>hi</strong>')->not->toContain('<img')->not->toContain('javascript:');
    $view = file_get_contents(resource_path('views/forum/show.blade.php'));
    expect($view)->toContain("'html_input' => 'escape'")->not->toContain('strip_tags($post->content');
});

test('no view echoes data without escaping it', function () {
    $raw = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('views'))) as $file) {
        if (! str_ends_with($file->getFilename(), '.blade.php') || str_contains($file->getPathname(), '/vendor/') || str_contains($file->getPathname(), '/emails/')) {
            continue;
        }
        if (preg_match_all('/<\?=(?!\s*(e\(|htmlspecialchars\(|json_encode\(|csrf_))/', file_get_contents($file->getPathname()), $m)) {
            $raw[] = basename($file->getPathname());
        }
    }
    expect(array_values(array_unique($raw)))->toBe([]);
});

test('proposal descriptions render through sanitized Markdown only', function () {
    $view = file_get_contents(resource_path('views/congress/proposal.blade.php'));
    expect($view)->toContain('sanitize: true')
        ->not->toContain('`{{ $proposal->description }}`')
        ->toMatch('/marked@3\\.0\\.7\\/marked\\.min\\.js" integrity="sha384-/');
});
