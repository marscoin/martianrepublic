<?php

/**
 * Every script and stylesheet these pages load is allowed by the
 * Content-Security-Policy they are served with. (They loaded jQuery and
 * DataTables from hosts the policy did not list, so the browser refused
 * them.) Scripts from a host added for one page carry SRI.
 */

use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    $this->createWalletTables();
    $this->createCitizenTable();
    $this->createInventoryTable();
    $this->artisan('migrate', ['--path' => [
        'database/migrations/2025_01_26_202544_create_mars_sessions_table.php',
        'database/migrations/2026_11_20_000001_add_s_to_mars_sessions_table.php',
        'database/migrations/2026_11_30_000005_add_expiry_to_mars_sessions_table.php',
        'database/migrations/2026_11_30_000007_add_browser_to_mars_sessions_table.php',
    ]]);
});

/** @return array<string, string[]> directive => sources */
function parsePolicy(string $csp): array
{
    $directives = [];
    foreach (array_filter(array_map('trim', explode(';', $csp))) as $part) {
        $tokens = preg_split('/\s+/', $part);
        $directives[array_shift($tokens)] = $tokens;
    }

    return $directives;
}

function sourceAllows(array $sources, string $url): bool
{
    $parts = parse_url($url);
    // The site's own URLs (relative, or absolute on the app's host) are 'self'.
    if (! isset($parts['host']) || $parts['host'] === parse_url((string) config('app.url'), PHP_URL_HOST)) {
        return in_array("'self'", $sources, true);
    }
    foreach ($sources as $source) {
        if (! preg_match('#^(https?)://([^/]+)(/.*)?$#', $source, $m)) {
            continue;
        }
        $host = $m[2];
        $hostMatches = str_starts_with($host, '*.')
            ? str_ends_with($parts['host'], substr($host, 1))
            : $parts['host'] === $host;
        if ($hostMatches && ($parts['scheme'] ?? '') === $m[1] && (! isset($m[3]) || str_starts_with($parts['path'] ?? '/', $m[3]))) {
            return true;
        }
    }

    return false;
}

test('each page\'s scripts and stylesheets match its policy', function (string $path) {
    $response = $this->get($path)->assertOk();
    $policy = parsePolicy((string) $response->headers->get('Content-Security-Policy'));
    $html = $response->getContent();

    preg_match_all('#<script\b[^>]*\bsrc="([^"]+)"[^>]*>#i', $html, $scripts, PREG_SET_ORDER);
    preg_match_all('#<link\b[^>]*rel="stylesheet"[^>]*>#i', $html, $links);
    expect($scripts)->not->toBeEmpty();

    foreach ($scripts as [$tag, $src]) {
        expect(sourceAllows($policy['script-src'], $src))->toBeTrue("script {$src} on {$path}");
        if (str_starts_with($src, 'https://js.arcgis.com')) {
            expect($tag)->toContain('integrity="sha384-')->toContain('crossorigin="anonymous"');
        }
    }
    foreach ($links[0] as $tag) {
        preg_match('#href="([^"]+)"#', $tag, $href);
        expect(sourceAllows($policy['style-src'], $href[1]))->toBeTrue("stylesheet {$href[1]} on {$path}");
    }
})->with(['/support', '/tos', '/privacy', '/delete-account', '/signup', '/forgot-password', '/map/embed', '/inventory/all']);

test('the ArcGIS sources apply to the map embed only', function () {
    $embed = parsePolicy((string) $this->get('/map/embed')->headers->get('Content-Security-Policy'));
    $other = parsePolicy((string) $this->get('/support')->headers->get('Content-Security-Policy'));

    expect($embed['script-src'])->toContain('https://js.arcgis.com');
    expect($embed['worker-src'])->toBe(["'self'", 'blob:']);
    expect($embed['connect-src'])->toContain('https://astro.arcgis.com')->toContain('wss://martianrepublic.org');
    expect($other['script-src'])->not->toContain('https://js.arcgis.com');
    expect($other)->not->toHaveKey('worker-src');
});

test('the self-hosted libraries are the published files', function () {
    expect(base64_encode(hash_file('sha256', public_path('assets/vendor/jquery/jquery-3.7.1.min.js'), true)))
        ->toBe('/JqT3SQfawRcv/BIHPThkBvs0OEvtFFmqPF/lYI/Cxo=');
    foreach (['js/jquery.dataTables.min.js', 'css/jquery.dataTables.min.css', 'images/sort_both.png'] as $file) {
        expect(file_exists(public_path('assets/vendor/datatables/1.10.24/'.$file)))->toBeTrue();
    }
});
