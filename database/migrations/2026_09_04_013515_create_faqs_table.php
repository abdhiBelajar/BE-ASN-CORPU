<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('faq', function (Blueprint $table) {
            $table->id('faq_id');
            $table->string('pertanyaan', 255);
            $table->text('jawaban');
            $table->string('kategori', 100)->nullable();
            $table->unsignedInteger('urutan')->default(0);
            $table->foreignUuid('dibuat_oleh_pengguna_id')->constrained('pengguna', 'pengguna_id')->cascadeOnDelete();
            $table->timestamp('dibuat_pada')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('faq');
    }
};
