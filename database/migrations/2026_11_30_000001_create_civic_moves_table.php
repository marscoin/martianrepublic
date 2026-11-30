<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A request, made in the app, to move an account's civic identity to a
        // new address. It takes effect only after the account's owner confirms
        // it from the link mailed to the account's email address.
        Schema::create('civic_moves', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('old_address', 64)->index();
            $table->string('new_address', 64)->index();
            // Public handle the app polls with.
            $table->string('ref', 32)->unique();
            // sha256 of the emailed token. The token itself is never stored.
            // Null when no email could be sent (manual review).
            $table->string('token_hash', 64)->nullable()->unique();
            // awaiting_email, confirmed, cancelled, expired, manual_review
            $table->string('status', 20)->default('awaiting_email')->index();
            $table->string('requested_ip', 45)->nullable();
            $table->string('requested_user_agent', 255)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('civic_moves');
    }
};
