<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tb_backup_sertifikat_tte', function (Blueprint $table) {
            $table->bigIncrements('backup_tte_id');
            $table->string('nama_file', 255);
            $table->string('lokasi_penyimpanan', 500);
            $table->unsignedBigInteger('ukuran_bytes')->default(0);
            $table->enum('cakupan', ['semua', 'pembelajaran', 'komunitas', 'rentang_tanggal'])->default('semua');
            $table->unsignedBigInteger('filter_pembelajaran_id')->nullable()->index();
            $table->unsignedBigInteger('filter_komunitas_id')->nullable()->index();
            $table->date('filter_tanggal_mulai')->nullable();
            $table->date('filter_tanggal_selesai')->nullable();
            $table->string('label_cakupan', 255)->nullable();
            $table->unsignedInteger('total_sertifikat_terdata')->default(0);
            $table->unsignedInteger('total_berkas_dikemas')->default(0);
            $table->unsignedInteger('total_berkas_hilang')->default(0);
            $table->unsignedInteger('total_hash_mismatch')->default(0);
            $table->enum('tipe_backup', ['manual', 'otomatis'])->default('manual');
            $table->enum('status', ['berjalan', 'sukses', 'gagal'])->default('berjalan')->index();
            $table->text('pesan_error')->nullable();
            $table->string('checksum_hash', 64)->nullable()->comment('SHA-256 Checksum Arsip ZIP');
            $table->json('ringkasan_json')->nullable();
            $table->foreignUuid('dibuat_oleh_pengguna_id')
                ->nullable()
                ->constrained('pengguna', 'pengguna_id')
                ->nullOnDelete();
            $table->timestamp('terakhir_diverifikasi_pada')->nullable();
            $table->enum('status_verifikasi_terakhir', ['valid', 'corrupt', 'missing'])->nullable();
            $table->timestamp('dibuat_pada')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tb_backup_sertifikat_tte');
    }
};
