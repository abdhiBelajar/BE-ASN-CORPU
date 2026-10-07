<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\PegawaiSimpeg;
use Illuminate\Support\Facades\Log;

class PegawaiSimpegSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $possiblePaths = [
            database_path('data/pegawai.csv'),
            database_path('data/db_peg_bkpsdm_test_lms.csv'),
            base_path('../db_peg_bkpsdm_test_lms.csv'),
            base_path('database/data/db_peg_bkpsdm_test_lms.csv'),
        ];

        $filePath = null;
        foreach ($possiblePaths as $path) {
            if (file_exists($path)) {
                $filePath = $path;
                break;
            }
        }

        if (!$filePath) {
            $this->command->error("File CSV data pegawai SIMPEG tidak ditemukan.");
            return;
        }

        $this->command->info("Mengimpor data ASN SIMPEG dari: {$filePath}");

        $handle = fopen($filePath, 'r');
        if (!$handle) {
            $this->command->error("Gagal membuka file CSV.");
            return;
        }

        // Deteksi delimiter (; atau ,)
        $firstLine = fgets($handle);
        $delimiter = (substr_count((string) $firstLine, ';') > substr_count((string) $firstLine, ',')) ? ';' : ',';
        rewind($handle);

        // Baca header CSV
        $header = fgetcsv($handle, 0, $delimiter);
        if (!$header) {
            $this->command->error("Header CSV kosong.");
            fclose($handle);
            return;
        }

        // Jika baris pertama adalah dummy header (misal Column1, Column2), baca baris berikutnya
        if (isset($header[0]) && stripos($header[0], 'COLUMN') !== false) {
            $header = fgetcsv($handle, 0, $delimiter);
            if (!$header) {
                $this->command->error("Header CSV kosong.");
                fclose($handle);
                return;
            }
        }

        // Normalisasi nama kolom header
        $cleanHeader = array_map(function ($col) {
            $col = preg_replace('/^\xEF\xBB\xBF/', '', trim($col));
            return strtoupper(trim($col));
        }, $header);

        $inserted = 0;
        $updated = 0;

        $headerCount = count($cleanHeader);
        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            if (count($row) < $headerCount) {
                continue;
            }

            if (count($row) > $headerCount) {
                $row = array_slice($row, 0, $headerCount);
            }

            $data = array_combine($cleanHeader, $row);

            $nip = trim($data['NIP'] ?? '');
            $nama = trim($data['NAMA'] ?? '');
            $jabatan = trim($data['JABATAN'] ?? '');
            $kode = strtoupper(trim($data['KODE'] ?? ''));
            $jenisJabatan = strtoupper(trim($data['JENIS JABATAN'] ?? $data['JENIS_JABATAN'] ?? ''));
            $rumpunHeader = strtoupper(trim($data['RUMPUN JABATAN'] ?? $data['RUMPUN_JABATAN'] ?? $data['RUMPUN'] ?? ''));
            $unitKerja = trim($data['UNIT KERJA'] ?? $data['UNIT_KERJA'] ?? '');

            if (empty($nip) || !is_numeric($nip)) {
                continue;
            }

            // Normalisasi otomatis rumpun_jabatan: JP, JA, JF, JPT
            $rumpun = 'JP';
            $combined = $rumpunHeader . ' ' . $kode . ' ' . $jenisJabatan . ' ' . strtoupper($jabatan);

            if ($rumpunHeader === 'JPT' || $kode === 'JPT' || str_contains($combined, 'PIMPINAN TINGGI')) {
                $rumpun = 'JPT';
            } elseif ($rumpunHeader === 'JA' || $kode === 'JA' || str_contains($combined, 'ADMINISTRATOR') || str_contains($combined, 'PENGAWAS')) {
                $rumpun = 'JA';
            } elseif ($rumpunHeader === 'JF' || $kode === 'JF' || str_contains($combined, 'FUNGSIONAL')) {
                $rumpun = 'JF';
            } elseif ($rumpunHeader === 'JP' || $kode === 'JP' || str_contains($combined, 'PELAKSANA')) {
                $rumpun = 'JP';
            }

            // Kolom email opsional
            $emailRaw = strtolower(trim((string) ($data['EMAIL'] ?? '')));
            $emailValid = filter_var($emailRaw, FILTER_VALIDATE_EMAIL) ? $emailRaw : null;

            $pegawaiData = [
                'nama_lengkap' => $nama,
                'jabatan' => $jabatan ?: null,
                'rumpun_jabatan' => $rumpun,
                'unit_kerja' => $unitKerja ?: null,
            ];
            if ($emailValid) {
                $pegawaiData['email'] = $emailValid;
            }

            $pegawai = PegawaiSimpeg::updateOrCreate(
                ['nip' => $nip],
                $pegawaiData
            );

            if ($pegawai->wasRecentlyCreated) {
                $inserted++;
            } else {
                $updated++;
            }
        }

        fclose($handle);

        $this->command->info("Selesai! {$inserted} pegawai baru ditambahkan, {$updated} pegawai diperbarui ke tabel pegawai_simpegs.");

        // Provisioning ke akun pengguna
        $this->command->info("Melakukan sinkronisasi akun pengguna...");
        $stats = app(\App\Services\PenggunaProvisioningService::class)->provisionSemua();
        $this->command->info("Hasil sinkronisasi: {$stats['dibuat']} dibuat, {$stats['diperbarui']} diperbarui, {$stats['tanpa_email']} tanpa email.");
    }
}
