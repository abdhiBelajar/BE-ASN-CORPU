<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Pembelajaran;
use App\Models\Sertifikat;
use App\Services\CertificateService;
use App\Services\KpkCertificateCooldown;
use Illuminate\Support\Facades\Storage;
use Carbon\Carbon;

class ResetKpkTteCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'cert:reset-kpk-tte
                            {--course-id= : ID Kursus KPK spesifik yang ingin ditarik kembali sertifikatnya}
                            {--limit= : Jumlah sertifikat yang ingin di-reset (contoh: 10)}
                            {--all : Tarik kembali seluruh sertifikat signed pada kursus KPK yang dipilih}
                            {--drafts : Regenerasi seluruh berkas draft sertifikat KPK (belum signed) ke format template terbaru}
                            {--force : Jalankan langsung tanpa pertanyaan konfirmasi}';

    /**
     * The console command description.
     */
    protected $description = 'Menarik kembali sertifikat KPK yang sudah berstatus signed (TTE) ke status draft_ready atau meregenerasi berkas draft ke template terbaru';

    public function handle(CertificateService $certService): int
    {
        $this->info('========================================================================');
        $this->info('  MANAJEMEN & REGENERASI DRAFT SERTIFIKAT KPK (PENDING TTE / TEMPLATE)  ');
        $this->info('========================================================================');
        $this->line('');

        $courseId = $this->option('course-id');
        $limit = $this->option('limit') ? (int)$this->option('limit') : null;
        $isAll = (bool)$this->option('all');
        $isDraftsOnly = (bool)$this->option('drafts');
        $force = (bool)$this->option('force');

        // 1. Cari kursus KPK
        $courseQuery = Pembelajaran::query();
        if ($courseId) {
            $courseQuery->where('pembelajaran_id', $courseId);
        }

        $kpkCourses = $courseQuery->get()->filter(fn($p) => $p->isKpkCourse());

        if ($kpkCourses->isEmpty()) {
            $this->error('Tidak ditemukan kursus dengan kategori KPK' . ($courseId ? " dengan ID {$courseId}." : '.'));
            return 1;
        }

        $courseIds = $kpkCourses->pluck('pembelajaran_id')->toArray();

        // Mode Khusus: Regenerasi seluruh berkas draft KPK ke template terbaru
        if ($isDraftsOnly) {
            $draftQuery = Sertifikat::whereHas('pendaftaran', function ($q) use ($courseIds) {
                $q->whereIn('pembelajaran_id', $courseIds);
            })
            ->where('status_tte', '!=', Sertifikat::STATUS_SIGNED)
            ->with(['pendaftaran.pengguna', 'pendaftaran.pembelajaran']);

            if ($limit && $limit > 0) {
                $draftQuery->limit($limit);
            }

            $drafts = $draftQuery->get();
            if ($drafts->isEmpty()) {
                $this->warn('Tidak ditemukan berkas draft sertifikat KPK yang perlu diregenerasi.');
                return 0;
            }

            $this->info("Menemukan {$drafts->count()} sertifikat draft KPK yang akan diregenerasi dengan template terbaru...");
            $progressBar = $this->output->createProgressBar($drafts->count());
            $progressBar->start();

            $regeneratedCount = 0;
            foreach ($drafts as $draft) {
                try {
                    $certService->generateAndStoreDraftPdf($draft);
                    $regeneratedCount++;
                } catch (\Throwable $e) {
                    $this->error("\nGagal regenerasi draft NIP {$draft->nip_snapshot}: " . $e->getMessage());
                }
                $progressBar->advance();
            }

            $progressBar->finish();
            $this->newLine(2);
            $this->info("Berhasil meregenerasi {$regeneratedCount} berkas draft KPK ke format template terbaru!");
            return 0;
        }

        // 2. Query sertifikat berstatus signed yang sudah dikirim ke peserta
        $certQuery = Sertifikat::whereHas('pendaftaran', function ($q) use ($courseIds) {
            $q->whereIn('pembelajaran_id', $courseIds);
        })
        ->where('status_tte', Sertifikat::STATUS_SIGNED)
        ->with(['pendaftaran.pengguna', 'pendaftaran.pembelajaran']);

        if ($limit && $limit > 0 && !$isAll) {
            $certQuery->limit($limit);
        }

        $certs = $certQuery->get();

        if ($certs->isEmpty()) {
            $this->warn('Tidak ada sertifikat berstatus "signed" (sudah TTE) yang ditemukan pada kursus KPK yang dipilih.');
            $this->line('Seluruh sertifikat saat ini mungkin sudah berstatus draft atau belum terbit.');
            return 0;
        }

        $this->info("Menemukan {$certs->count()} sertifikat berstatus signed yang siap ditarik kembali ke antrean TTE:");
        $this->line('');

        $tableData = [];
        foreach ($certs as $idx => $cert) {
            $pemb = $cert->pendaftaran?->pembelajaran;
            $tableData[] = [
                'No' => $idx + 1,
                'NIP' => $cert->nip_snapshot ?? '-',
                'Nama Peserta' => $cert->nama_lengkap_snapshot ?? 'Peserta',
                'No. Sertifikat' => $cert->nomor_sertifikat ?? '-',
                'Status Awal' => $cert->status_tte,
                'Status Target' => Sertifikat::STATUS_DRAFT_READY,
                'Pelatihan' => substr($pemb?->judul_pembelajaran ?? '-', 0, 30),
            ];
        }

        $this->table(['No', 'NIP', 'Nama Peserta', 'No. Sertifikat', 'Status Awal', 'Status Target', 'Pelatihan'], $tableData);
        $this->line('');

        if (!$force && !$this->confirm("Apakah Anda yakin ingin menarik kembali {$certs->count()} sertifikat di atas ke status DRAFT (Pending TTE)?\n(Status kelulusan peserta dan nilai post-test TIDAK AKAN DIHAPUS, peserta tidak perlu mengulang kursus)", true)) {
            $this->warn('Operasi dibatalkan.');
            return 0;
        }

        $this->line('');
        $this->info('Memproses penarikan kembali sertifikat & meregenerasi draft terkompresi...');

        $progressBar = $this->output->createProgressBar($certs->count());
        $progressBar->start();

        $successCount = 0;
        $failedCount = 0;

        foreach ($certs as $cert) {
            try {
                // Hapus berkas signed fisik dari disk private jika ada
                if (!empty($cert->signed_file_path) && Storage::disk('local')->exists($cert->signed_file_path)) {
                    Storage::disk('local')->delete($cert->signed_file_path);
                }

                $pendaftaran = $cert->pendaftaran;
                $completedAt = $pendaftaran?->diselesaikan_pada ? Carbon::parse($pendaftaran->diselesaikan_pada) : now();
                $tersediaPada = $completedAt->copy()->addDays(KpkCertificateCooldown::COOLDOWN_DAYS);

                // Update record sertifikat kembali ke draft
                $cert->status_tte = Sertifikat::STATUS_DRAFT_READY;
                $cert->signed_file_path = null;
                $cert->signed_file_hash = null;
                $cert->ditandatangani_pada = null;
                $cert->diimport_oleh = null;
                $cert->diekspor_tte_pada = null;
                $cert->tautan_berkas = '-';
                $cert->tersedia_untuk_peserta_pada = $tersediaPada;
                $cert->save();

                // Regenerasi draft PDF dengan template JPEG terkompresi baru (~400 KB)
                $certService->generateAndStoreDraftPdf($cert);

                $successCount++;
            } catch (\Throwable $e) {
                $failedCount++;
                $this->error("\nError NIP {$cert->nip_snapshot}: " . $e->getMessage());
            }
            $progressBar->advance();
        }

        $progressBar->finish();
        $this->newLine(2);

        $this->info('========================================================================');
        $this->info("  BERHASIL MENARIK {$successCount} SERTIFIKAT KEMBALI KE STATUS PENDING TTE!  ");
        $this->info('========================================================================');
        $this->line('');
        $this->line('Dampak dan Langkah Selanjutnya:');
        $this->line('1. Status kelulusan peserta (Lulus 100%) dan nilai ujian tetap aman tanpa perubahan.');
        $this->line('2. Pada menu Admin BKPSDM > Monitoring & Laporan:');
        $this->line("   - Jumlah 'Pending TTE' kini bertambah sebanyak {$successCount} berkas.");
        $this->line('   - Tombol \"Ekspor Berkas TTE (.ZIP)\" dapat langsung digunakan untuk mengekspor batch 10 berkas.');
        $this->line('   - Tiap berkas PDF yang dihasilkan otomatis menggunakan kompresi baru (~400 KB).');
        $this->line('3. Setelah pengujian di B-Sign selesai, Anda dapat mengimpor kembali berkas signed via modal \"Unggah Sertifikat TTE B-Sign\".');

        return 0;
    }
}

