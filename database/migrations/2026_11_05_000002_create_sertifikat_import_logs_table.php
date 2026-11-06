<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('sertifikat_import_logs', function (Blueprint $table) {
            $table->uuid('import_id')->primary();
            $table->unsignedBigInteger('pembelajaran_id')->index();
            $table->uuid('diunggah_oleh')->nullable();
            $table->string('nama_file_asli', 255);
            $table->enum('status_proses', ['processing', 'completed', 'failed'])->default('completed');
            $table->unsignedInteger('total_file_ditemukan')->default(0);
            $table->unsignedInteger('total_berhasil')->default(0);
            $table->unsignedInteger('total_gagal')->default(0);
            $table->json('detail_hasil_json')->nullable();
            $table->timestamp('dibuat_pada')->useCurrent();
            $table->timestamp('selesai_pada')->nullable();

            $table->foreign('pembelajaran_id')->references('pembelajaran_id')->on('pembelajaran')->onDelete('cascade');
            $table->foreign('diunggah_oleh')->references('pengguna_id')->on('pengguna')->onDelete('set null');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sertifikat_import_logs');
    }
};

