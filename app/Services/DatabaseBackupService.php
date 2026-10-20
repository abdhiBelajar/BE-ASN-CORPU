<?php

namespace App\Services;

use App\Models\BackupDatabase;
use App\Models\Pengguna;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Throwable;

class DatabaseBackupService
{
    /**
     * Direktori penyimpanan berkas cadangan database (terisolasi dari web root publik)
     */
    public static function getBackupDirectory(): string
    {
        $dir = storage_path('app/backups');
        if (!File::exists($dir)) {
            File::makeDirectory($dir, 0755, true);
        }
        return $dir;
    }

    /**
     * Dapatkan informasi detail mengenai basis data saat ini
     */
    public static function getDatabaseInfo(): array
    {
        $dbConnection = config('database.default');
        $dbConfig = config("database.connections.{$dbConnection}");
        $databaseName = $dbConfig['database'] ?? 'forge';

        $totalSizeMb = 0;
        $tableCount = 0;
        $serverVersion = 'Unknown';

        try {
            // Ambil versi MySQL/MariaDB
            $versionResult = DB::select('SELECT VERSION() as version');
            $serverVersion = $versionResult[0]->version ?? 'Unknown';

            // Hitung ukuran database dan jumlah tabel dari information_schema
            $sizeResult = DB::select('
                SELECT 
                    COUNT(table_name) as table_count,
                    ROUND(SUM(data_length + index_length) / 1024 / 1024, 2) AS size_mb
                FROM information_schema.TABLES 
                WHERE table_schema = ?
            ', [$databaseName]);

            if (!empty($sizeResult)) {
                $tableCount = (int) ($sizeResult[0]->table_count ?? 0);
                $totalSizeMb = (float) ($sizeResult[0]->size_mb ?? 0);
            }
        } catch (Throwable $e) {
            Log::warning('Gagal mengambil metadata information_schema: ' . $e->getMessage());
        }

        // Hitung sisa ruang disk
        $diskPath = storage_path();
        $freeDiskBytes = disk_free_space($diskPath);
        $totalDiskBytes = disk_total_space($diskPath);

        $freeDiskGb = $freeDiskBytes !== false ? round($freeDiskBytes / (1024 * 1024 * 1024), 2) : 0;
        $totalDiskGb = $totalDiskBytes !== false ? round($totalDiskBytes / (1024 * 1024 * 1024), 2) : 0;

        return [
            'database_name' => $databaseName,
            'driver'        => $dbConfig['driver'] ?? 'mysql',
            'host'          => $dbConfig['host'] ?? '127.0.0.1',
            'port'          => $dbConfig['port'] ?? 3306,
            'server_version'=> $serverVersion,
            'size_mb'       => $totalSizeMb,
            'table_count'   => $tableCount,
            'free_disk_gb'  => $freeDiskGb,
            'total_disk_gb' => $totalDiskGb,
        ];
    }

    /**
     * Buat cadangan database secara on-demand
     */
    public static function createBackup(?Pengguna $user = null, string $tipe = 'manual'): BackupDatabase
    {
        $backupDir = self::getBackupDirectory();
        $timestamp = date('Y_m_d_His');
        $fileName = "backup_asn_corpu_{$timestamp}.sql.gz";
        $filePath = $backupDir . DIRECTORY_SEPARATOR . $fileName;

        $backupRecord = BackupDatabase::create([
            'nama_file'               => $fileName,
            'lokasi_penyimpanan'      => 'backups/' . $fileName,
            'ukuran_bytes'            => 0,
            'tipe_backup'             => $tipe,
            'status'                  => 'berjalan',
            'pesan_error'             => null,
            'dibuat_oleh_pengguna_id' => $user?->pengguna_id,
            'checksum_hash'           => null,
        ]);

        try {
            $dumpSuccess = false;

            // 1. Coba eksekusi mysqldump native binary jika tersedia di sistem
            $mysqldumpPath = self::findMysqldumpBinary();
            if ($mysqldumpPath) {
                $dumpSuccess = self::dumpUsingBinary($mysqldumpPath, $filePath);
            }

            // 2. Fallback: Gunakan Native PHP PDO Dumper jika mysqldump tidak ada atau gagal
            if (!$dumpSuccess) {
                Log::info('Menggunakan Native PHP PDO Dumper untuk backup database ASN-CORPU.');
                self::dumpUsingPhpPdo($filePath);
            }

            // Validasi berkas hasil cadangan
            if (!File::exists($filePath) || filesize($filePath) === 0) {
                throw new \Exception('Berkas cadangan kosong atau gagal ditulis ke direktori penyimpanan.');
            }

            $sizeBytes = filesize($filePath);
            $sha256Hash = hash_file('sha256', $filePath);

            $backupRecord->update([
                'status'        => 'sukses',
                'ukuran_bytes'  => $sizeBytes,
                'checksum_hash' => $sha256Hash,
            ]);

            // Catat log aktivitas sistem
            LogAktivitasService::log([
                'user'        => $user,
                'module'      => 'BACKUP',
                'action'      => 'CREATE',
                'status'      => 'sukses',
                'severity'    => 'warning',
                'description' => "Pencadangan database berhasil: {$fileName} (" . round($sizeBytes / 1024 / 1024, 2) . " MB)",
                'subject_type'=> BackupDatabase::class,
                'subject_id'  => $backupRecord->backup_id,
            ]);

            return $backupRecord->fresh();

        } catch (Throwable $e) {
            Log::error('Kegagalan saat proses backup basis data: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            if (File::exists($filePath)) {
                @unlink($filePath);
            }

            $backupRecord->update([
                'status'      => 'gagal',
                'pesan_error' => $e->getMessage(),
            ]);

            LogAktivitasService::log([
                'user'        => $user,
                'module'      => 'BACKUP',
                'action'      => 'CREATE',
                'status'      => 'gagal',
                'severity'    => 'danger',
                'description' => "Gagal membuat cadangan database: " . $e->getMessage(),
                'subject_type'=> BackupDatabase::class,
                'subject_id'  => $backupRecord->backup_id,
            ]);

            throw $e;
        }
    }

    /**
     * Cari lokasi eksekusi binary mysqldump pada sistem
     */
    protected static function findMysqldumpBinary(): ?string
    {
        // Path standar di lingkungan Linux / Mac
        $candidates = [
            'mysqldump',
            '/usr/bin/mysqldump',
            '/usr/local/bin/mysqldump',
            '/usr/local/mysql/bin/mysqldump',
        ];

        // Path umum di Laragon / Xampp Windows
        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $laragonPath = glob('C:/laragon/bin/mysql/mysql-*/bin/mysqldump.exe');
            if (!empty($laragonPath) && file_exists($laragonPath[0])) {
                return $laragonPath[0];
            }
            $xamppPath = 'C:/xampp/mysql/bin/mysqldump.exe';
            if (file_exists($xamppPath)) {
                return $xamppPath;
            }
        }

        foreach ($candidates as $bin) {
            $testCmd = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN' ? "where {$bin} 2>NUL" : "which {$bin} 2>/dev/null";
            @exec($testCmd, $output, $returnVar);
            if ($returnVar === 0 && !empty($output[0])) {
                return $output[0];
            }
        }

        return null;
    }

