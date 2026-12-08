<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('kms_attachments')) {
            return;
        }

        Schema::create('kms_attachments', function (Blueprint $table) {
            $table->uuid('attachment_id')->primary();
            $table->foreignUuid('knowledge_id')->constrained('kms_knowledge', 'knowledge_id')->cascadeOnDelete();
            $table->foreignUuid('uploaded_by')->constrained('pengguna', 'pengguna_id');
            $table->string('disk', 30)->default('private');
            $table->string('file_path', 500);
            $table->string('original_name', 255);
            $table->string('mime_type', 100);
            $table->string('file_extension', 16);
            $table->unsignedBigInteger('file_size_bytes');
            $table->char('sha256_checksum', 64);
            $table->unsignedInteger('revision_number')->default(1)->index();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kms_attachments');
    }
};
