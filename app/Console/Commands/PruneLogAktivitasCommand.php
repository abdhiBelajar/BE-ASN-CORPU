<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\LogAktivitas;

class PruneLogAktivitasCommand extends Command
{
    protected $signature = 'log:prune {--days=365 : Jumlah hari retensi log}';
    protected $description = 'Menghapus log aktivitas yang telah melampaui masa retensi';

    public function handle(): int
    {
        $days = (int) $this->option('days');
        $batasWaktu = now()->subDays($days);

        $totalTerhapus = LogAktivitas::where('dibuat_pada', '<', $batasWaktu)->delete();

        $this->info("Berhasil membersihkan {$totalTerhapus} catatan log yang lebih tua dari {$days} hari.");
        return self::SUCCESS;
    }
}
