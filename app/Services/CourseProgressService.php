<?php

namespace App\Services;

use App\Models\PendaftaranPembelajaran;
use App\Models\Materi;
use App\Models\Kuis;
use App\Models\ProgresMateri;
use App\Models\RiwayatKuis;
use App\Models\RiwayatPostTest;
use App\Models\Sertifikat;

class CourseProgressService
{
    /**
     * Sinkronisasi progres peserta berdasarkan modul dan materi terbaru dalam pembelajaran.
     * Jika modul diperbarui dan progres peserta menjadi < 100%, status lulus dihapus,
     * sertifikat & riwayat post test dibatalkan, dan peserta harus melanjutkan belajar.
     */
    public static function syncUserProgress(PendaftaranPembelajaran $pendaftaran)
    {
        $pembelajaranId = $pendaftaran->pembelajaran_id;

        $pembelajaran = $pendaftaran->pembelajaran ?: \App\Models\Pembelajaran::find($pembelajaranId);
        $hasPostTest = \App\Models\PostTest::where('pembelajaran_id', $pembelajaranId)->exists();

        // Ambil ID semua materi aktif dalam pembelajaran ini
        $courseMateriIds = Materi::whereHas('modul', function($q) use ($pembelajaranId) {
            $q->where('pembelajaran_id', $pembelajaranId);
        })->pluck('materi_id');

        // Ambil ID kuis modul (evaluasi modul & kuis berbobot) dalam pembelajaran ini
        $courseKuisIds = Kuis::whereHas('modul', function($q) use ($pembelajaranId) {
            $q->where('pembelajaran_id', $pembelajaranId);
        })->where(function($q) {
            $q->whereNull('tipe_kuis')
              ->orWhereIn('tipe_kuis', ['evaluasi_modul', 'kuis_berbobot']);
        })->pluck('kuis_id');

        $totalItem = $courseMateriIds->count() + $courseKuisIds->count();

        // Materi yang sudah diselesaikan peserta pada kursus ini
        $materiSelesai = ProgresMateri::where('pendaftaran_id', $pendaftaran->pendaftaran_id)
            ->where('apakah_selesai', true)
            ->whereIn('materi_id', $courseMateriIds)
            ->count();

        // Kuis yang sudah diselesaikan atau lulus pada kursus ini
        $kuisLulus = RiwayatKuis::where('pendaftaran_id', $pendaftaran->pendaftaran_id)
            ->where('apakah_lulus', true)
            ->whereIn('kuis_id', $courseKuisIds)
            ->distinct('kuis_id')
            ->count('kuis_id');

        $itemSelesai = $materiSelesai + $kuisLulus;
        $persentase = $totalItem > 0 ? round(($itemSelesai / $totalItem) * 100, 2) : 0;

        $isDirty = false;

        // Cek jika persentase berbeda
        if ((float)$pendaftaran->persentase_progres !== (float)$persentase) {
            $pendaftaran->persentase_progres = $persentase;
            $isDirty = true;
        }

        // Cek kelulusan post test atau sertifikat resmi yang telah terbit sebelumnya
        $hasPassedPostTest = RiwayatPostTest::where('pendaftaran_id', $pendaftaran->pendaftaran_id)
            ->where('apakah_lulus', true)
            ->exists()
            || Sertifikat::where('pendaftaran_id', $pendaftaran->pendaftaran_id)->exists()
            || in_array($pendaftaran->status_pendaftaran, ['lulus', 'selesai']);

        if ($persentase < 100) {
            // Jangan hapus sertifikat atau riwayat kelulusan peserta yang sudah sah terbit
            if (!$hasPassedPostTest) {
                $newStatus = ($persentase > 0) ? 'sedang_berjalan' : 'terdaftar';
                if ($pendaftaran->status_pendaftaran !== $newStatus) {
                    $pendaftaran->status_pendaftaran = $newStatus;
                    $pendaftaran->diselesaikan_pada = null;
                    $isDirty = true;
                }
            }
        } else {
            // Jika kurikulum silabus materi & kuis sudah mencapai 100%
            if (!$hasPostTest) {
                // Kursus tanpa post test: peserta langsung lulus setelah menyelesaikan silabus
                if ($pendaftaran->status_pendaftaran !== 'lulus') {
                    $pendaftaran->status_pendaftaran = 'lulus';
                    if (!$pendaftaran->diselesaikan_pada) {
                        $pendaftaran->diselesaikan_pada = now();
                    }
                    $isDirty = true;
                }
            } else {
                // Kursus memiliki post test
                if (!$hasPassedPostTest) {
                    if ($pendaftaran->status_pendaftaran !== 'menunggu_post_test') {
                        $pendaftaran->status_pendaftaran = 'menunggu_post_test';
                        $pendaftaran->diselesaikan_pada = null;
                        $isDirty = true;
                    }
                } else {
                    if ($pendaftaran->status_pendaftaran !== 'lulus') {
                        $pendaftaran->status_pendaftaran = 'lulus';
                        if (!$pendaftaran->diselesaikan_pada) {
                            $pendaftaran->diselesaikan_pada = now();
                        }
                        $isDirty = true;
                    }
                }
            }
        }

        if ($isDirty) {
            $pendaftaran->save();
        }

        return $pendaftaran;
    }

    /**
     * Sinkronisasi status kelulusan peserta saat modul diperbarui tanpa menghapus arsip sah.
     */
    public static function resetCourseCompletionAfterApproval($pembelajaranId)
    {
        // Tetap pertahankan riwayat dan sertifikat yang sah untuk menjaga integritas data peserta
        self::syncCourseParticipants($pembelajaranId);
    }

    /**
     * Sinkronisasi seluruh peserta yang terdaftar pada suatu kursus
     */
    public static function syncCourseParticipants($pembelajaranId)
    {
        $pendaftarans = PendaftaranPembelajaran::where('pembelajaran_id', $pembelajaranId)->get();
        foreach ($pendaftarans as $pendaftaran) {
            self::syncUserProgress($pendaftaran);
        }
    }
}
