<?php

namespace App\Http\Controllers\Api\Root;

use App\Http\Controllers\Controller;
use App\Models\BackupSertifikatTte;
use App\Models\Pengguna;
use App\Models\Sertifikat;
use App\Services\CertificateTteBackupService;
use App\Services\LogAktivitasService;
use App\Services\StorageManagerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class BackupSertifikatTteController extends Controller
{
    public const DOWNLOAD_TICKET_PREFIX = 'root_tte_backup_dl_ticket:';
    public const DOWNLOAD_TICKET_TTL_SECONDS = 60;

    /**
     * Daftar riwayat arsip backup sertifikat ber-TTE (berpaginasi) + ringkasan overview.
     */
    public function index(Request $request): JsonResponse
    {
        CertificateTteBackupService::reconcileStaleRunningBackups();

        $perPage = max(5, min(50, (int) $request->query('per_page', 15)));
        $statusFilter = trim((string) $request->query('status', ''));
        $cakupanFilter = trim((string) $request->query('cakupan', ''));

        $query = BackupSertifikatTte::with('dibuatOleh:pengguna_id,nama_lengkap,nip')
            ->orderByDesc('dibuat_pada');

        if (in_array($statusFilter, ['berjalan', 'sukses', 'gagal'], true)) {
            $query->where('status', $statusFilter);
        }

        if (in_array($cakupanFilter, ['semua', 'pembelajaran', 'komunitas', 'rentang_tanggal'], true)) {
            $query->where('cakupan', $cakupanFilter);
        }

        $backups = $query->paginate($perPage);

        $backups->getCollection()->transform(function (BackupSertifikatTte $item) {
            $realPath = CertificateTteBackupService::resolveSafeBackupPath($item->lokasi_penyimpanan);
            $item->file_exists = $realPath !== null;
            $item->ukuran_formatted = StorageManagerService::formatBytes((int) $item->ukuran_bytes);
            return $item;
        });

        $overview = CertificateTteBackupService::getOverviewStats();

        return response()->json([
            'status' => 'success',
            'data' => $backups,
            'overview' => $overview,
        ]);
    }

    /**
     * Ringkasan statistik kesiapan berkas TTE dan opsi filter.
     */
    public function overview(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => CertificateTteBackupService::getOverviewStats(),
        ]);
    }

    /**
     * Daftar sertifikat ber-TTE terdata untuk Tab Audit Berkas Fisik.
     */
    public function certificates(Request $request): JsonResponse
    {
        $filters = $request->only([
            'search',
            'pembelajaran_id',
            'komunitas_id',
            'physical_status',
            'page',
            'per_page',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => CertificateTteBackupService::listSignedCertificates($filters),
        ]);
    }

    /**
     * Unduh satuan berkas PDF sertifikat ber-TTE oleh Root untuk inspeksi fisik.
     */
    public function downloadSingleCertificate(string $sertifikatId, Request $request): BinaryFileResponse|JsonResponse
    {
        $sertifikat = Sertifikat::where('sertifikat_id', $sertifikatId)
            ->where('status_tte', Sertifikat::STATUS_SIGNED)
            ->first();

        if (!$sertifikat) {
            return response()->json([
                'status' => 'error',
                'message' => 'Data sertifikat ber-TTE tidak ditemukan.',
            ], 404);
        }

        $realPath = CertificateTteBackupService::resolveSafeSignedCertificatePath($sertifikat->signed_file_path);
        if (!$realPath) {
            return response()->json([
                'status' => 'error',
                'message' => 'Berkas fisik PDF sertifikat ber-TTE tidak ditemukan di penyimpanan privat server.',
            ], 404);
        }

        $nipClean = preg_replace('/[^0-9A-Za-z_-]/', '', (string) ($sertifikat->nip_snapshot ?: 'sertifikat'));
        $downloadName = ($nipClean ?: 'sertifikat') . '_sign.pdf';

        LogAktivitasService::log([
            'user' => $request->user(),
            'module' => 'BACKUP_TTE',
            'action' => 'DOWNLOAD_SINGLE',
            'status' => 'sukses',
            'severity' => 'info',
            'description' => "Root mengunduh berkas sertifikat ber-TTE satuan untuk inspeksi: {$sertifikat->nomor_sertifikat} ({$downloadName})",
            'subject_type' => Sertifikat::class,
            'subject_id' => $sertifikat->sertifikat_id,
        ]);

        return response()->download($realPath, $downloadName, [
            'Content-Type' => 'application/pdf',
        ]);
    }

    /**
     * Memicu pembuatan arsip backup sertifikat ber-TTE (.zip) baru.
     */
    public function generate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'cakupan' => 'nullable|in:semua,pembelajaran,komunitas,rentang_tanggal',
            'pembelajaran_id' => 'required_if:cakupan,pembelajaran|nullable|integer|min:1',
            'komunitas_id' => 'required_if:cakupan,komunitas|nullable|integer|min:1',
            'tanggal_mulai' => 'required_if:cakupan,rentang_tanggal|nullable|date',
            'tanggal_selesai' => 'required_if:cakupan,rentang_tanggal|nullable|date|after_or_equal:tanggal_mulai',
            'verify_hash' => 'nullable|boolean',
        ], [
            'pembelajaran_id.required_if' => 'Pilih pelatihan terlebih dahulu untuk cakupan backup per pelatihan.',
            'komunitas_id.required_if' => 'Pilih komunitas terlebih dahulu untuk cakupan backup per komunitas.',
            'tanggal_mulai.required_if' => 'Tanggal mulai wajib diisi untuk cakupan rentang tanggal.',
            'tanggal_selesai.required_if' => 'Tanggal selesai wajib diisi untuk cakupan rentang tanggal.',
            'tanggal_selesai.after_or_equal' => 'Tanggal selesai harus sama atau lebih baru dari tanggal mulai.',
        ]);

        try {
            $backup = CertificateTteBackupService::createBackup(
                $request->user(),
                [
                    'cakupan' => $validated['cakupan'] ?? BackupSertifikatTte::CAKUPAN_SEMUA,
                    'pembelajaran_id' => $validated['pembelajaran_id'] ?? null,
                    'komunitas_id' => $validated['komunitas_id'] ?? null,
                    'tanggal_mulai' => $validated['tanggal_mulai'] ?? null,
                    'tanggal_selesai' => $validated['tanggal_selesai'] ?? null,
                    'verify_hash' => $validated['verify_hash'] ?? true,
                ],
                'manual'
            );

            $backup->file_exists = true;
            $backup->ukuran_formatted = StorageManagerService::formatBytes((int) $backup->ukuran_bytes);

            $missingNote = $backup->total_berkas_hilang > 0
                ? " ({$backup->total_berkas_hilang} berkas fisik tidak ditemukan dan dilewati)"
                : '';

            return response()->json([
                'status' => 'success',
                'message' => "Arsip backup {$backup->nama_file} berhasil dibuat: {$backup->total_berkas_dikemas} PDF dikemas{$missingNote}.",
                'data' => $backup,
            ], 201);
        } catch (RuntimeException $e) {
            $statusCode = in_array($e->getCode(), [409, 422, 507], true) ? $e->getCode() : 500;
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], $statusCode);
        } catch (Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal membuat arsip backup sertifikat ber-TTE: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Verifikasi ulang integritas SHA-256 & struktur ZIP berkas arsip di disk.
     */
    public function verify($id, Request $request): JsonResponse
    {
        $backup = BackupSertifikatTte::find($id);
        if (!$backup) {
            return response()->json([
                'status' => 'error',
                'message' => 'Data riwayat backup sertifikat TTE tidak ditemukan.',
            ], 404);
        }

        $result = CertificateTteBackupService::verifyArchiveIntegrity($backup, $request->user());

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    /**
     * Membuat tiket unduhan sekali pakai (TTL 60 detik) untuk streaming browser tanpa beban RAM Blob.
     */
    public function createDownloadTicket($id, Request $request): JsonResponse
    {
        $backup = BackupSertifikatTte::find($id);
        if (!$backup) {
            return response()->json([
                'status' => 'error',
                'message' => 'Data riwayat backup sertifikat TTE tidak ditemukan.',
            ], 404);
        }

        $realPath = CertificateTteBackupService::resolveSafeBackupPath($backup->lokasi_penyimpanan);
        if (!$realPath) {
            return response()->json([
                'status' => 'error',
                'message' => 'Berkas fisik arsip ZIP tidak ditemukan di direktori penyimpanan server.',
            ], 404);
        }

        $ticket = Str::random(64);
        Cache::put(
            self::DOWNLOAD_TICKET_PREFIX . $ticket,
            [
                'backup_tte_id' => (int) $backup->backup_tte_id,
                'pengguna_id' => $request->user()?->pengguna_id,
                'ip' => $request->ip(),
            ],
            now()->addSeconds(self::DOWNLOAD_TICKET_TTL_SECONDS)
        );

        $streamUrl = url("/api/root/backup-sertifikat-tte/{$backup->backup_tte_id}/stream") . '?ticket=' . urlencode($ticket);

        return response()->json([
            'status' => 'success',
            'data' => [
                'download_url' => $streamUrl,
                'nama_file' => $backup->nama_file,
                'ukuran_bytes' => (int) $backup->ukuran_bytes,
                'expires_in' => self::DOWNLOAD_TICKET_TTL_SECONDS,
            ],
        ]);
    }

    /**
     * Streaming langsung arsip backup menggunakan one-time ticket (tanpa mengekspos Bearer token di URL).
     */
    public function streamByTicket($id, Request $request): BinaryFileResponse|JsonResponse
    {
        $ticket = trim((string) $request->query('ticket', ''));
        if ($ticket === '' || strlen($ticket) < 32) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tiket unduhan tidak valid atau tidak disertakan.',
            ], 403);
        }

        $payload = Cache::pull(self::DOWNLOAD_TICKET_PREFIX . $ticket);
        if (!is_array($payload) || (int) ($payload['backup_tte_id'] ?? 0) !== (int) $id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tiket unduhan sudah kedaluwarsa atau sudah digunakan. Silakan klik Unduh ulang.',
            ], 403);
        }

        if (!empty($payload['ip']) && $request->ip() && $payload['ip'] !== $request->ip()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tiket unduhan tidak cocok dengan alamat IP peminta.',
            ], 403);
        }

        $backup = BackupSertifikatTte::find($id);
        if (!$backup) {
            return response()->json([
                'status' => 'error',
                'message' => 'Data riwayat backup sertifikat TTE tidak ditemukan.',
            ], 404);
        }

        $realPath = CertificateTteBackupService::resolveSafeBackupPath($backup->lokasi_penyimpanan);
        if (!$realPath) {
            return response()->json([
                'status' => 'error',
                'message' => 'Berkas fisik arsip ZIP tidak ditemukan di direktori penyimpanan server.',
            ], 404);
        }

        $user = !empty($payload['pengguna_id']) ? Pengguna::find($payload['pengguna_id']) : null;
        LogAktivitasService::log([
            'user' => $user,
            'module' => 'BACKUP_TTE',
            'action' => 'DOWNLOAD',
            'status' => 'sukses',
            'severity' => 'warning',
            'description' => "Root mengunduh arsip backup sertifikat ber-TTE: {$backup->nama_file} (" . StorageManagerService::formatBytes((int) $backup->ukuran_bytes) . ")",
            'subject_type' => BackupSertifikatTte::class,
            'subject_id' => $backup->backup_tte_id,
        ]);

        return response()->download($realPath, $backup->nama_file, [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    /**
     * Unduh langsung arsip backup dengan autentikasi Sanctum Bearer (kompatibilitas API).
     */
    public function download($id, Request $request): BinaryFileResponse|JsonResponse
    {
        $backup = BackupSertifikatTte::find($id);
        if (!$backup) {
            return response()->json([
                'status' => 'error',
                'message' => 'Data riwayat backup sertifikat TTE tidak ditemukan.',
            ], 404);
        }

        $realPath = CertificateTteBackupService::resolveSafeBackupPath($backup->lokasi_penyimpanan);
        if (!$realPath) {
            return response()->json([
                'status' => 'error',
                'message' => 'Berkas fisik arsip ZIP tidak ditemukan di direktori penyimpanan server.',
            ], 404);
        }

        LogAktivitasService::log([
            'user' => $request->user(),
            'module' => 'BACKUP_TTE',
            'action' => 'DOWNLOAD',
            'status' => 'sukses',
            'severity' => 'warning',
            'description' => "Root mengunduh arsip backup sertifikat ber-TTE: {$backup->nama_file} (" . StorageManagerService::formatBytes((int) $backup->ukuran_bytes) . ")",
            'subject_type' => BackupSertifikatTte::class,
            'subject_id' => $backup->backup_tte_id,
        ]);

        return response()->download($realPath, $backup->nama_file, [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    /**
     * Hapus arsip backup (.zip) beserta catatan riwayatnya (tidak menyentuh sertifikat aktif peserta).
     */
    public function destroy($id, Request $request): JsonResponse
    {
        $backup = BackupSertifikatTte::find($id);
        if (!$backup) {
            return response()->json([
                'status' => 'error',
                'message' => 'Data riwayat backup sertifikat TTE tidak ditemukan.',
            ], 404);
        }

        if ($backup->status === BackupSertifikatTte::STATUS_BERJALAN && CertificateTteBackupService::isBackupRunning()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tidak dapat menghapus arsip yang sedang dalam proses pengemasan.',
            ], 409);
        }

        $fileName = $backup->nama_file;
        $realPath = CertificateTteBackupService::resolveSafeBackupPath($backup->lokasi_penyimpanan);
        if ($realPath && is_file($realPath)) {
            @unlink($realPath);
        }

        $backup->delete();

        LogAktivitasService::log([
            'user' => $request->user(),
            'module' => 'BACKUP_TTE',
            'action' => 'DELETE',
            'status' => 'sukses',
            'severity' => 'danger',
            'description' => "Root menghapus arsip backup sertifikat ber-TTE: {$fileName} (sertifikat aktif peserta tetap utuh).",
        ]);

        return response()->json([
            'status' => 'success',
            'message' => "Arsip backup {$fileName} berhasil dihapus dari penyimpanan cadangan.",
        ]);
    }
}
