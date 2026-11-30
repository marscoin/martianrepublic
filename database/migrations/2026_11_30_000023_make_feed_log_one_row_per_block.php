<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each block is processed once: feed_log gets one row per block, and a
     * unique key on `block` so that it stays that way.
     *
     * Production has about 224,000 duplicate rows from a backfill on
     * 2026-11-09 (blocks from 3.3 million on). They are deleted first,
     * keeping the lowest id of each block, then the key is added.
     *
     * Safe on a large table and resumable:
     * - Duplicates are found and deleted a range of 5,000 blocks at a time,
     *   through the existing index on `block`, each range in its own short
     *   statements (no long transaction, no table lock).
     * - Run it again after an interruption: ranges already cleaned have no
     *   duplicates left, and the key is added only if it is missing.
     * - Stop blockanalyzer.service before running it, so that no row is
     *   added while the key is built.
     *
     * Expected runtime on production (about 3.7 million rows): about one
     * to three minutes; the duplicate pass reads the whole block range in
     * about 700 ranges, then the unique key is built online.
     */
    public $withinTransaction = false;

    private const BLOCKS_PER_RANGE = 5000;

    private const BLOCKS_PER_DELETE = 500;

    public function up(): void
    {
        $first = DB::table('feed_log')->min('block');
        $last = DB::table('feed_log')->max('block');
        $deleted = 0;
        if ($first !== null) {
            for ($from = (int) $first; $from <= (int) $last; $from += self::BLOCKS_PER_RANGE) {
                $duplicates = DB::table('feed_log')
                    ->whereBetween('block', [$from, $from + self::BLOCKS_PER_RANGE - 1])
                    ->groupBy('block')
                    ->havingRaw('COUNT(*) > 1')
                    ->selectRaw('block, MIN(id) AS keep_id')
                    ->get();
                foreach ($duplicates->chunk(self::BLOCKS_PER_DELETE) as $batch) {
                    $deleted += DB::table('feed_log')
                        ->whereIn('block', $batch->pluck('block')->all())
                        ->whereNotIn('id', $batch->pluck('keep_id')->all())
                        ->delete();
                }
            }
        }
        if ($deleted > 0 && app()->runningInConsole() && ! app()->runningUnitTests()) {
            echo "Deleted {$deleted} duplicate feed_log rows.\n";
        }

        if (! $this->hasBlockKey()) {
            Schema::table('feed_log', function (Blueprint $table) {
                $table->unique('block', 'feed_log_block_unique');
            });
        }
    }

    public function down(): void
    {
        if ($this->hasBlockKey()) {
            Schema::table('feed_log', function (Blueprint $table) {
                $table->dropUnique('feed_log_block_unique');
            });
        }
    }

    private function hasBlockKey(): bool
    {
        return collect(Schema::getIndexes('feed_log'))->contains(fn (array $index) => $index['name'] === 'feed_log_block_unique');
    }
};
