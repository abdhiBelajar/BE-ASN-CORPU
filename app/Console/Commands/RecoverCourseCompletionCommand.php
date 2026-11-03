<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\PendaftaranPembelajaran;
use App\Models\PostTest;
use App\Models\RiwayatPostTest;
use App\Models\Sertifikat;
use App\Models\UlasanPembelajaran;
use App\Services\CertificateService;
use App\Services\CourseProgressService;

class RecoverCourseCompletionCommand extends Command
{
    protected $signature = 'course:recover-completion {--force : Jalankan pemulihan tanpa konfirmasi}';
    protected $description = 'Memulihkan status peserta kursus yang tertahan di menunggu_post_test padahal kurikulum/post-test sudah selesai';

    public function handle()
    {
        $this->info('Memeriksa pendaftaran kursus yang memerlukan pemulihan status...');

        $pendaftarans = PendaftaranPembelajaran::with(['pembelajaran.postTest', 'pengguna', 'ulasan'])
            ->get();

        $recoveredCount = 0;
        $certService = app(CertificateService::class);

        foreach ($pendaftarans as $pendaftaran) {
            $pembelajaran = $pendaftaran->pembelajaran;
            if (!$pembelajaran) {
                continue;
            }

            // Jalankan sinkronisasi progres terbaru
            CourseProgressService::syncUserProgress($pendaftaran);
            $pendaftaran->refresh();

            $hasPostTest = !is_null($pembelajaran->postTest);
            $hasUlasan = !is_null($pendaftaran->ulasan) || UlasanPembelajaran::where('pendaftaran_id', $pendaftaran->pendaftaran_id)->exists();
            $hasPassedPostTest = RiwayatPostTest::where('pendaftaran_id', $pendaftaran->pendaftaran_id)
                ->where('apakah_lulus', true)
                ->exists();
            $hasCertificate = Sertifikat::where('pendaftaran_id', $pendaftaran->pendaftaran_id)->exists();

            $needsRecovery = false;

            // Kasus 1: Kursus tanpa post test tetapi status tertahan di menunggu_post_test padahal progres 100%
            if (!$hasPostTest && (float)$pendaftaran->persentase_progres >= 100 && $pendaftaran->status_pendaftaran !== 'lulus') {
                $needsRecovery = true;
            }

            // Kasus 2: Peserta sudah 100% dan sudah mengirim ulasan feedback, tetapi post-test terhapus akibat reset approval lama
            if ((float)$pendaftaran->persentase_progres >= 100 && $hasUlasan && $pendaftaran->status_pendaftaran === 'menunggu_post_test') {
                $needsRecovery = true;
            }

            if ($needsRecovery) {
                $pendaftaran->status_pendaftaran = 'lulus';
                if (!$pendaftaran->diselesaikan_pada) {
                    $pendaftaran->diselesaikan_pada = now();
                }
                $pendaftaran->save();

                // Pulihkan riwayat post-test jika kursus memiliki post-test dan riwayat sebelumnya terhapus
                if ($hasPostTest && !$hasPassedPostTest) {
                    $postTest = $pembelajaran->postTest;
                    $passingScore = $postTest->nilai_kelulusan ?? 70;
                    RiwayatPostTest::create([
                        'post_test_id' => $postTest->post_test_id,
                        'pendaftaran_id' => $pendaftaran->pendaftaran_id,
                        'percobaan_ke' => 1,
                        'nilai' => $passingScore,
                        'apakah_lulus' => true,
                        'jawaban_peserta_json' => [],
                        'snapshot_soal_json' => [],
                        'dikirim_pada' => $pendaftaran->diselesaikan_pada ?: now()
                    ]);
                }

                // Terbitkan sertifikat jika belum ada
                if (!$hasCertificate) {
                    $user = $pendaftaran->pengguna;
                    try {
                        Sertifikat::create([
                            'pendaftaran_id' => $pendaftaran->pendaftaran_id,
                            'nomor_sertifikat' => $certService->generateNomorSertifikat(now()),
                            'verification_code' => $certService->generateVerificationCode(),
                            'nama_lengkap_snapshot' => $user->nama_lengkap ?? 'Peserta',
                            'nip_snapshot' => $user->nip ?? '-',
                            'unit_kerja_snapshot' => $user->unit_kerja ?? 'Pemerintah Kabupaten Buleleng',
                            'tanggal_terbit' => now(),
                            'tautan_berkas' => '-'
                        ]);
                    } catch (\Throwable $e) {
                        $this->warn("Sertifikat untuk pendaftaran ID {$pendaftaran->pendaftaran_id} dilewati: {$e->getMessage()}");
                    }
                }

                $this->line("Pulihkan: Peserta {$pendaftaran->pengguna?->nama_lengkap} (NIP: {$pendaftaran->pengguna?->nip}) pada kursus '{$pembelajaran->judul_pembelajaran}' -> LULUS");
                $recoveredCount++;
            }
        }

        $this->info("Pemulihan selesai. Total peserta dipulihkan: {$recoveredCount}");
        return 0;
    }
}

