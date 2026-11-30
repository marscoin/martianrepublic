<?php

/**
 * A new tab gets the unlocked wallet from another open tab of the same user
 * (BroadcastChannel), never from another user's tab; locking or logging out
 * clears it in every tab; nothing goes to localStorage or cookies.
 *
 * Runs the real script (partials/wallet-key.blade.php, rendered for a user)
 * in Node, one VM context per tab with its own storage; Node's
 * BroadcastChannel joins them as a browser joins the tabs of one origin.
 */

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
});

function walletKeyScriptFor(?User $user): string
{
    $user ? Auth::guard('web')->setUser($user) : Auth::guard('web')->logout();
    preg_match('#<script>(.*)</script>#s', view('partials.wallet-key')->render(), $m);

    return $m[1];
}

test('tabs hand the key over to the same user only, and lock together', function () {
    $node = trim((string) shell_exec('command -v node 2>/dev/null'));
    if ($node === '') {
        $this->markTestSkipped('node is not installed');
    }
    $ada = User::create(['fullname' => 'Ada', 'email' => 'ada@example.com', 'password' => Hash::make('x')]);
    $bob = User::create(['fullname' => 'Bob', 'email' => 'bob@example.com', 'password' => Hash::make('x')]);
    $dir = sys_get_temp_dir().'/wk-handoff-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents("$dir/ada.js", walletKeyScriptFor($ada));
    file_put_contents("$dir/bob.js", walletKeyScriptFor($bob));
    file_put_contents("$dir/guest.js", walletKeyScriptFor(null));
    file_put_contents("$dir/harness.js", <<<'JS'
const vm = require('vm');
const fs = require('fs');
const dir = process.argv[2];
function storage(log, name) {
  const m = new Map();
  return { getItem: k => m.has(k) ? m.get(k) : null, setItem: (k, v) => { log.push(name + ':' + k); m.set(k, String(v)); },
           removeItem: k => m.delete(k), dump: () => Object.fromEntries(m) };
}
const tabs = [];
function tab(who) {
  const writes = [];
  const ctx = { setTimeout, clearTimeout, BroadcastChannel, console, sessionStorage: storage([], 'session'),
                localStorage: storage(writes, 'local'), document: { set cookie(v) { writes.push('cookie'); } } };
  ctx.window = ctx;
  vm.createContext(ctx);
  vm.runInContext(fs.readFileSync(dir + '/' + who + '.js', 'utf8'), ctx);
  ctx.writes = writes;
  tabs.push(ctx);
  return ctx;
}
const wait = ms => new Promise(r => setTimeout(r, ms));
(async () => {
  const out = {};
  const a = tab('ada');
  await a.WalletKey.ready();
  a.WalletKey.set('alpha bravo charlie');
  a.WalletKey.setAllMnemonics(['alpha bravo charlie', 'delta echo']);

  const b = tab('ada');
  out.handedOver = await b.WalletKey.ready();
  out.handedOverAll = b.WalletKey.getAllMnemonics();
  out.inSessionStorage = b.sessionStorage.dump().key || null;

  const c = tab('bob');
  out.otherUser = await c.WalletKey.ready();
  const g = tab('guest');
  out.guest = await g.WalletKey.ready();

  a.WalletKey.lockAll();
  await wait(50);
  out.afterLock = [a.WalletKey.get(), b.WalletKey.get()];
  const d = tab('ada');
  out.noneOpen = await d.WalletKey.ready();

  // Clearing one tab leaves the others; a late answer does not bring it back.
  b.WalletKey.set('foxtrot golf');
  const e = tab('ada');
  e.WalletKey.clear();
  await wait(50);
  out.afterClearOne = [b.WalletKey.get(), e.WalletKey.get()];

  out.persistentWrites = tabs.flatMap(t => t.writes);
  console.log(JSON.stringify(out));
  process.exit(0);
})();
JS);

    try {
        $output = shell_exec(escapeshellarg($node).' '.escapeshellarg("$dir/harness.js").' '.escapeshellarg($dir).' 2>&1');
    } finally {
        array_map('unlink', glob("$dir/*"));
        rmdir($dir);
    }
    $result = json_decode((string) $output, true);
    expect($result)->toBeArray("harness output: {$output}");

    expect($result['handedOver'])->toBe('alpha bravo charlie');
    expect($result['handedOverAll'])->toBe(['alpha bravo charlie', 'delta echo']);
    expect($result['inSessionStorage'])->toBe('alpha bravo charlie');
    expect($result['otherUser'])->toBeNull();
    expect($result['guest'])->toBeNull();
    expect($result['afterLock'])->toBe([null, null]);
    expect($result['noneOpen'])->toBeNull();
    expect($result['afterClearOne'])->toBe(['foxtrot golf', null]);
    expect($result['persistentWrites'])->toBe([]);
});

test('logging out and locking broadcast to every tab', function () {
    expect(file_get_contents(resource_path('views/wallet/navbarright.blade.php')))->toContain('WalletKey.lockAll()');
    expect(file_get_contents(resource_path('views/wallet/hd-close.blade.php')))->toContain('WalletKey.lockAll()');

    Route::middleware('web')->get('/__probe/guest', fn () => response('<html><head></head><body></body></html>'));
    expect($this->get('/__probe/guest')->getContent())->toContain('new BroadcastChannel("mr-wallet-key").postMessage({type:"lock"})');
});
