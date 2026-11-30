<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Addresses whose keys must be treated as known to someone else. The
        // chain tracker credits no record signed by them, and endorsements
        // from or to them do not count. Managed with `php artisan civic:retire`.
        // Old addresses of confirmed civic moves and migrations are treated
        // the same way without being listed here.
        Schema::create('retired_addresses', function (Blueprint $table) {
            $table->id();
            $table->string('address', 64)->unique();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('reason', 255)->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retired_addresses');
    }
};
