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
        $now = now();
        $exists = DB::table('kategori_kursus')
            ->where('nama_kategori', 'Pendidikan Antikorupsi (KPK)')
            ->exists();

        if (!$exists) {
            DB::table('kategori_kursus')->insert([
                'nama_kategori' => 'Pendidikan Antikorupsi (KPK)',
                'deskripsi' => 'Program pembelajaran dan edukasi nilai-nilai antikorupsi, kepatuhan gratifikasi, dan integritas bekerja sama dengan KPK RI.',
                'dibuat_pada' => $now,
                'diperbarui_pada' => $now,
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('kategori_kursus')
            ->where('nama_kategori', 'Pendidikan Antikorupsi (KPK)')
            ->delete();
    }
};
