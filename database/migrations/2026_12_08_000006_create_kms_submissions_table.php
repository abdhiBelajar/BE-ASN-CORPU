<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('kms_submissions')) {
            return;
        }

        Schema::create('kms_submissions', function (Blueprint $table) {
            $table->uuid('submission_id')->primary();
            $table->foreignUuid('knowledge_id')->constrained('kms_knowledge', 'knowledge_id')->cascadeOnDelete();
            $table->foreignUuid('submitted_by')->constrained('pengguna', 'pengguna_id');
            $table->unsignedInteger('submission_cycle')->default(1);
            $table->unsignedInteger('revision_number');
            $table->string('status', 40)->index();
            $table->text('contributor_notes')->nullable();
            $table->text('admin_notes')->nullable();
            $table->foreignUuid('triaged_by')->nullable()->constrained('pengguna', 'pengguna_id')->nullOnDelete();
            $table->timestamp('triaged_at')->nullable();
            $table->foreignUuid('decided_by')->nullable()->constrained('pengguna', 'pengguna_id')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['knowledge_id', 'submission_cycle'], 'uq_kms_submission_cycle');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kms_submissions');
    }
};
