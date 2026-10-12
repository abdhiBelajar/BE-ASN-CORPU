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
        Schema::create('tb_log_aktivitas', function (Blueprint $table) {
            $table->id('log_id');
            
            // Relasi ke tabel pengguna (UUID)
            $table->foreignUuid('pengguna_id')
                ->nullable()
                ->constrained('pengguna', 'pengguna_id')
                ->nullOnDelete();

            // Snapshot identitas aktor (mencegah data historis hilang jika user terhapus)
            $table->string('nip', 30)->nullable()->index();
            $table->string('nama_pengguna', 150)->nullable();
            $table->string('peran', 50)->nullable();
            $table->string('kode_ukerja', 50)->nullable()->index();
            $table->string('unit_kerja', 200)->nullable();

            // Klasifikasi Log
            $table->string('module', 50)->index(); // Contoh: AUTH, PENGGUNA, PEMBELAJARAN, APPROVAL, SERTIFIKAT
            $table->string('action', 50)->index(); // Contoh: LOGIN, LOGOUT, CREATE, UPDATE, DELETE, APPROVE, REJECT
            $table->enum('status', ['sukses', 'gagal'])->default('sukses')->index();
            $table->enum('severity', ['info', 'warning', 'danger'])->default('info');
            $table->text('description')->nullable();

            // Referensi Objek Terkait (Opsional)
            $table->string('subject_type', 100)->nullable(); // Nama Model, misal: App\Models\Pembelajaran
            $table->string('subject_id', 50)->nullable();   // ID dari objek terkait

            // Konteks Jaringan & Permintaan
            $table->string('method', 10)->nullable(); // GET, POST, PUT, DELETE
            $table->text('url')->nullable();
            $table->ipAddress('ip_address')->nullable();
            $table->text('user_agent')->nullable();

            // Audit Perubahan State Data (JSON)
            $table->json('old_data')->nullable();
            $table->json('new_data')->nullable();

            // Timestamp (dibuat_pada)
            $table->timestamp('dibuat_pada')->useCurrent()->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tb_log_aktivitas');
    }
};
