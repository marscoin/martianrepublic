<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every time an address proves its key to the site for an account (an
     * app sign-in, a QR sign-in, a signed wallet registration on the
     * website), one row per address, account and way, with the last time.
     * Read by `php artisan civic:unproven-wallets`.
     */
    public function up(): void
    {
        Schema::create('wallet_key_proofs', function (Blueprint $table) {
            $table->id();
            $table->string('address', 64);
            $table->unsignedBigInteger('user_id');
            $table->string('method', 32);
            $table->timestamp('first_proven_at')->nullable();
            $table->timestamp('last_proven_at')->nullable();
            $table->unique(['address', 'user_id', 'method']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_key_proofs');
    }
};
