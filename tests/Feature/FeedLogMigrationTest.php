<?php

/**
 * feed_log: one row per processed block. The migration deletes duplicate
 * rows (keeping the lowest id of each block) and adds a unique key.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\CreatesTestDatabase;
use Tests\TestCase;

uses(TestCase::class, CreatesTestDatabase::class)->beforeEach(function () {
    $this->createCoreTables();
    (require database_path('migrations/2025_01_26_202544_create_feed_log_table.php'))->up();
    $this->migration = require database_path('migrations/2026_11_30_000023_make_feed_log_one_row_per_block.php');
});

function feedLogRows(): array
{
    return DB::table('feed_log')->orderBy('id')->get(['id', 'block', 'hash'])->map(fn ($row) => [$row->id, $row->block, $row->hash])->all();
}

test('duplicate rows are deleted, keeping the lowest id of each block, across ranges', function () {
    foreach ([[1, 'a'], [2, 'b'], [2, 'b2'], [3, 'c'], [7000, 'x'], [7000, 'x'], [7000, 'y'], [12001, 'z'], [3, 'c']] as [$block, $hash]) {
        DB::table('feed_log')->insert(['block' => $block, 'hash' => $hash]);
    }

    $this->migration->up();

    expect(feedLogRows())->toBe([[1, 1, 'a'], [2, 2, 'b'], [4, 3, 'c'], [5, 7000, 'x'], [8, 12001, 'z']]);
});

test('afterwards a block cannot be recorded twice', function () {
    DB::table('feed_log')->insert(['block' => 5, 'hash' => 'a']);
    $this->migration->up();

    expect(fn () => DB::table('feed_log')->insert(['block' => 5, 'hash' => 'b']))->toThrow(QueryException::class);
});

test('it can run again after an interruption, and on an empty table', function () {
    $this->migration->up();
    DB::table('feed_log')->insert(['block' => 9, 'hash' => 'a']);
    $this->migration->up();

    expect(feedLogRows())->toBe([[1, 9, 'a']]);
});
