<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('kms_reviewers')) {
            return;
        }

        Schema::create('kms_reviewers', function (Blueprint $table) {
            $table->id('kms_reviewer_id');
            $table->foreignUuid('pengguna_id')->unique()->constrained('pengguna', 'pengguna_id')->cascadeOnDelete();
            $table->string('expertise_area', 200)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->foreignUuid('appointed_by')->constrained('pengguna', 'pengguna_id');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kms_reviewers');
    }
};
