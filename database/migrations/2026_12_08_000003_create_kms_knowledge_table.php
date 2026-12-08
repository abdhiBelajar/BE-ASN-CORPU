<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('kms_knowledge')) {
            return;
        }

        Schema::create('kms_knowledge', function (Blueprint $table) {
            $table->uuid('knowledge_id')->primary();
            $table->string('document_code', 30)->unique();
            $table->foreignUuid('contributor_id')->constrained('pengguna', 'pengguna_id');
            $table->foreignId('category_id')->constrained('kms_categories', 'category_id');
            $table->string('title', 255);
            $table->string('slug', 280)->unique();
            $table->text('summary');
            $table->longText('content_body')->nullable();
            $table->enum('content_type', ['pdf', 'video', 'article', 'external_link'])->index();
            $table->string('youtube_url', 500)->nullable();
            $table->string('youtube_video_id', 32)->nullable();
            $table->string('external_url', 500)->nullable();
            $table->text('source_reference')->nullable();
            $table->string('thumbnail_path', 255)->nullable();
            $table->string('contributor_unit_kerja', 200)->nullable()->index();
            $table->enum('status', [
                'draft',
                'submitted',
                'under_review',
                'revision_requested',
                'resubmitted',
                'approved',
                'rejected',
                'published',
                'archived',
            ])->default('draft')->index();
            $table->enum('visibility', ['public', 'internal_asn'])->default('public')->index();
            $table->unsignedInteger('current_version')->default(1);
            $table->unsignedBigInteger('views_count')->default(0)->index();
            $table->unsignedBigInteger('downloads_count')->default(0);
            $table->text('rejection_reason')->nullable();
            $table->foreignUuid('approved_by')->nullable()->constrained('pengguna', 'pengguna_id')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignUuid('rejected_by')->nullable()->constrained('pengguna', 'pengguna_id')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->foreignUuid('published_by')->nullable()->constrained('pengguna', 'pengguna_id')->nullOnDelete();
            $table->timestamp('published_at')->nullable()->index();
            $table->foreignUuid('archived_by')->nullable()->constrained('pengguna', 'pengguna_id')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'visibility', 'published_at', 'category_id'], 'idx_kms_public_catalog');

            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->fullText(['title', 'summary'], 'idx_kms_knowledge_fulltext');
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kms_knowledge');
    }
};
