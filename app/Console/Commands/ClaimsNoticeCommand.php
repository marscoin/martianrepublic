<?php

namespace App\Console\Commands;

use App\Services\CivicMove\CivicMoveService;
use App\Services\Claims\ClaimsNotice;
use Illuminate\Console\Command;

/**
 * Opens or closes the "file a claim" notice the app shows on wallets
 * emptied in the November 2026 theft, so nobody edits the JSON by hand.
 *
 *   php artisan claims:notice                                  show the current notice
 *   php artisan claims:notice --addresses=list.txt             check a list, write nothing
 *   php artisan claims:notice --open --addresses=list.txt      open it for these addresses
 *   php artisan claims:notice --open                           open it again with the stored list
 *   php artisan claims:notice --close                          close it
 *
 * The list is one address per line (blank lines and # comments ignored).
 * Only the inputs of the theft transactions belong in it.
 * Run it as the web server's user, so the web server can read the file.
 */
class ClaimsNoticeCommand extends Command
{
    protected $signature = 'claims:notice
        {--open : Open the notice}
        {--close : Close the notice}
        {--addresses= : File with the theft-input addresses, one per line}
        {--title= : Title (at most 80 characters)}
        {--message= : Message (at most 400 characters)}
        {--url= : Link, must start with https://martianrepublic.org/}
        {--incident= : Incident, like 2026-11}';

    protected $description = 'Open, close or check the claims notice shown in the app';

    public function handle(ClaimsNotice $notice): int
    {
        if ($this->option('open') && $this->option('close')) {
            $this->error('Choose either --open or --close.');

            return self::FAILURE;
        }

        $addresses = null;
        if ($this->option('addresses') !== null) {
            $addresses = $this->readAddresses((string) $this->option('addresses'));
            if ($addresses === null) {
                return self::FAILURE;
            }
            $this->info(count($addresses).' valid addresses in the list.');
        }

        if ($this->option('close')) {
            return $this->save($notice, ['open' => false]);
        }

        if ($this->option('open')) {
            $stored = $notice->stored() ?? [];
            $defaults = (array) config('claims.defaults');
            $addresses ??= $stored['addresses'] ?? null;
            if (! $addresses) {
                $this->error('No addresses: give --addresses=path.');

                return self::FAILURE;
            }

            return $this->save($notice, [
                'open' => true,
                'incident' => $this->option('incident') ?? $stored['incident'] ?? $defaults['incident'],
                'title' => $this->option('title') ?? $stored['title'] ?? $defaults['title'],
                'message' => $this->option('message') ?? $stored['message'] ?? $defaults['message'],
                'url' => $this->option('url') ?? $stored['url'] ?? $defaults['url'],
                'addresses' => $addresses,
            ]);
        }

        if ($addresses === null) {
            $this->show($notice);
        }

        return self::SUCCESS;
    }

    private function save(ClaimsNotice $notice, array $data): int
    {
        $problem = $notice->write($data);
        if ($problem !== null) {
            $this->error("Not written: {$problem}.");

            return self::FAILURE;
        }
        $this->info('Written to '.$notice->path().'.');
        $this->show($notice);

        return self::SUCCESS;
    }

    private function show(ClaimsNotice $notice): void
    {
        $stored = $notice->stored();
        if ($stored === null) {
            $this->line('The notice is off (no notice file).');

            return;
        }
        $problem = ClaimsNotice::problem($stored);
        if ($problem !== null) {
            $this->warn("The notice is off: the file is invalid ({$problem}).");

            return;
        }
        if ($stored['open'] !== true) {
            $this->line('The notice is off.');

            return;
        }
        $this->line('The notice is OPEN for '.count(array_unique($stored['addresses'])).' addresses.');
        $this->line('Title:   '.$stored['title']);
        $this->line('Message: '.$stored['message']);
        $this->line('Link:    '.$stored['url']);
    }

    /**
     * Valid, de-duplicated addresses from the file, or null after reporting
     * every bad line.
     */
    private function readAddresses(string $file): ?array
    {
        if (! is_file($file) || ! is_readable($file)) {
            $this->error("Cannot read {$file}.");

            return null;
        }

        $addresses = [];
        $bad = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES) as $n => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (CivicMoveService::isMarscoinAddress($line)) {
                $addresses[$line] = true;
            } else {
                $bad[] = 'line '.($n + 1).': '.mb_strimwidth($line, 0, 60, '...');
            }
        }

        if ($bad) {
            $this->error(count($bad).' invalid line(s), nothing written:');
            foreach (array_slice($bad, 0, 20) as $line) {
                $this->line('  '.$line);
            }

            return null;
        }
        if (! $addresses) {
            $this->error('The list has no addresses.');

            return null;
        }
        if (count($addresses) > ClaimsNotice::MAX_ADDRESSES) {
            $this->error('The list has '.count($addresses).' addresses; at most '.ClaimsNotice::MAX_ADDRESSES.' are allowed.');

            return null;
        }

        return array_keys($addresses);
    }
}
