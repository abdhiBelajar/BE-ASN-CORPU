<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('validasi_pembelajaran', function (Blueprint $table) {
            $table->id('validasi_id');
            $table->unsignedBigInteger('pembelajaran_id');
            $table->foreignUuid('divalidasi_oleh_pengguna_id')->constrained('pengguna', 'pengguna_id')->cascadeOnDelete();
            $table->enum('status_validasi', ['diajukan', 'disetujui', 'ditolak']);
            $table->text('catatan')->nullable();
            $table->timestamp('divalidasi_pada')->useCurrent();

            $table->foreign('pembelajaran_id')->references('pembelajaran_id')->on('pembelajaran')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('validasi_pembelajaran');
    }
};
