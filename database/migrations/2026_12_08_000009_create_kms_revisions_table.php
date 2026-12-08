<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('kms_revisions')) {
            return;
        }

        Schema::create('kms_revisions', function (Blueprint $table) {
            $table->uuid('revision_id')->primary();
            $table->foreignUuid('knowledge_id')->constrained('kms_knowledge', 'knowledge_id')->cascadeOnDelete();
            $table->foreignUuid('created_by')->constrained('pengguna', 'pengguna_id');
            $table->unsignedInteger('version_number');
            $table->string('title_snapshot', 255);
            $table->text('summary_snapshot');
            $table->longText('content_body_snapshot')->nullable();
            $table->json('metadata_snapshot');
            $table->text('revision_summary')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['knowledge_id', 'version_number'], 'uq_kms_revision_version');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kms_revisions');
    }
};
