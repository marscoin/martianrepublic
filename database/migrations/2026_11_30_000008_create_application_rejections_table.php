<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each time a citizen sends back an open application: whose, which part
     * (avatar_link or liveness_link, which was cleared), the reason shown to
     * the applicant, and who sent it back. The applicant's status reads the
     * newest one whose part is still empty. See docs/APPLICATION_SENT_BACK.md.
     */
    public function up(): void
    {
        Schema::create('application_rejections', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('applicant_user_id');
            $table->string('field', 32);
            $table->string('reason', 200);
            $table->unsignedBigInteger('reporter_user_id');
            $table->timestamp('created_at')->nullable();
            $table->index(['applicant_user_id', 'created_at']);
            $table->index('reporter_user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('application_rejections');
    }
};
