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
        Schema::create('tb_backup_database', function (Blueprint $table) {
            $table->bigIncrements('backup_id');
            $table->string('nama_file');
            $table->string('lokasi_penyimpanan');
            $table->unsignedBigInteger('ukuran_bytes')->default(0);
            $table->enum('tipe_backup', ['manual', 'otomatis'])->default('manual');
            $table->enum('status', ['berjalan', 'sukses', 'gagal'])->default('berjalan');
            $table->text('pesan_error')->nullable();
            $table->foreignUuid('dibuat_oleh_pengguna_id')->nullable()->constrained('pengguna', 'pengguna_id')->nullOnDelete();
            $table->string('checksum_hash', 64)->nullable()->comment('SHA-256 Checksum');
            $table->timestamp('dibuat_pada')->useCurrent();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tb_backup_database');
    }
};