    /**
     * Dump menggunakan binary mysqldump dengan kompresi gzip
     */
    protected static function dumpUsingBinary(string $mysqldumpPath, string $targetGzPath): bool
    {
        $dbConfig = config('database.connections.' . config('database.default'));
        $host = $dbConfig['host'] ?? '127.0.0.1';
        $port = $dbConfig['port'] ?? 3306;
        $username = $dbConfig['username'] ?? 'root';
        $password = $dbConfig['password'] ?? '';
        $database = $dbConfig['database'] ?? '';

        // Tulis konfigurasi sementara agar password tidak tampil di CLI process
        $tempCnf = tempnam(sys_get_temp_dir(), 'my_cnf_');
        $cnfContent = "[client]\n"
            . "host=\"{$host}\"\n"
            . "port=\"{$port}\"\n"
            . "user=\"{$username}\"\n"
            . "password=\"{$password}\"\n";
        file_put_contents($tempCnf, $cnfContent);

        $tempSql = tempnam(sys_get_temp_dir(), 'dump_sql_');

        try {
            $cmd = sprintf(
                '"%s" --defaults-extra-file="%s" --single-transaction --quick --routines --triggers "%s" > "%s"',
                $mysqldumpPath,
                $tempCnf,
                $database,
                $tempSql
            );

            @exec($cmd, $out, $ret);

            if ($ret === 0 && File::exists($tempSql) && filesize($tempSql) > 0) {
                // Kompresi SQL ke format GZIP
                self::compressFileToGz($tempSql, $targetGzPath);
                @unlink($tempSql);
                @unlink($tempCnf);
                return true;
            }
        } catch (Throwable $e) {
            Log::warning('mysqldump binary error: ' . $e->getMessage());
        } finally {
            if (file_exists($tempCnf)) @unlink($tempCnf);
            if (file_exists($tempSql)) @unlink($tempSql);
        }

        return false;
    }

