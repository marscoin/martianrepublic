<?php

namespace App\Services;

/**
 * Asks the node whether a transaction a browser reports is real: known to
 * the node (mempool or chain), carrying the stated civic record, and signed
 * by one of the user's own addresses.
 */
class CivicTransactionVerifier
{
    public function __construct(private BlockchainRpc $rpc) {}

    /**
     * @param  string  $record  the full OP_RETURN text, for example "GP_<cid>"
     * @param  string[]  $addresses  addresses that belong to the user
     */
    public function carries(mixed $txid, string $record, array $addresses): bool
    {
        if (! is_string($txid) || ! preg_match('/^[0-9a-f]{64}$/', $txid) || $addresses === []) {
            return false;
        }
        try {
            $tx = $this->rpc->call('getrawtransaction', [$txid, '1'], 10);
            if (! is_array($tx) || ! $this->hasRecord($tx, $record)) {
                return false;
            }
            return $this->spendsFrom($tx, $addresses);
        } catch (\Throwable $error) {
            report($error);
        }

        return false;
    }

    /**
     * Whether a ballot shuffle transaction reported by the browser is mined
     * and is this user's: it pays the user's ballot address (the shuffle's
     * output for them), or spends from one of their civic addresses (their
     * input to the shuffle).
     *
     * @param  string[]  $senderAddresses  the user's civic addresses
     */
    public function confirmsBallot(mixed $txid, ?string $ballotAddress, array $senderAddresses): bool
    {
        if (! is_string($txid) || ! preg_match('/^[0-9a-f]{64}$/', $txid)) {
            return false;
        }
        try {
            $tx = $this->rpc->call('getrawtransaction', [$txid, '1'], 10);
            if (! is_array($tx) || (int) ($tx['confirmations'] ?? 0) < 1) {
                return false;
            }
            if (is_string($ballotAddress) && $ballotAddress !== '') {
                foreach ($tx['vout'] ?? [] as $output) {
                    if (in_array($ballotAddress, $this->owners($output['scriptPubKey'] ?? []), true)) {
                        return true;
                    }
                }
            }

            return $senderAddresses !== [] && $this->spendsFrom($tx, $senderAddresses);
        } catch (\Throwable $error) {
            report($error);
        }

        return false;
    }

    /**
     * Spending an output of an address proves its key signed the
     * transaction. Outputs prove nothing: anyone can pay anyone.
     */
    private function spendsFrom(array $tx, array $addresses): bool
    {
        foreach (array_slice($tx['vin'] ?? [], 0, 10) as $input) {
            if (! isset($input['txid'], $input['vout'])) {
                continue;
            }
            $funding = $this->rpc->call('getrawtransaction', [$input['txid'], '1'], 10);
            $script = is_array($funding) ? ($funding['vout'][$input['vout']]['scriptPubKey'] ?? []) : [];
            if (array_intersect($this->owners($script), $addresses) !== []) {
                return true;
            }
        }

        return false;
    }

    /** Newer nodes answer 'address', older ones 'addresses'. */
    private function owners(array $script): array
    {
        return array_values(array_filter(array_merge([$script['address'] ?? null], $script['addresses'] ?? [])));
    }

    private function hasRecord(array $tx, string $record): bool
    {
        foreach ($tx['vout'] ?? [] as $output) {
            $parts = explode(' ', (string) ($output['scriptPubKey']['asm'] ?? ''));
            if (($parts[0] ?? '') === 'OP_RETURN' && isset($parts[1]) && ctype_xdigit($parts[1])
                && strlen($parts[1]) % 2 === 0 && hash_equals($record, (string) hex2bin($parts[1]))) {
                return true;
            }
        }

        return false;
    }
}
