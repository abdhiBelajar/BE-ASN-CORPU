<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('kms_guidelines')) {
            return;
        }

        Schema::create('kms_guidelines', function (Blueprint $table) {
            $table->id('guideline_id');
            $table->enum('section_key', ['general', 'content_quality', 'video_guide', 'pdf_guide'])->unique();
            $table->string('title', 180);
            $table->string('subtitle', 255)->nullable();
            $table->longText('content_body');
            $table->json('checklist_items')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('updated_by')->nullable()->constrained('pengguna', 'pengguna_id')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kms_guidelines');
    }
};