    /**
     * Dump database menggunakan Native PHP PDO (100% Reliable Fallback)
     */
    protected static function dumpUsingPhpPdo(string $targetGzPath): void
    {
        $pdo = DB::connection()->getPdo();
        $database = config('database.connections.' . config('database.default') . '.database');

        $gz = gzopen($targetGzPath, 'w9');
        if (!$gz) {
            throw new \Exception('Tidak dapat membuat berkas arsip gz di: ' . $targetGzPath);
        }

        // Tulis Header SQL
        $header = "-- ========================================================\n"
            . "-- ASN-CORPU DATABASE BACKUP (NATIVE PHP PDO ENGINE)\n"
            . "-- Tanggal Pembuatan: " . date('Y-m-d H:i:s') . "\n"
            . "-- Basis Data: {$database}\n"
            . "-- ========================================================\n\n"
            . "SET FOREIGN_KEY_CHECKS=0;\n"
            . "SET SQL_MODE=\"NO_AUTO_VALUE_ON_ZERO\";\n"
            . "SET time_zone = \"+08:00\";\n\n";
        gzwrite($gz, $header);

        // Ambil semua tabel
        $tables = [];
        $stmt = $pdo->query('SHOW FULL TABLES WHERE Table_Type = "BASE TABLE"');
        while ($row = $stmt->fetch(\PDO::FETCH_NUM)) {
            $tables[] = $row[0];
        }

        foreach ($tables as $table) {
            // Abaikan tabel sessions/cache jika terlalu volatil, atau sertakan skemanya
            gzwrite($gz, "\n-- --------------------------------------------------------\n");
            gzwrite($gz, "-- Struktur Tabel `{$table}`\n");
            gzwrite($gz, "-- --------------------------------------------------------\n");
            gzwrite($gz, "DROP TABLE IF EXISTS `{$table}`;\n");

            // Create Table DDL
            $createTableStmt = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(\PDO::FETCH_ASSOC);
            $createTableSql = $createTableStmt['Create Table'] ?? '';
            gzwrite($gz, $createTableSql . ";\n\n");

            // Dump Data (Chunking 200 baris agar hemat memori)
            gzwrite($gz, "-- Data Tabel `{$table}`\n");

            $countStmt = $pdo->query("SELECT COUNT(*) FROM `{$table}`");
            $rowCount = (int) $countStmt->fetchColumn();

            if ($rowCount > 0) {
                $chunkSize = 200;
                for ($offset = 0; $offset < $rowCount; $offset += $chunkSize) {
                    $dataStmt = $pdo->query("SELECT * FROM `{$table}` LIMIT {$chunkSize} OFFSET {$offset}");
                    $rows = $dataStmt->fetchAll(\PDO::FETCH_ASSOC);

                    if (!empty($rows)) {
                        $columnNames = array_map(fn($col) => "`{$col}`", array_keys($rows[0]));
                        $colsSql = implode(', ', $columnNames);

                        $insertHeader = "INSERT INTO `{$table}` ({$colsSql}) VALUES \n";
                        gzwrite($gz, $insertHeader);

                        $valueLines = [];
                        foreach ($rows as $row) {
                            $escapedValues = array_map(function ($val) use ($pdo) {
                                if (is_null($val)) return 'NULL';
                                return $pdo->quote($val);
                            }, array_values($row));
                            $valueLines[] = "(" . implode(', ', $escapedValues) . ")";
                        }

                        gzwrite($gz, implode(",\n", $valueLines) . ";\n");
                    }
                }
            }
            gzwrite($gz, "\n");
        }

        gzwrite($gz, "\nSET FOREIGN_KEY_CHECKS=1;\n");
        gzclose($gz);
    }

    /**
     * Kompresi file biasa menjadi file .gz
     */
    protected static function compressFileToGz(string $sourceFile, string $targetGzFile): void
    {
        $src = fopen($sourceFile, 'rb');
        $dst = gzopen($targetGzFile, 'w9');

        while (!feof($src)) {
            gzwrite($dst, fread($src, 1024 * 512));
        }

        fclose($src);
        gzclose($dst);
    }
}
