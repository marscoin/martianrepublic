<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * QR sign-in sessions expire: created_at limits how long the app may
     * sign one, signed_at how long the browser has to finish signing in.
     * Rows from before this change have neither and count as expired; they
     * are deleted in batches as new codes are shown (MSession::prune).
     */
    public function up(): void
    {
        Schema::table('mars_sessions', function (Blueprint $table) {
            if (! Schema::hasColumn('mars_sessions', 'created_at')) {
                $table->timestamp('created_at')->nullable()->index();
            }
            if (! Schema::hasColumn('mars_sessions', 'signed_at')) {
                $table->timestamp('signed_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('mars_sessions', function (Blueprint $table) {
            if (Schema::hasColumn('mars_sessions', 'signed_at')) {
                $table->dropColumn('signed_at');
            }
            if (Schema::hasColumn('mars_sessions', 'created_at')) {
                $table->dropIndex(['created_at']);
                $table->dropColumn('created_at');
            }
        });
    }
};
