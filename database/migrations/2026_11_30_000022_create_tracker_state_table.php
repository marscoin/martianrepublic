<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How far the chain tracker has read the chain: one row (id 1), written
     * with every block it processes. Times are UTC.
     *
     * settled_median_time is the median time of the block
     * TRACKER_SETTLE_BLOCKS below the processed one. Every vote in a block
     * whose median time is before it has been counted, so the website
     * decides a proposal only once settled_median_time has passed the end
     * of its voting (App\Services\TrackerProgress).
     *
     * A new table with one row: this runs instantly.
     */
    public function up(): void
    {
        if (Schema::hasTable('tracker_state')) {
            return;
        }
        Schema::create('tracker_state', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->integer('height');
            $table->char('block_hash', 64);
            $table->dateTime('block_time');
            $table->dateTime('median_time');
            $table->integer('settled_height')->nullable();
            $table->dateTime('settled_median_time')->nullable();
            $table->dateTime('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tracker_state');
    }
};
