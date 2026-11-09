<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('materi', function (Blueprint $table) {
            if (!Schema::hasColumn('materi', 'gunakan_tombol_selesai')) {
                $table->boolean('gunakan_tombol_selesai')->default(true)->after('durasi_menit');
            }
            if (!Schema::hasColumn('materi', 'waktu_muncul_tombol_menit')) {
                $table->unsignedInteger('waktu_muncul_tombol_menit')->nullable()->after('gunakan_tombol_selesai');
            }
        });

        DB::table('materi')
            ->whereNull('waktu_muncul_tombol_menit')
            ->update([
                'gunakan_tombol_selesai' => true,
                'waktu_muncul_tombol_menit' => DB::raw('GREATEST(1, COALESCE(durasi_menit, 1))'),
            ]);
    }

    public function down(): void
    {
        Schema::table('materi', function (Blueprint $table) {
            $columns = [];
            if (Schema::hasColumn('materi', 'waktu_muncul_tombol_menit')) {
                $columns[] = 'waktu_muncul_tombol_menit';
            }
            if (Schema::hasColumn('materi', 'gunakan_tombol_selesai')) {
                $columns[] = 'gunakan_tombol_selesai';
            }
            if (!empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }
};

