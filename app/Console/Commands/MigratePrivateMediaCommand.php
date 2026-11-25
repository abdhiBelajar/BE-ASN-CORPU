<?php

namespace App\Console\Commands;

use App\Models\Materi;
use App\Models\Pembelajaran;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Throwable;

class MigratePrivateMediaCommand extends Command
{
    /**
     * Signature command Artisan
     */
    protected $signature = 'storage:migrate-private-media
                            {--dry-run : Simulasi migrasi tanpa memindahkan berkas fisik atau update database}
                            {--keep-public : Pertahankan salinan berkas di direktori public}';

    /**
     * Deskripsi command
     */
    protected $description = 'Migrasikan berkas SCORM, H5P, PDF, dan Video dari storage public ke disk private yang aman';

    public function handle(): int
    {
        $this->info('=== MIGRASI MEDIA PEMBELAJARAN KE PRIVATE STORAGE ===');
        $this->line('');

        $isDryRun = (bool) $this->option('dry-run');
        $keepPublic = (bool) $this->option('keep-public');

        if ($isDryRun) {
            $this->warn('[DRY-RUN MODE] Tidak ada perubahan fisik pada filesystem atau database.');
            $this->line('');
        }

        $basePublic = storage_path('app/public');
        $basePrivate = storage_path('app/private');

        // Pastikan direktori tujuan private tersedia
        $directories = [
            $basePrivate,
            $basePrivate . '/scorm',
            $basePrivate . '/h5p',
            $basePrivate . '/materi_pdf',
            $basePrivate . '/materi_video',
        ];

        foreach ($directories as $dir) {
            if (!$isDryRun && !File::exists($dir)) {
                File::makeDirectory($dir, 0755, true);
            }
        }

        $stats = [
            'scorm_folders' => 0,
            'h5p_folders'   => 0,
            'pdf_files'     => 0,
            'video_files'   => 0,
            'db_materi'     => 0,
            'db_snapshots'  => 0,
        ];

        // 1. Migrasi Direktori SCORM
        $publicScormDir = $basePublic . '/scorm';
        if (File::exists($publicScormDir)) {
            $scormFolders = File::directories($publicScormDir);
            foreach ($scormFolders as $folder) {
                $folderName = basename($folder);
                $targetDir = $basePrivate . '/scorm/' . $folderName;

                $this->line("Memproses folder SCORM: {$folderName}");
                if (!$isDryRun) {
                    if (!File::exists($targetDir)) {
                        File::copyDirectory($folder, $targetDir);
                    }
                    if (!$keepPublic) {
                        File::deleteDirectory($folder);
                    }
                }
                $stats['scorm_folders']++;
            }
        }

        // 2. Migrasi Direktori H5P
        $publicH5pDir = $basePublic . '/h5p';
        if (File::exists($publicH5pDir)) {
            $h5pFolders = File::directories($publicH5pDir);
            foreach ($h5pFolders as $folder) {
                $folderName = basename($folder);
                $targetDir = $basePrivate . '/h5p/' . $folderName;

                $this->line("Memproses folder H5P: {$folderName}");
                if (!$isDryRun) {
                    if (!File::exists($targetDir)) {
                        File::copyDirectory($folder, $targetDir);
                    }
                    if (!$keepPublic) {
                        File::deleteDirectory($folder);
                    }
                }
                $stats['h5p_folders']++;
            }
        }

        // 3. Migrasi Berkas Dokumen PDF
        $publicPdfDir = $basePublic . '/materi_pdf';
        if (File::exists($publicPdfDir)) {
            $pdfFiles = File::files($publicPdfDir);
            foreach ($pdfFiles as $file) {
                $fileName = $file->getFilename();
                $targetFile = $basePrivate . '/materi_pdf/' . $fileName;

                $this->line("Memproses dokumen PDF: {$fileName}");
                if (!$isDryRun) {
                    if (!File::exists($targetFile)) {
                        File::copy($file->getPathname(), $targetFile);
                    }
                    if (!$keepPublic) {
                        File::delete($file->getPathname());
                    }
                }
                $stats['pdf_files']++;
            }
        }

        // 4. Migrasi Berkas Video Lokal
        $publicVideoDir = $basePublic . '/materi_video';
        if (File::exists($publicVideoDir)) {
            $videoFiles = File::files($publicVideoDir);
            foreach ($videoFiles as $file) {
                $fileName = $file->getFilename();
                $targetFile = $basePrivate . '/materi_video/' . $fileName;

                $this->line("Memproses video: {$fileName}");
                if (!$isDryRun) {
                    if (!File::exists($targetFile)) {
                        File::copy($file->getPathname(), $targetFile);
                    }
                    if (!$keepPublic) {
                        File::delete($file->getPathname());
                    }
                }
                $stats['video_files']++;
            }
        }

        // 5. Pembaruan Database: Tabel Materi
        $this->line('');
        $this->info('Memperbarui URL tautan di tabel materi...');

        $materis = Materi::all();
        foreach ($materis as $materi) {
            $oldUrl = $materi->tautan_atau_berkas;
            if (!$oldUrl) continue;

            $newUrl = null;

            if ($materi->tipe_materi === 'scorm' && (str_contains($oldUrl, '/storage/scorm/') || str_starts_with($oldUrl, 'storage/scorm/'))) {
                $newUrl = preg_replace('#^/?storage/scorm/#', '/api/media/scorm/', $oldUrl);
            } elseif ($materi->tipe_materi === 'h5p' && (str_contains($oldUrl, '/storage/h5p/') || str_starts_with($oldUrl, 'storage/h5p/'))) {
                $newUrl = preg_replace('#^/?storage/h5p/#', '/api/media/h5p/', $oldUrl);
            } elseif ($materi->tipe_materi === 'pdf' && (str_contains($oldUrl, '/storage/materi_pdf/') || str_contains($oldUrl, '/storage/materi_dokumen/'))) {
                $newUrl = '/api/media/dokumen/' . basename($oldUrl);
            } elseif ($materi->tipe_materi === 'video_embed' && str_contains($oldUrl, '/storage/materi_video/')) {
                $newUrl = '/api/media/video/' . basename($oldUrl);
            }

            if ($newUrl && $newUrl !== $oldUrl) {
                $this->line("Materi #{$materi->materi_id}: {$oldUrl} -> {$newUrl}");
                if (!$isDryRun) {
                    $materi->update(['tautan_atau_berkas' => $newUrl]);
                }
                $stats['db_materi']++;
            }
        }

        // 6. Pembaruan Published Snapshot pada Pembelajaran
        $pembelajarans = Pembelajaran::whereNotNull('published_snapshot')->get();
        foreach ($pembelajarans as $pembelajaran) {
            $snapshot = $pembelajaran->published_snapshot;
            if (!is_array($snapshot) || !isset($snapshot['modul']) || !is_array($snapshot['modul'])) {
                continue;
            }

            $changed = false;
            foreach ($snapshot['modul'] as &$modul) {
                if (!isset($modul['materi']) || !is_array($modul['materi'])) continue;
                foreach ($modul['materi'] as &$mat) {
                    $oldUrl = $mat['tautan_atau_berkas'] ?? null;
                    if (!$oldUrl) continue;

                    $tipe = $mat['tipe_materi'] ?? '';
                    $newUrl = null;

                    if ($tipe === 'scorm' && (str_contains($oldUrl, '/storage/scorm/') || str_starts_with($oldUrl, 'storage/scorm/'))) {
                        $newUrl = preg_replace('#^/?storage/scorm/#', '/api/media/scorm/', $oldUrl);
                    } elseif ($tipe === 'h5p' && (str_contains($oldUrl, '/storage/h5p/') || str_starts_with($oldUrl, 'storage/h5p/'))) {
                        $newUrl = preg_replace('#^/?storage/h5p/#', '/api/media/h5p/', $oldUrl);
                    } elseif ($tipe === 'pdf' && (str_contains($oldUrl, '/storage/materi_pdf/') || str_contains($oldUrl, '/storage/materi_dokumen/'))) {
                        $newUrl = '/api/media/dokumen/' . basename($oldUrl);
                    } elseif ($tipe === 'video_embed' && str_contains($oldUrl, '/storage/materi_video/')) {
                        $newUrl = '/api/media/video/' . basename($oldUrl);
                    }

                    if ($newUrl && $newUrl !== $oldUrl) {
                        $mat['tautan_atau_berkas'] = $newUrl;
                        $changed = true;
                    }
                }
            }
            unset($modul);

            if ($changed) {
                $this->line("Published snapshot kursus #{$pembelajaran->pembelajaran_id} diperbarui.");
                if (!$isDryRun) {
                    $pembelajaran->update(['published_snapshot' => $snapshot]);
                }
                $stats['db_snapshots']++;
            }
        }

        $this->line('');
        $this->info('=== RINGKASAN MIGRASI MEDIA ===');
        $this->table(
            ['Komponen', 'Jumlah Diproses'],
            [
                ['Folder Paket SCORM', $stats['scorm_folders']],
                ['Folder Paket H5P', $stats['h5p_folders']],
                ['Berkas Dokumen PDF', $stats['pdf_files']],
                ['Berkas Video MP4', $stats['video_files']],
                ['Record Tabel Materi', $stats['db_materi']],
                ['Record Snapshot Kursus', $stats['db_snapshots']],
            ]
        );

        $this->info('Migrasi private media berhasil diselesaikan.');
        return Command::SUCCESS;
    }
}
