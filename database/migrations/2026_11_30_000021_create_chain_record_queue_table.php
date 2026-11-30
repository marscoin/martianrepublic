<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Chain records whose IPFS document could not be read when the tracker
     * processed their block: over the block's IPFS budget, or the document
     * was unavailable. The tracker (scripts/track_blockchain.py) reads them
     * later and marks them done, failed or dropped. Written only by the
     * tracker; an operator may set a failed row back to 'pending'.
     *
     * A new, empty table: this runs instantly.
     */
    public function up(): void
    {
        if (Schema::hasTable('chain_record_queue')) {
            return;
        }
        Schema::create('chain_record_queue', function (Blueprint $table) {
            $table->id();
            $table->char('txid', 64)->unique();
            $table->integer('height');
            $table->char('block_hash', 64);
            $table->string('record', 100);
            $table->string('sender', 64)->nullable();
            $table->string('reason', 20);
            $table->integer('attempts')->default(0);
            $table->dateTime('next_attempt_at');
            $table->string('last_error', 255)->nullable();
            $table->string('status', 12)->default('pending');
            $table->timestamps();

            $table->index(['status', 'next_attempt_at'], 'chain_record_queue_due');
            $table->index(['sender', 'status'], 'chain_record_queue_sender');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chain_record_queue');
    }
};
