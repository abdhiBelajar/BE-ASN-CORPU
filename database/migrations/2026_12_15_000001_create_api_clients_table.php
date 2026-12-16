<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tb_api_clients', function (Blueprint $table) {
            $table->id('client_id');

            // Identitas Aplikasi Client
            $table->string('nama_aplikasi', 150);
            $table->string('kode_aplikasi', 60)->unique();
            $table->string('instansi_pemilik', 150)->nullable();
            $table->string('pic_nama', 120)->nullable();
            $table->string('pic_kontak', 100)->nullable();
            $table->text('deskripsi')->nullable();

            // Kredensial Token (1 Client = 1 Token)
            $table->string('token_hash', 64)->unique();
            $table->string('token_prefix', 20);

            // Hak Akses Endpoint (Array of scopes)
            $table->json('scopes');

            // Status & Tracking Ringan
            $table->enum('status', ['aktif', 'nonaktif'])->default('aktif')->index();
            $table->timestamp('terakhir_digunakan_pada')->nullable();

            // Relasi ke Root pembuat (UUID sesuai tabel pengguna)
            $table->foreignUuid('dibuat_oleh_pengguna_id')
                ->nullable()
                ->constrained('pengguna', 'pengguna_id')
                ->nullOnDelete();

            $table->timestamp('dibuat_pada')->nullable();
            $table->timestamp('diperbarui_pada')->nullable();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tb_api_clients');
    }
};
