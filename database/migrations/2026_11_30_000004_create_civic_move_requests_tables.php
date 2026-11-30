<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Citizen-approved civic identity moves (MarsWallet docs/CIVIC_MOVE_SPEC.md).
        // Written only by the chain tracker (scripts/track_blockchain.py) from
        // MV_, MA_ and MX_ records; the website only reads these tables.
        if (! Schema::hasTable('civic_move_requests')) {
            Schema::create('civic_move_requests', function (Blueprint $table) {
                $table->id();
                // The MV_ transaction.
                $table->string('txid', 64)->unique();
                $table->string('cid', 100);
                $table->unsignedBigInteger('user_id')->index();
                $table->string('old_address', 64)->index();
                $table->string('new_address', 64)->index();
                $table->string('note', 255)->nullable();
                $table->unsignedInteger('opened_height');
                // Block times, in UTC.
                $table->timestamp('opened_at')->nullable();
                // pending, contested, applied, rejected, expired
                $table->string('status', 20)->default('pending')->index();
                $table->unsignedInteger('applied_height')->nullable();
                $table->timestamp('applied_at')->nullable();
                $table->timestamps();
            });
        }

        // Approvals (MA_) and objections (MX_). One row per citizen and
        // request: a citizen's later record replaces the earlier one.
        if (! Schema::hasTable('civic_move_votes')) {
            Schema::create('civic_move_votes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('request_id')->index();
                $table->unsignedBigInteger('voter_user_id')->index();
                $table->string('voter_address', 64);
                $table->boolean('approve');
                $table->string('txid', 64)->unique();
                $table->unsignedInteger('height');
                $table->timestamps();

                $table->unique(['request_id', 'voter_user_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('civic_move_votes');
        Schema::dropIfExists('civic_move_requests');
    }
};
