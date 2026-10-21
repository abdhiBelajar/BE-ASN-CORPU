<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Jadikan dibuat_oleh_pengguna_id nullable agar pendaftaran dari landing page bisa dilakukan oleh tamu/pengguna
        try {
            DB::statement("ALTER TABLE komunitas MODIFY COLUMN dibuat_oleh_pengguna_id CHAR(36) NULL");
        } catch (\Throwable $e) {
            // Fallback jika bukan MySQL
        }

        // 2. Perbarui enum status komunitas untuk mendukung menunggu_persetujuan dan ditolak
        try {
            DB::statement("ALTER TABLE komunitas MODIFY COLUMN status ENUM('menunggu_persetujuan', 'aktif', 'nonaktif', 'ditolak') NOT NULL DEFAULT 'aktif'");
        } catch (\Throwable $e) {
            // Fallback
        }

        // 3. Tambahkan kolom form register & approval
        Schema::table('komunitas', function (Blueprint $table) {
            if (!Schema::hasColumn('komunitas', 'nama_ketua')) {
                $table->string('nama_ketua', 100)->nullable()->after('nama_komunitas');
            }
            if (!Schema::hasColumn('komunitas', 'nip_ketua')) {
                $table->string('nip_ketua', 20)->nullable()->after('nama_ketua');
            }
            if (!Schema::hasColumn('komunitas', 'nama_admin')) {
                $table->string('nama_admin', 100)->nullable()->after('nip_ketua');
            }
            if (!Schema::hasColumn('komunitas', 'nip_admin')) {
                $table->string('nip_admin', 20)->nullable()->after('nama_admin');
            }
            if (!Schema::hasColumn('komunitas', 'jumlah_anggota')) {
                $table->unsignedInteger('jumlah_anggota')->default(0)->after('nip_admin');
            }
            if (!Schema::hasColumn('komunitas', 'alasan_penolakan')) {
                $table->text('alasan_penolakan')->nullable()->after('status');
            }
            if (!Schema::hasColumn('komunitas', 'disetujui_pada')) {
                $table->timestamp('disetujui_pada')->nullable()->after('alasan_penolakan');
            }
            if (!Schema::hasColumn('komunitas', 'disetujui_oleh_pengguna_id')) {
                $table->foreignUuid('disetujui_oleh_pengguna_id')->nullable()->after('disetujui_pada')->constrained('pengguna', 'pengguna_id')->nullOnDelete();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('komunitas', function (Blueprint $table) {
            if (Schema::hasColumn('komunitas', 'disetujui_oleh_pengguna_id')) {
                $table->dropForeign(['disetujui_oleh_pengguna_id']);
                $table->dropColumn('disetujui_oleh_pengguna_id');
            }
            $columnsToDrop = array_filter([
                'nama_ketua',
                'nip_ketua',
                'nama_admin',
                'nip_admin',
                'jumlah_anggota',
                'alasan_penolakan',
                'disetujui_pada',
            ], fn($col) => Schema::hasColumn('komunitas', $col));

            if (!empty($columnsToDrop)) {
                $table->dropColumn($columnsToDrop);
            }
        });

        try {
            DB::statement("ALTER TABLE komunitas MODIFY COLUMN status ENUM('aktif', 'nonaktif') NOT NULL DEFAULT 'aktif'");
        } catch (\Throwable $e) {}
    }
};
