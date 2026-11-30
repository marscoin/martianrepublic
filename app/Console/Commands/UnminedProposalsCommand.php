<?php

namespace App\Console\Commands;

use App\Services\BlockchainRpc;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Lists proposals the website recorded ahead of their block (`mined` is
 * NULL) whose transaction the node has in a block after all. Such a row
 * neither opens for voting nor counts votes until `mined` is set, which
 * the chain tracker does when it confirms the proposal. Read only; it
 * changes nothing.
 *
 *   php artisan proposals:unmined          rows whose transaction is on chain
 *   php artisan proposals:unmined --all    every row with `mined` NULL
 *
 * To confirm one: process its block by hand (docs/TRACKER.md), which
 * confirms it when the author still signs with that civic address and is a
 * citizen; otherwise review it and set `mined` to the block time shown.
 */
class UnminedProposalsCommand extends Command
{
    protected $signature = 'proposals:unmined {--all : List every proposal with mined NULL, also those whose transaction is not on chain}';

    protected $description = 'List proposals with mined NULL whose transaction is on chain (read only)';

    public function handle(BlockchainRpc $rpc): int
    {
        $proposals = DB::table('proposals')
            ->whereNull('mined')
            ->orderBy('id')
            ->get(['id', 'user_id', 'status', 'txid', 'ipfs_hash', 'public_address']);

        $rows = [];
        $onChain = 0;
        foreach ($proposals as $proposal) {
            [$state, $height, $time, $carries] = $this->locate($rpc, $proposal);
            $onChain += $state === 'on chain' ? 1 : 0;
            if ($state === 'on chain' || $this->option('all')) {
                $rows[] = [$proposal->id, $proposal->user_id ?? '-', $proposal->status, $proposal->txid ?? '-', $state, $height ?? '-', $time ?? '-', $carries];
            }
        }

        $this->table(['proposal', 'author', 'status', 'txid', 'transaction', 'block', 'block time (UTC)', 'carries PR_<cid>'], $rows);
        $this->info(count($proposals).' proposals with mined NULL; '.$onChain.' of them have their transaction in a block.');
        $this->line('Read only: nothing was changed.');

        return self::SUCCESS;
    }

    /** [state, block height, block time, whether it carries this proposal's record]. */
    private function locate(BlockchainRpc $rpc, object $proposal): array
    {
        if (! is_string($proposal->txid) || ! preg_match('/^[0-9a-f]{64}$/', $proposal->txid)) {
            return ['no transaction id', null, null, '-'];
        }
        $tx = $rpc->call('getrawtransaction', [$proposal->txid, '1'], 15);
        if (! is_array($tx)) {
            return ['unknown to the node', null, null, '-'];
        }
        $cid = basename((string) $proposal->ipfs_hash);
        $carries = $this->carries($tx, 'PR_'.$cid) ? 'yes' : 'no';
        if ((int) ($tx['confirmations'] ?? 0) < 1 || empty($tx['blockhash'])) {
            return ['in the mempool', null, null, $carries];
        }
        $header = $rpc->call('getblockheader', [$tx['blockhash']], 15);
        $height = is_array($header) ? ($header['height'] ?? null) : null;
        $time = isset($tx['blocktime']) ? gmdate('Y-m-d H:i:s', (int) $tx['blocktime']) : null;

        return ['on chain', $height, $time, $carries];
    }

    private function carries(array $tx, string $record): bool
    {
        foreach ($tx['vout'] ?? [] as $output) {
            $parts = explode(' ', (string) ($output['scriptPubKey']['asm'] ?? ''));
            if (($parts[0] ?? '') === 'OP_RETURN' && isset($parts[1]) && ctype_xdigit($parts[1]) && strlen($parts[1]) % 2 === 0
                && hash_equals($record, (string) hex2bin($parts[1]))) {
                return true;
            }
        }

        return false;
    }
}
