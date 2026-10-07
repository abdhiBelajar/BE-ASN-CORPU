<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('help_tiket', function (Blueprint $table) {
            $table->uuid('help_tiket_id')->primary();
            $table->foreignUuid('pengguna_id')->constrained('pengguna', 'pengguna_id')->cascadeOnDelete();
            $table->string('subjek', 200);
            $table->text('deskripsi');
            $table->enum('status', ['terbuka', 'diproses', 'selesai'])->default('terbuka')->index();
            $table->foreignUuid('ditangani_oleh_pengguna_id')->nullable()->constrained('pengguna', 'pengguna_id')->nullOnDelete();
            $table->timestamp('dibuat_pada')->useCurrent();
            $table->timestamp('diselesaikan_pada')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('help_tiket');
    }
};
