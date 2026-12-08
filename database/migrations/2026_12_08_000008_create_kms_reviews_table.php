<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('kms_reviews')) {
            return;
        }

        Schema::create('kms_reviews', function (Blueprint $table) {
            $table->uuid('review_id')->primary();
            $table->foreignUuid('submission_id')->constrained('kms_submissions', 'submission_id')->cascadeOnDelete();
            $table->foreignUuid('knowledge_id')->constrained('kms_knowledge', 'knowledge_id')->cascadeOnDelete();
            $table->foreignUuid('reviewer_id')->constrained('pengguna', 'pengguna_id');
            $table->foreignUuid('assigned_by')->constrained('pengguna', 'pengguna_id');
            $table->enum('status', ['assigned', 'in_progress', 'completed', 'cancelled'])->default('assigned')->index();
            $table->enum('recommendation', ['approve', 'request_revision', 'reject'])->nullable();
            $table->json('evaluation_scores')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('assigned_at');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kms_reviews');
    }
};
