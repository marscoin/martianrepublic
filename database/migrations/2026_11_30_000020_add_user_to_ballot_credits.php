<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ballot credits are kept per person, not per address: one citizen is
     * credited once on a proposal whichever of their addresses took part.
     * The chain tracker fills user_id; rows written before it name only an
     * address, and the tracker reads those as that address's account.
     *
     * ballot_credits holds a few rows per proposal: this runs instantly.
     */
    public function up(): void
    {
        if (Schema::hasColumn('ballot_credits', 'user_id')) {
            return;
        }
        Schema::table('ballot_credits', function (Blueprint $table) {
            $table->integer('user_id')->nullable()->after('address');
            $table->unique(['proposal_id', 'user_id'], 'ballot_credits_person');
        });
    }

    public function down(): void
    {
        Schema::table('ballot_credits', function (Blueprint $table) {
            $table->dropUnique('ballot_credits_person');
            $table->dropColumn('user_id');
        });
    }
};
