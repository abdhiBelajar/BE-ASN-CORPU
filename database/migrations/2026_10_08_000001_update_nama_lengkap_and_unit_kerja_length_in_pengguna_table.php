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
        Schema::table('pengguna', function (Blueprint $table) {
            $table->string('nama_lengkap', 200)->change();
            $table->string('unit_kerja', 200)->nullable()->change();
        });

        // Selaraskan juga kolom snapshot pada tabel sertifikat jika tabel ada
        if (Schema::hasTable('sertifikat')) {
            Schema::table('sertifikat', function (Blueprint $table) {
                if (Schema::hasColumn('sertifikat', 'nama_lengkap_snapshot')) {
                    $table->string('nama_lengkap_snapshot', 200)->change();
                }
                if (Schema::hasColumn('sertifikat', 'unit_kerja_snapshot')) {
                    $table->string('unit_kerja_snapshot', 200)->nullable()->change();
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('pengguna', function (Blueprint $table) {
            $table->string('nama_lengkap', 100)->change();
            $table->string('unit_kerja', 150)->nullable()->change();
        });

        if (Schema::hasTable('sertifikat')) {
            Schema::table('sertifikat', function (Blueprint $table) {
                if (Schema::hasColumn('sertifikat', 'nama_lengkap_snapshot')) {
                    $table->string('nama_lengkap_snapshot', 100)->change();
                }
                if (Schema::hasColumn('sertifikat', 'unit_kerja_snapshot')) {
                    $table->string('unit_kerja_snapshot', 150)->nullable()->change();
                }
            });
        }
    }
};
