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
        // 1. Tambah kolom butuh_persetujuan pada tabel pembelajaran
        Schema::table('pembelajaran', function (Blueprint $table) {
            if (!Schema::hasColumn('pembelajaran', 'butuh_persetujuan')) {
                $table->boolean('butuh_persetujuan')->default(false)->after('nilai_kelulusan');
            }
        });

        // 2. Tambah kolom status_persetujuan dan metadata persetujuan pada tabel pendaftaran_pembelajaran
        Schema::table('pendaftaran_pembelajaran', function (Blueprint $table) {
            if (!Schema::hasColumn('pendaftaran_pembelajaran', 'status_persetujuan')) {
                $table->enum('status_persetujuan', ['menunggu', 'disetujui', 'ditolak'])
                    ->nullable()
                    ->default(null)
                    ->after('status_pendaftaran');
            }

            if (!Schema::hasColumn('pendaftaran_pembelajaran', 'catatan_request')) {
                $table->text('catatan_request')->nullable()->after('status_persetujuan');
            }

            if (!Schema::hasColumn('pendaftaran_pembelajaran', 'catatan_persetujuan')) {
                $table->text('catatan_persetujuan')->nullable()->after('catatan_request');
            }

            if (!Schema::hasColumn('pendaftaran_pembelajaran', 'disetujui_oleh_pengguna_id')) {
                $table->foreignUuid('disetujui_oleh_pengguna_id')
                    ->nullable()
                    ->after('catatan_persetujuan')
                    ->constrained('pengguna', 'pengguna_id')
                    ->nullOnDelete();
            }

            if (!Schema::hasColumn('pendaftaran_pembelajaran', 'disetujui_pada')) {
                $table->timestamp('disetujui_pada')->nullable()->after('disetujui_oleh_pengguna_id');
            }
        });

        // 3. Set pendaftaran eksisting agar otomatis disetujui (backwards-compatible)
        DB::table('pendaftaran_pembelajaran')
            ->whereNull('status_persetujuan')
            ->update([
                'status_persetujuan' => 'disetujui',
                'disetujui_pada' => now()
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('pendaftaran_pembelajaran', function (Blueprint $table) {
            if (Schema::hasColumn('pendaftaran_pembelajaran', 'disetujui_oleh_pengguna_id')) {
                $table->dropForeign(['disetujui_oleh_pengguna_id']);
            }
            $columnsToDrop = [];
            foreach (['status_persetujuan', 'catatan_request', 'catatan_persetujuan', 'disetujui_oleh_pengguna_id', 'disetujui_pada'] as $col) {
                if (Schema::hasColumn('pendaftaran_pembelajaran', $col)) {
                    $columnsToDrop[] = $col;
                }
            }
            if (!empty($columnsToDrop)) {
                $table->dropColumn($columnsToDrop);
            }
        });

        Schema::table('pembelajaran', function (Blueprint $table) {
            if (Schema::hasColumn('pembelajaran', 'butuh_persetujuan')) {
                $table->dropColumn('butuh_persetujuan');
            }
        });
    }
};
