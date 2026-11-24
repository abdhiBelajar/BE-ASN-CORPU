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
        // 1. Tambahkan kolom memerlukan_tte pada tabel komunitas
        if (Schema::hasTable('komunitas') && !Schema::hasColumn('komunitas', 'memerlukan_tte')) {
            Schema::table('komunitas', function (Blueprint $table) {
                $table->boolean('memerlukan_tte')
                    ->default(false)
                    ->after('status')
                    ->comment('Apakah pelatihan di komunitas ini secara default memerlukan sertifikat ber-TTE B-Sign (2 halaman dengan Lampiran JP)');
            });
        }

        // 2. Tambahkan kolom memerlukan_tte pada tabel pembelajaran
        if (Schema::hasTable('pembelajaran') && !Schema::hasColumn('pembelajaran', 'memerlukan_tte')) {
            Schema::table('pembelajaran', function (Blueprint $table) {
                $table->boolean('memerlukan_tte')
                    ->nullable()
                    ->default(null)
                    ->after('status')
                    ->comment('Override TTE: null = ikuti setting komunitas, true = wajib TTE 2 halaman, false = sertifikat reguler 1 halaman');
            });
        }

        // 3. Backfill data eksisting agar kompatibel 100% tanpa mengubah perilaku yang sudah ada
        // A. Set Komunitas Perbendaharaan & BLUD menjadi memerlukan_tte = true
        DB::table('komunitas')
            ->where(function ($query) {
                $query->where('nama_komunitas', 'LIKE', '%PERBENDAHARAAN%')
                    ->orWhere('nama_komunitas', 'LIKE', '%BADAN LAYANAN UMUM%')
                    ->orWhere('nama_komunitas', 'LIKE', '%BLUD%');
            })
            ->update(['memerlukan_tte' => true]);

        // B. Set kursus yang berada pada komunitas ber-TTE menjadi memerlukan_tte = true
        $tteKomunitasIds = DB::table('komunitas')
            ->where('memerlukan_tte', true)
            ->pluck('komunitas_id')
            ->toArray();

        if (!empty($tteKomunitasIds)) {
            DB::table('pembelajaran')
                ->whereIn('komunitas_id', $tteKomunitasIds)
                ->update(['memerlukan_tte' => true]);
        }

        // C. Set kursus KPK eksisting menjadi memerlukan_tte = true
        DB::table('pembelajaran')
            ->where(function ($query) {
                $query->where('judul_pembelajaran', 'LIKE', '%KPK%')
                    ->orWhere('judul_pembelajaran', 'LIKE', '%ACLC%')
                    ->orWhere('judul_pembelajaran', 'LIKE', '%KORUPSI%');
            })
            ->update(['memerlukan_tte' => true]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('pembelajaran') && Schema::hasColumn('pembelajaran', 'memerlukan_tte')) {
            Schema::table('pembelajaran', function (Blueprint $table) {
                $table->dropColumn('memerlukan_tte');
            });
        }

        if (Schema::hasTable('komunitas') && Schema::hasColumn('komunitas', 'memerlukan_tte')) {
            Schema::table('komunitas', function (Blueprint $table) {
                $table->dropColumn('memerlukan_tte');
            });
        }
    }
};
