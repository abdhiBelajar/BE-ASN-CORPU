<?php

namespace App\Services;

use App\Models\LogAktivitas;
use App\Models\Pengguna;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Log;

class LogAktivitasService
{
    /**
     * Daftar atribut sensitif yang wajib disensor (Masking)
     */
    protected static array $sensitiveKeys = [
        'kata_sandi',
        'kata_sandi_hash',
        'password',
        'password_confirmation',
        'token',
        'otp',
        'otp_code',
        'access_token',
        'id_token',
        'logout_token',
        'remember_token',
        'secret',
    ];

    /**
     * Catat log aktivitas ke database
     */
    public static function log(array $data): ?LogAktivitas
    {
        try {
            $request = request();
            
            // Ambil pengguna aktif jika tidak disediakan manual
            $user = $data['user'] ?? auth()->user();

            $logData = [
                'pengguna_id'   => $user instanceof Pengguna ? $user->pengguna_id : ($data['pengguna_id'] ?? null),
                'nip'           => $user ? ($user->nip ?? null) : ($data['nip'] ?? null),
                'nama_pengguna' => $user ? ($user->nama_lengkap ?? null) : ($data['nama_pengguna'] ?? null),
                'peran'         => $user ? ($user->peran ?? null) : ($data['peran'] ?? null),
                'kode_ukerja'   => $user ? ($user->kode_ukerja ?? null) : ($data['kode_ukerja'] ?? null),
                'unit_kerja'    => $user ? ($user->unit_kerja ?? null) : ($data['unit_kerja'] ?? null),
                
                'module'        => strtoupper($data['module'] ?? 'UMUM'),
                'action'        => strtoupper($data['action'] ?? 'AKSES'),
                'status'        => $data['status'] ?? 'sukses',
                'severity'      => $data['severity'] ?? 'info',
                'description'   => $data['description'] ?? null,
                
                'subject_type'  => $data['subject_type'] ?? null,
                'subject_id'    => isset($data['subject_id']) ? (string)$data['subject_id'] : null,
                
                'method'        => $request ? $request->method() : ($data['method'] ?? null),
                'url'           => $request ? $request->fullUrl() : ($data['url'] ?? null),
                'user_agent'    => $request ? substr($request->userAgent() ?? '', 0, 500) : ($data['user_agent'] ?? null),
                
                'old_data'      => isset($data['old_data']) ? self::maskSensitiveData($data['old_data']) : null,
                'new_data'      => isset($data['new_data']) ? self::maskSensitiveData($data['new_data']) : null,
            ];

            return LogAktivitas::create($logData);
        } catch (\Throwable $e) {
            // Jangan biarkan kegagalan pencatatan log menghentikan flow utama sistem
            Log::error('Gagal mencatat log aktivitas: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return null;
        }
    }

    /**
     * Helper khusus pencatatan Autentikasi
     */
    public static function logAuth(string $action, ?Pengguna $user, string $description, string $status = 'sukses'): ?LogAktivitas
    {
        return self::log([
            'user'        => $user,
            'module'      => 'AUTENTIKASI',
            'action'      => $action,
            'status'      => $status,
            'severity'    => $status === 'sukses' ? 'info' : 'warning',
            'description' => $description,
        ]);
    }

    /**
     * Sanitasi data sensitif (rekursif)
     */
    public static function maskSensitiveData(mixed $data): mixed
    {
        if (is_null($data)) {
            return null;
        }

        if (is_object($data)) {
            $data = method_exists($data, 'toArray') ? $data->toArray() : (array)$data;
        }

        if (!is_array($data)) {
            return $data;
        }

        $masked = [];
        foreach ($data as $key => $value) {
            if (in_array(strtolower((string)$key), self::$sensitiveKeys, true)) {
                $masked[$key] = '******** (DISENSOR)';
            } elseif (is_array($value) || is_object($value)) {
                $masked[$key] = self::maskSensitiveData($value);
            } else {
                $masked[$key] = $value;
            }
        }

        return $masked;
    }

    /**
     * Menghapus log aktivitas secara bertahap untuk mencegah database lock dan kehabisan memori.
     */
    public static function pruneLogs(\DateTimeInterface $cutoffDate, int $batchSize = 1000): int
    {
        $totalDeleted = 0;
        $batchSize = max(10, min(5000, $batchSize));

        do {
            $ids = LogAktivitas::where('dibuat_pada', '<', $cutoffDate)
                ->limit($batchSize)
                ->pluck('log_id');

            if ($ids->isEmpty()) {
                break;
            }

            $deleted = LogAktivitas::whereIn('log_id', $ids)->delete();
            $totalDeleted += $deleted;

            if ($deleted >= $batchSize) {
                usleep(10000);
            }
        } while ($deleted >= $batchSize);

        return $totalDeleted;
    }
}
