<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Web sessions signed in before this moment are ended on their next
        // request (see EnforceSessionEpoch). Null: no session is ended.
        if (! Schema::hasColumn('users', 'session_epoch')) {
            Schema::table('users', function (Blueprint $table) {
                $table->timestamp('session_epoch')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'session_epoch')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('session_epoch');
            });
        }
    }
};
