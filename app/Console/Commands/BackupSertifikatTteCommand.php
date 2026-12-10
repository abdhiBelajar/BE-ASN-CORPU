<?php

namespace App\Console\Commands;

use App\Models\BackupSertifikatTte;
use App\Services\CertificateTteBackupService;
use App\Services\StorageManagerService;
use Illuminate\Console\Command;
use Throwable;

class BackupSertifikatTteCommand extends Command
{
    protected $signature = 'cert:backup-tte
        {--course-id= : ID pelatihan tertentu untuk cakupan backup per pelatihan}
        {--komunitas-id= : ID komunitas tertentu untuk cakupan backup per komunitas}
        {--from= : Tanggal mulai penandatanganan (YYYY-MM-DD)}
        {--to= : Tanggal selesai penandatanganan (YYYY-MM-DD)}
        {--skip-hash-check : Lewati verifikasi SHA-256 per berkas PDF saat pengemasan}';

    protected $description = 'Buat arsip backup ZIP seluruh atau sebagian berkas fisik sertifikat ber-TTE resmi BSrE.';

    public function handle(): int
    {
        $courseId = $this->option('course-id');
        $komunitasId = $this->option('komunitas-id');
        $from = $this->option('from');
        $to = $this->option('to');
        $verifyHash = !$this->option('skip-hash-check');

        $cakupan = BackupSertifikatTte::CAKUPAN_SEMUA;
        if (!empty($courseId)) {
            $cakupan = BackupSertifikatTte::CAKUPAN_PEMBELAJARAN;
        } elseif (!empty($komunitasId)) {
            $cakupan = BackupSertifikatTte::CAKUPAN_KOMUNITAS;
        } elseif (!empty($from) || !empty($to)) {
            $cakupan = BackupSertifikatTte::CAKUPAN_RENTANG_TANGGAL;
        }

        $this->info('Memulai pembuatan arsip backup sertifikat ber-TTE...');

        try {
            $backup = CertificateTteBackupService::createBackup(
                null,
                [
                    'cakupan' => $cakupan,
                    'pembelajaran_id' => $courseId ? (int) $courseId : null,
                    'komunitas_id' => $komunitasId ? (int) $komunitasId : null,
                    'tanggal_mulai' => $from ?: null,
                    'tanggal_selesai' => $to ?: null,
                    'verify_hash' => $verifyHash,
                ],
                'otomatis'
            );

            $this->info("Arsip berhasil dibuat: {$backup->nama_file}");
            $this->line('Cakupan         : ' . ($backup->label_cakupan ?? $backup->cakupan));
            $this->line('Berkas dikemas  : ' . $backup->total_berkas_dikemas . ' / ' . $backup->total_sertifikat_terdata);
            $this->line('Berkas hilang   : ' . $backup->total_berkas_hilang);
            $this->line('Hash mismatch   : ' . $backup->total_hash_mismatch);
            $this->line('Ukuran arsip    : ' . StorageManagerService::formatBytes((int) $backup->ukuran_bytes));
            $this->line('SHA-256         : ' . $backup->checksum_hash);

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Backup sertifikat ber-TTE gagal: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}
