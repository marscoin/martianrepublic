<?php

namespace App\Console\Commands;

use App\Models\Citizen;
use App\Models\CivicMove;
use App\Models\CivicWallet;
use App\Models\HDWallet;
use App\Models\RetiredAddress;
use App\Models\User;
use App\Services\CivicMove\CivicMoveService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Retires addresses whose keys must be treated as known to someone else.
 * The chain tracker then credits no record signed by them, and endorsements
 * from or to them stop counting. It reads the table for every record, so it
 * needs no restart.
 *
 *   php artisan civic:retire M... [M...] --user=123 --reason="key exposed"
 *   php artisan civic:retire --list
 *
 * Old addresses of confirmed civic moves and migrations are retired without
 * being listed; --list shows them too.
 */
class CivicRetireCommand extends Command
{
    protected $signature = 'civic:retire
        {address?* : Marscoin addresses to retire}
        {--user= : The account the addresses belonged to (user id)}
        {--reason= : Why, for the record (at most 255 characters)}
        {--list : List the retired addresses}';

    protected $description = 'Retire addresses whose keys are no longer safe: the chain tracker ignores their records';

    public function handle(): int
    {
        $addresses = array_values(array_unique(array_filter(array_map('trim', (array) $this->argument('address')))));

        if ($this->option('list')) {
            if ($addresses) {
                $this->error('Give either addresses to retire or --list, not both.');

                return self::FAILURE;
            }

            return $this->list();
        }

        if (! $addresses) {
            $this->error('Give one or more addresses to retire, or --list.');

            return self::FAILURE;
        }

        $bad = array_values(array_filter($addresses, fn ($address) => ! CivicMoveService::isMarscoinAddress($address)));
        if ($bad) {
            foreach ($bad as $address) {
                $this->error('Not a valid Marscoin address: '.mb_strimwidth($address, 0, 64, '...'));
            }
            $this->error('Nothing was retired.');

            return self::FAILURE;
        }

        $userId = $this->option('user');
        if ($userId !== null) {
            if (! ctype_digit((string) $userId) || ! User::whereKey((int) $userId)->exists()) {
                $this->error('There is no account with id '.mb_strimwidth((string) $userId, 0, 20, '...').'. Nothing was retired.');

                return self::FAILURE;
            }
            $userId = (int) $userId;
        }

        $reason = $this->option('reason');
        if ($reason !== null) {
            $reason = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $reason));
            if (mb_strlen($reason) > 255) {
                $this->error('The reason is longer than 255 characters. Nothing was retired.');

                return self::FAILURE;
            }
            $reason = $reason === '' ? null : $reason;
        }

        $retired = 0;
        foreach ($addresses as $address) {
            $this->describeUse($address);
            if (RetiredAddress::where('address', $address)->exists()) {
                $this->line("{$address} was already retired; left as it was.");

                continue;
            }
            RetiredAddress::create([
                'address' => $address,
                'user_id' => $userId,
                'reason' => $reason,
                'retired_at' => now(),
            ]);
            $retired++;
            $this->info("{$address} retired.");
        }

        $this->info("Retired {$retired} address(es). The chain tracker ignores records they sign from now on.");

        return self::SUCCESS;
    }

    /**
     * Says which accounts still use the address, so the operator knows whose
     * civic actions stop counting. Only account ids are shown.
     */
    private function describeUse(string $address): void
    {
        $civic = CivicWallet::where('public_addr', $address)->pluck('user_id')->all();
        $other = array_merge(
            HDWallet::where('public_addr', $address)->pluck('user_id')->all(),
            Citizen::where('public_address', $address)->pluck('userid')->all(),
        );
        foreach (array_unique($civic) as $id) {
            $this->warn("{$address} is the current civic address of account {$id}: that account can no longer act on chain until it moves to a new wallet.");
        }
        $other = array_diff(array_unique($other), $civic);
        if ($other) {
            $this->line("{$address} is also known for account(s) ".implode(', ', $other).'.');
        }
    }

    private function list(): int
    {
        $rows = RetiredAddress::orderBy('retired_at')->orderBy('id')->get()
            ->map(fn (RetiredAddress $row) => [
                $row->address, $row->user_id ?? '-', $row->reason ?? '-', (string) ($row->retired_at ?? $row->created_at), 'listed',
            ])->all();

        $moved = CivicMove::where('status', CivicMove::CONFIRMED)->get(['old_address', 'user_id', 'confirmed_at'])
            ->map(fn ($move) => [$move->old_address, $move->user_id, '-', (string) $move->confirmed_at, 'civic move']);
        $migrated = DB::table('civic_wallet_migrations')->where('status', 'confirmed')->get(['old_address', 'user_id', 'confirmed_at'])
            ->map(fn ($migration) => [$migration->old_address, $migration->user_id, '-', (string) $migration->confirmed_at, 'wallet migration']);

        $listed = array_column($rows, 0);
        foreach ($moved->concat($migrated) as $row) {
            if (! in_array($row[0], $listed, true)) {
                $rows[] = $row;
                $listed[] = $row[0];
            }
        }

        if (! $rows) {
            $this->line('No address is retired.');

            return self::SUCCESS;
        }

        $this->table(['Address', 'Account', 'Reason', 'Retired at', 'Source'], $rows);
        $this->line(count($rows).' retired address(es).');

        return self::SUCCESS;
    }
}
