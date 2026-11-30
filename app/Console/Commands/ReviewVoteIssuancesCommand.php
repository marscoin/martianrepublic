<?php

namespace App\Console\Commands;

use App\Models\RetiredAddress;
use App\Services\BlockchainRpc;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Lists counted votes whose ballot issuance fails the rule the chain tracker
 * now applies: at least three inputs, each the current civic address of a
 * different citizen. Read only; it changes nothing.
 *
 *   php artisan votes:review-issuances                 failing votes only
 *   php artisan votes:review-issuances --all           every vote, with its verdict
 *   php artisan votes:review-issuances --proposal=14   one proposal
 *
 * It judges by today's registry: a citizen who has moved their civic
 * address since the issuance shows up as "not a current civic address".
 * Read each row before acting on it. Prints account ids, never emails.
 */
class ReviewVoteIssuancesCommand extends Command
{
    /** The same as MIN_VOTERS in scripts/vote_validation.py. */
    public const MIN_VOTERS = 3;

    protected $signature = 'votes:review-issuances
        {--proposal= : Only votes on this proposal id}
        {--all : List every vote with a ballot, not only those that fail}';

    protected $description = 'List counted votes whose ballot issuance fails the one-citizen-one-vote rule (read only)';

    public function handle(BlockchainRpc $rpc): int
    {
        $votes = DB::table('votes')
            ->whereNotNull('ballot_txid')
            ->when($this->option('proposal'), fn ($q, $id) => $q->where('proposal_id', (int) $id))
            ->orderBy('proposal_id')
            ->orderBy('id')
            ->get(['id', 'proposal_id', 'vote', 'txid', 'block', 'ballot_txid']);

        $verdicts = [];
        $rows = [];
        $failing = 0;
        foreach ($votes as $vote) {
            $verdicts[$vote->ballot_txid] ??= $this->examineIssuance($rpc, (string) $vote->ballot_txid);
            $problem = $verdicts[$vote->ballot_txid];
            $failing += $problem === null ? 0 : 1;
            if ($problem !== null || $this->option('all')) {
                $rows[] = [$vote->id, $vote->proposal_id, $vote->vote, $vote->block ?? '-', $vote->txid, $vote->ballot_txid, $problem ?? 'passes'];
            }
        }

        $this->table(['vote', 'proposal', 'choice', 'block', 'txid', 'ballot issuance', 'verdict'], $rows);
        $this->info(count($votes).' votes with a ballot in '.count($verdicts).' issuances checked; '.$failing.' would not count under the new rule.');
        $this->line('Read only: nothing was changed. Verdicts use today\'s civic addresses and retirements.');

        return self::SUCCESS;
    }

    /** Why an issuance fails the rule, or null when it passes. */
    public function examineIssuance(BlockchainRpc $rpc, string $txid): ?string
    {
        if (! preg_match('/^[0-9a-f]{64}$/', $txid)) {
            return 'the ballot issuance id is not a transaction id';
        }
        $issuance = $rpc->call('getrawtransaction', [$txid, '1'], 15);
        if (! is_array($issuance)) {
            return 'the issuance could not be read from the node';
        }

        $addresses = [];
        foreach ($issuance['vin'] ?? [] as $input) {
            if (isset($input['coinbase']) || ! isset($input['txid'], $input['vout'])) {
                return 'the issuance has an input that cannot be attributed';
            }
            $funding = $rpc->call('getrawtransaction', [$input['txid'], '1'], 15);
            $script = is_array($funding) ? ($funding['vout'][$input['vout']]['scriptPubKey'] ?? []) : [];
            $address = $script['address'] ?? ($script['addresses'][0] ?? null);
            if (! is_string($address) || $address === '') {
                return 'the issuance has an input that cannot be attributed';
            }
            $addresses[] = $address;
        }
        if (count($addresses) < self::MIN_VOTERS) {
            return 'fewer than '.self::MIN_VOTERS.' participants';
        }
        if (count(array_unique($addresses)) !== count($addresses)) {
            return 'the same address takes part more than once';
        }

        $citizens = [];
        foreach ($addresses as $address) {
            if (RetiredAddress::isRetired($address)) {
                return "{$address} is retired";
            }
            $owners = DB::table('civic_wallet')->where('public_addr', $address)->distinct()->pluck('user_id')->filter()->values();
            if ($owners->count() !== 1) {
                $other = DB::table('hd_wallet')->where('public_addr', $address)->value('user_id')
                    ?? DB::table('citizen')->where('public_address', $address)->value('userid');

                return "{$address} is not a citizen's current civic address".($other !== null ? " (it is an address of user {$other})" : '');
            }
            $userId = (int) $owners->first();
            if (! DB::table('feed')->where('tag', 'CT')->where('userid', $userId)->exists()) {
                return "user {$userId} is not a citizen";
            }
            if (in_array($userId, $citizens, true)) {
                return "user {$userId} takes part more than once";
            }
            $citizens[] = $userId;
        }

        return null;
    }
}
