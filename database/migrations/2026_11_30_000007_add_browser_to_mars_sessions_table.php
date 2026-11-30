<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The kind of browser that asked for a QR sign-in code ("Chrome on
     * Linux"), which the app shows before it signs (GET /api/qrlogin/info).
     * Only that summary is kept: no full user agent, no IP address.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('mars_sessions', 'browser')) {
            Schema::table('mars_sessions', function (Blueprint $table) {
                $table->string('browser', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('mars_sessions', 'browser')) {
            Schema::table('mars_sessions', function (Blueprint $table) {
                $table->dropColumn('browser');
            });
        }
    }
};
