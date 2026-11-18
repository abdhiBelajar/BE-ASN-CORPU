<?php

namespace App\Console\Commands;

use App\Models\LogAktivitas;
use App\Services\LogAktivitasService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PruneLogAktivitasCommand extends Command
{
    protected $signature = 'log:prune 
        {--days= : Jumlah hari retensi log (opsional, misal: 30 untuk 1 bulan)}
        {--months= : Jumlah bulan retensi log (opsional, misal: 1 untuk 1 bulan)}
        {--batch=1000 : Ukuran batch pembersihan untuk mencegah lock database}
        {--dry-run : Menjalankan simulasi perhitungan tanpa menghapus log}';

    protected $description = 'Menghapus log aktivitas yang telah melampaui masa retensi secara aman dan bertahap';

    public function handle(): int
    {
        $daysOption = $this->option('days');
        $monthsOption = $this->option('months');
        $batchSize = (int) ($this->option('batch') ?: 1000);
        $isDryRun = (bool) $this->option('dry-run');

        if ($batchSize < 10) {
            $batchSize = 10;
        }

        if ($monthsOption !== null) {
            $months = filter_var($monthsOption, FILTER_VALIDATE_INT);
            if ($months === false || $months <= 0) {
                $this->error('Nilai opsi --months harus berupa angka bulat positif lebih besar dari 0.');
                return self::FAILURE;
            }
            $cutoffDate = now()->subMonthsNoOverflow($months);
            $retensiLabel = "{$months} bulan";
        } elseif ($daysOption !== null) {
            $days = filter_var($daysOption, FILTER_VALIDATE_INT);
            if ($days === false || $days <= 0) {
                $this->error('Nilai opsi --days harus berupa angka bulat positif lebih besar dari 0.');
                return self::FAILURE;
            }
            $cutoffDate = now()->subDays($days);
            $retensiLabel = "{$days} hari";
        } else {
            $defaultDays = (int) config('logging.activity_log_retention_days', 30);
            if ($defaultDays <= 0) {
                $defaultDays = 30;
            }
            $cutoffDate = now()->subDays($defaultDays);
            $retensiLabel = "{$defaultDays} hari (default 1 bulan)";
        }

        if ($isDryRun) {
            $estimasiTerhapus = LogAktivitas::where('dibuat_pada', '<', $cutoffDate)->count();
            $this->info("[SIMULASI] Ditemukan {$estimasiTerhapus} catatan log aktivitas yang lebih tua dari {$retensiLabel} (batas waktu: {$cutoffDate->toDateTimeString()}). Tidak ada data yang dihapus.");
            return self::SUCCESS;
        }

        $totalTerhapus = LogAktivitasService::pruneLogs($cutoffDate, $batchSize);

        Log::info("PruneLogAktivitasCommand: Berhasil membersihkan {$totalTerhapus} log aktivitas lebih tua dari {$retensiLabel} (cutoff: {$cutoffDate->toDateTimeString()}).");
        $this->info("Berhasil membersihkan {$totalTerhapus} catatan log aktivitas yang lebih tua dari {$retensiLabel}.");

        return self::SUCCESS;
    }
}
