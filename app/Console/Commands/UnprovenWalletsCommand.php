<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lists civic wallets whose address has never shown that its key is held
 * by the account: the website used to record a civic wallet for any address
 * posted to /wallet/createwallet. Read only; it changes nothing.
 *
 *   php artisan civic:unproven-wallets          rows with no evidence at all
 *   php artisan civic:unproven-wallets --all    every row, with its evidence
 *
 * Evidence, per civic_wallet row (address A, account U):
 *   proof    wallet_key_proofs for A and U: an app sign-in, a QR sign-in,
 *            or a signed registration on the website (recorded since the
 *            table exists)
 *   mined    a mined chain record (feed) from A
 *   qr       a signed QR sign-in code for A still in mars_sessions (from
 *            before codes expired; they are deleted over time)
 *   key-acct U is the account a signed sign-in created for A
 *            (A@martianrepublic.org)
 *   token    U has an app sign-in token made after the row, and U never
 *            moved its civic identity (so the token's address was A). Weak:
 *            listed, not counted as proof.
 *
 * Prints account ids, never emails.
 */
class UnprovenWalletsCommand extends Command
{
    protected $signature = 'civic:unproven-wallets {--all : List every civic wallet with its evidence}';

    protected $description = 'List civic wallets whose address never proved its key (read only)';

    public function handle(): int
    {
        $has = fn (string $table) => Schema::hasTable($table);

        $rows = DB::table('civic_wallet as w')
            ->select('w.id', 'w.user_id', 'w.public_addr', 'w.created_at')
            ->orderBy('w.id')
            ->get();

        $report = [];
        $unproven = 0;
        foreach ($rows as $wallet) {
            $address = (string) $wallet->public_addr;
            $evidence = [
                'proof' => $has('wallet_key_proofs') && DB::table('wallet_key_proofs')->where('address', $address)->where('user_id', $wallet->user_id)->exists(),
                'mined' => $address !== '' && DB::table('feed')->where('address', $address)->whereNotNull('mined')->exists(),
                'qr' => $address !== '' && $has('mars_sessions') && Schema::hasColumn('mars_sessions', 's') && DB::table('mars_sessions')->where('s', $address)->exists(),
                'key-acct' => $address !== '' && DB::table('users')->where('id', $wallet->user_id)->where('email', $address.'@martianrepublic.org')->exists(),
            ];
            $token = $has('personal_access_tokens') && $this->tokenAfter($wallet);
            $proven = in_array(true, $evidence, true);
            $unproven += $proven ? 0 : 1;

            if (! $proven || $this->option('all')) {
                $report[] = [
                    $wallet->id, $wallet->user_id, $address, $wallet->created_at ?? '-',
                    implode(' ', array_keys(array_filter($evidence))) ?: '-',
                    $token ? 'yes' : '-',
                ];
            }
        }

        $this->table(['civic_wallet', 'user', 'address', 'created', 'evidence', 'token (weak)'], $report);
        $this->info(count($rows).' civic wallets, '.$unproven.' without evidence of key possession.');

        return self::SUCCESS;
    }

    private function tokenAfter(object $wallet): bool
    {
        $moved = (Schema::hasTable('civic_moves') && DB::table('civic_moves')->where('user_id', $wallet->user_id)->exists())
            || (Schema::hasTable('civic_wallet_migrations') && DB::table('civic_wallet_migrations')->where('user_id', $wallet->user_id)->exists());
        if ($moved) {
            return false;
        }
        $tokens = DB::table('personal_access_tokens')
            ->where('tokenable_type', 'App\\Models\\User')
            ->where('tokenable_id', $wallet->user_id);
        if ($wallet->created_at) {
            $tokens->where('created_at', '>=', $wallet->created_at);
        }

        return $tokens->exists();
    }
}
