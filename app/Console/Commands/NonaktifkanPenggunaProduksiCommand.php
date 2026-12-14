<?php

namespace App\Console\Commands;

use App\Models\Pengguna;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;

class NonaktifkanPenggunaProduksiCommand extends Command
{
    use ConfirmableTrait;

    private const AKUN_DIKECUALIKAN = [
        'super_admin',
        'testing_admin',
        'testing_komunitas',
        'testing_peserta',
    ];

    protected $signature = 'pengguna:nonaktifkan-kecuali-evaluasi
        {--dry-run : Simulasi tanpa mengubah database}
        {--force : Jalankan tanpa konfirmasi interaktif}';

    protected $description = 'Menonaktifkan seluruh akun pengguna kecuali 4 kredensial evaluasi dan mencabut token aktifnya';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $placeholders = implode(',', array_fill(0, count(self::AKUN_DIKECUALIKAN), '?'));

        $exemptUsers = Pengguna::query()
            ->whereRaw("LOWER(TRIM(nip)) IN ({$placeholders})", self::AKUN_DIKECUALIKAN)
            ->get(['pengguna_id', 'nip', 'nama_lengkap', 'peran', 'status']);

        $foundMap = $exemptUsers->keyBy(fn (Pengguna $u) => strtolower(trim((string) $u->nip)));
        $missing = array_values(array_diff(self::AKUN_DIKECUALIKAN, $foundMap->keys()->all()));

        $this->table(
            ['Username (NIP)', 'Nama', 'Peran', 'Status'],
            array_map(function (string $nip) use ($foundMap) {
                $user = $foundMap->get($nip);

                return $user
                    ? [$user->nip, $user->nama_lengkap, $user->peran, $user->status]
                    : [$nip, '-', '-', 'TIDAK DITEMUKAN'];
            }, self::AKUN_DIKECUALIKAN)
        );

        if (! empty($missing)) {
            $this->warn('Akun dikecualikan tidak ditemukan di database: ' . implode(', ', $missing));
        }

        if ($exemptUsers->isEmpty() && ! $dryRun) {
            $this->error('Dibatalkan: Tidak satu pun dari 4 akun dikecualikan ditemukan di database.');

            return self::FAILURE;
        }

        $exemptIds = $exemptUsers->pluck('pengguna_id')->all();
        $morphClass = (new Pengguna())->getMorphClass();

        $targetQuery = Pengguna::query()
            ->where('status', 'aktif')
            ->whereRaw("LOWER(TRIM(nip)) NOT IN ({$placeholders})", self::AKUN_DIKECUALIKAN);

        $tokenQuery = PersonalAccessToken::query()
            ->where('tokenable_type', $morphClass)
            ->when(! empty($exemptIds), fn ($q) => $q->whereNotIn('tokenable_id', $exemptIds));

        $targetCount = (clone $targetQuery)->count();
        $tokenCount = (clone $tokenQuery)->count();

        $this->line("Environment: {$this->getLaravel()->environment()}");
        $this->line("Akun aktif yang akan dinonaktifkan: {$targetCount}");
        $this->line("Token sesi aktif yang akan dicabut: {$tokenCount}");

        if ($dryRun) {
            $this->warn('Mode dry-run: Tidak ada perubahan yang disimpan ke database.');

            return self::SUCCESS;
        }

        if ($targetCount === 0 && $tokenCount === 0) {
            $this->info('Tidak ada akun aktif atau token di luar 4 kredensial evaluasi.');

            return self::SUCCESS;
        }

        if (! $this->confirmToProceed("Aksi ini akan menonaktifkan {$targetCount} akun pengguna di environment {$this->getLaravel()->environment()}", fn () => true)) {
            return self::FAILURE;
        }

        [$deactivated, $revoked] = DB::transaction(function () use ($targetQuery, $tokenQuery) {
            $deactivated = $targetQuery->update([
                'status' => 'nonaktif',
                'diperbarui_pada' => now(),
            ]);

            $revoked = $tokenQuery->delete();

            return [$deactivated, $revoked];
        });

        Log::warning('NonaktifkanPenggunaProduksiCommand dieksekusi', [
            'environment' => $this->getLaravel()->environment(),
            'dinonaktifkan' => $deactivated,
            'token_dicabut' => $revoked,
            'dikecualikan' => self::AKUN_DIKECUALIKAN,
        ]);

        $this->info("Selesai. {$deactivated} akun dinonaktifkan dan {$revoked} token dicabut.");

        return self::SUCCESS;
    }
}
