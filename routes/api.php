<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\SsoController;
use App\Http\Controllers\Api\AdminBkpsdm\DashboardController;
use App\Http\Controllers\Api\AdminBkpsdm\PenggunaController;
use App\Http\Controllers\Api\AdminBkpsdm\SimpegGetNipController;
use App\Http\Controllers\Api\AdminBkpsdm\KomunitasController;
use App\Http\Controllers\Api\AdminBkpsdm\ValidasiPembelajaranController;
use App\Http\Controllers\Api\AdminBkpsdm\VerifikasiJpController;
use App\Http\Controllers\Api\AdminBkpsdm\LaporanController;
use App\Http\Controllers\Api\AdminBkpsdm\PusatBantuanController;
use App\Http\Controllers\Api\AdminBkpsdm\KategoriKursusController;
use App\Http\Controllers\Api\AdminBkpsdm\LogAktivitasController;
use App\Http\Controllers\Api\Root\RootDashboardController;
use App\Http\Controllers\Api\Root\LogAktivitasController as RootLogAktivitasController;
use App\Http\Controllers\Api\Root\BackupDatabaseController;
use App\Http\Controllers\Api\Root\BackupSertifikatTteController;
use App\Http\Controllers\Api\Root\EFileController;
use App\Http\Controllers\Api\Root\ApiClientController;
use App\Http\Controllers\Api\Integration\IntegrationSampleController;

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/forgot-password/check-nip', [AuthController::class, 'checkNip'])->middleware('throttle:check-nip');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:lupa-sandi');
Route::post('/forgot-password/verify', [AuthController::class, 'verifyOtp'])->middleware('throttle:verify-otp');
Route::post('/forgot-password/resend', [AuthController::class, 'resendOtp'])->middleware('throttle:resend-otp');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:reset-sandi');

// Integrasi SSO SANG BULELENG (Keycloak OpenID Connect)
Route::get('/sso/login-url', [SsoController::class, 'loginUrl'])->middleware('throttle:30,1');
Route::post('/sso/callback', [SsoController::class, 'callback'])->middleware('throttle:20,1');
Route::post('/sso/backchannel-logout', [SsoController::class, 'backchannelLogout'])->middleware('throttle:60,1');
Route::post('/sso/logout', [SsoController::class, 'logout'])->middleware('auth:sanctum');

// Verifikasi Sertifikat Publik (Bisa diakses tanpa login saat QR Code discan)
Route::get('/sertifikat/validasi/{code}', [\App\Http\Controllers\Api\CertificateVerificationController::class, 'verify'])
    ->where('code', '.*')
    ->middleware('throttle:certificate-verify');

// Kategori Kursus Publik (Katalog & Filter Pengguna)
Route::get('/kategori-kursus', [KategoriKursusController::class, 'index']);

// Webview Proxy Endpoint untuk Materi Tautan Web (mengeliminasi batasan X-Frame-Options)
Route::get('/webview-proxy', [\App\Http\Controllers\Api\WebviewProxyController::class, 'proxy'])
    ->middleware('throttle:30,1');

// Register Komunitas & Master Dropdown & Submissions
Route::get('/komunitas/available-names', [\App\Http\Controllers\Api\KomunitasRegistrationController::class, 'getAvailableNames']);
Route::get('/komunitas/submissions', [\App\Http\Controllers\Api\KomunitasRegistrationController::class, 'getSubmissions']);
Route::post('/komunitas/register', [\App\Http\Controllers\Api\KomunitasRegistrationController::class, 'register'])
    ->middleware('throttle:15,1');

// Lookup Data Pegawai untuk Auto-Fill Formulir (NIP ⟷ Nama)
Route::get('/pegawai/lookup', [\App\Http\Controllers\Api\PegawaiLookupController::class, 'lookup'])
    ->middleware('throttle:60,1');

Route::middleware(['auth:sanctum', 'account_active'])->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/change-password/request-otp', [AuthController::class, 'changePasswordRequestOtp'])->middleware('throttle:10,1');
    Route::post('/change-password/verify-otp', [AuthController::class, 'changePasswordVerifyOtp'])->middleware('throttle:10,1');
    Route::post('/change-password/verify', [AuthController::class, 'changePasswordVerify'])->middleware('throttle:10,1');
    Route::post('/switch-role', [AuthController::class, 'switchRole']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Sesi Media Terproteksi
    Route::post('/courses/{courseId}/materi/{materiId}/session', [\App\Http\Controllers\Api\PrivateMediaStreamController::class, 'initSession']);

    // FCM Token Management
    Route::post('/fcm-tokens', [\App\Http\Controllers\Api\FcmTokenController::class, 'store'])->middleware('throttle:30,1');
    Route::delete('/fcm-tokens/current', [\App\Http\Controllers\Api\FcmTokenController::class, 'destroyCurrent']);
    Route::delete('/fcm-tokens', [\App\Http\Controllers\Api\FcmTokenController::class, 'destroy']);

    // In-App & Push Notifications
    Route::get('/notifications', [\App\Http\Controllers\Api\NotificationController::class, 'index']);
    Route::get('/notifications/unread-count', [\App\Http\Controllers\Api\NotificationController::class, 'unreadCount']);
    Route::patch('/notifications/read-all', [\App\Http\Controllers\Api\NotificationController::class, 'markAllAsRead']);
    Route::patch('/notifications/{id}/read', [\App\Http\Controllers\Api\NotificationController::class, 'markAsRead']);
    Route::delete('/notifications/clear-all', [\App\Http\Controllers\Api\NotificationController::class, 'destroyAll']);
    Route::delete('/notifications/{id}', [\App\Http\Controllers\Api\NotificationController::class, 'destroy']);
    Route::delete('/notifications', [\App\Http\Controllers\Api\NotificationController::class, 'destroyAll']);
});

// Admin BKPSDM Routes
Route::middleware(['auth:sanctum', 'role:admin_bkpsdm'])->prefix('admin-bkpsdm')->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index']);
    
    // Kategori Kursus
    Route::apiResource('/kategori-kursus', KategoriKursusController::class);
    
    // Pengguna
    Route::post('/pengguna/{id}/reset-password', [PenggunaController::class, 'resetPassword']);
    Route::apiResource('/pengguna', PenggunaController::class);
    Route::get('/simpeg/pegawai/{nip}', [SimpegGetNipController::class, 'show'])
        ->middleware('throttle:30,1');
    
    // Komunitas
    Route::get('/komunitas/export/pdf', [KomunitasController::class, 'exportPdf']);
    Route::get('/komunitas/export/excel', [KomunitasController::class, 'exportExcel']);
    Route::post('/komunitas/{id}/approve', [KomunitasController::class, 'approve']);
    Route::post('/komunitas/{id}/reject', [KomunitasController::class, 'reject']);
    Route::post('/komunitas/{id}', [KomunitasController::class, 'update']);
    Route::apiResource('/komunitas', KomunitasController::class);

    // Approval Konten
    Route::get('/approval', [ValidasiPembelajaranController::class, 'index']);
    Route::get('/approval/{id}', [ValidasiPembelajaranController::class, 'show']);
    Route::post('/approval/{pembelajaran_id}', [ValidasiPembelajaranController::class, 'store']);

    // Verifikasi JP
    Route::get('/verifikasi-jp', [VerifikasiJpController::class, 'index']);
    Route::put('/verifikasi-jp/{pembelajaran_id}', [VerifikasiJpController::class, 'update']);

    // Laporan
    Route::get('/laporan/peserta', [LaporanController::class, 'peserta']);
    Route::get('/laporan/peserta/export', [LaporanController::class, 'exportPeserta']);
    Route::get('/laporan/sertifikat/kpk-courses', [LaporanController::class, 'listKpkCourses']);
    Route::get('/laporan/sertifikat/courses-for-import', [LaporanController::class, 'listCoursesForImport']);
    Route::get('/laporan/sertifikat/courses/{id}/participants', [LaporanController::class, 'getCourseParticipantsForImport']);
    Route::get('/laporan/sertifikat/export-kpk-zip', [LaporanController::class, 'exportKpkCertificatesZip']);
    Route::post('/laporan/sertifikat/import-tte', [LaporanController::class, 'importTte']);
    Route::get('/laporan/ulasan', [LaporanController::class, 'ulasan']);
    Route::get('/laporan/ulasan/export', [LaporanController::class, 'exportUlasan']);
    Route::get('/laporan/teknis', [LaporanController::class, 'laporanTeknis']);
    Route::put('/laporan/teknis/{id}/status', [LaporanController::class, 'updateStatusTeknis']);

    // Riwayat Validasi & Pemindaian Sertifikat
    Route::get('/riwayat-validasi-sertifikat', [\App\Http\Controllers\Api\CertificateVerificationController::class, 'riwayatValidasi']);
    Route::get('/sertifikat/{id}/download', [\App\Http\Controllers\Api\User\SertifikatController::class, 'downloadAdmin']);

    // Pusat Bantuan
    Route::get('/tiket', [PusatBantuanController::class, 'tiket']);
    Route::put('/tiket/{id}/tanggapi', [PusatBantuanController::class, 'tanggapiTiket']);
    Route::get('/faq', [PusatBantuanController::class, 'faq']);
    Route::post('/faq', [PusatBantuanController::class, 'storeFaq']);
    Route::put('/faq/{id}', [PusatBantuanController::class, 'updateFaq']);
    Route::delete('/faq/{id}', [PusatBantuanController::class, 'destroyFaq']);

    // Log Aktivitas (Audit Trail)
    Route::get('/log-aktivitas', [LogAktivitasController::class, 'index']);
    Route::get('/log-aktivitas/statistik', [LogAktivitasController::class, 'statistik']);
    Route::get('/log-aktivitas/export', [LogAktivitasController::class, 'export']);
    Route::get('/log-aktivitas/{id}', [LogAktivitasController::class, 'show']);
});

// Admin Komunitas Routes
Route::middleware(['auth:sanctum', 'role:admin_komunitas'])->prefix('admin-komunitas')->group(function () {
    // Dashboard & Request Akses Komunitas
    Route::get('/dashboard', [\App\Http\Controllers\Api\AdminKomunitas\DashboardController::class, 'index']);
    Route::get('/request-akses', [\App\Http\Controllers\Api\AdminKomunitas\DashboardController::class, 'getRequestAkses']);
    Route::post('/request-akses/approve-all', [\App\Http\Controllers\Api\AdminKomunitas\DashboardController::class, 'approveAllRequestAkses']);
    Route::post('/request-akses/{pendaftaran_id}/approve', [\App\Http\Controllers\Api\AdminKomunitas\DashboardController::class, 'approveRequestAkses']);
    Route::post('/request-akses/{pendaftaran_id}/reject', [\App\Http\Controllers\Api\AdminKomunitas\DashboardController::class, 'rejectRequestAkses']);

    // Pembelajaran
    Route::get('/pembelajaran/{id}/ulasan', [\App\Http\Controllers\Api\AdminKomunitas\PembelajaranController::class, 'getUlasan']);
    Route::delete('/pembelajaran/{id}/surat-pernyataan', [\App\Http\Controllers\Api\AdminKomunitas\PembelajaranController::class, 'hapusSuratPernyataan']);
    Route::post('/pembelajaran/{id}', [\App\Http\Controllers\Api\AdminKomunitas\PembelajaranController::class, 'update']);
    Route::apiResource('/pembelajaran', \App\Http\Controllers\Api\AdminKomunitas\PembelajaranController::class);
    Route::post('/pembelajaran/{id}/ajukan-approval', [\App\Http\Controllers\Api\AdminKomunitas\PembelajaranController::class, 'ajukanApproval']);
    Route::get('/komunitas-saya', [\App\Http\Controllers\Api\AdminKomunitas\PembelajaranController::class, 'myKomunitas']);

    // Request Akses Peserta
    Route::get('/pembelajaran/{id}/request-akses', [\App\Http\Controllers\Api\AdminKomunitas\PembelajaranController::class, 'getRequestAkses']);
    Route::post('/pembelajaran/{id}/request-akses/approve-all', [\App\Http\Controllers\Api\AdminKomunitas\PembelajaranController::class, 'approveAllRequestAkses']);
    Route::post('/pembelajaran/{id}/request-akses/{pendaftaran_id}/approve', [\App\Http\Controllers\Api\AdminKomunitas\PembelajaranController::class, 'approveRequestAkses']);
    Route::post('/pembelajaran/{id}/request-akses/{pendaftaran_id}/reject', [\App\Http\Controllers\Api\AdminKomunitas\PembelajaranController::class, 'rejectRequestAkses']);

    // Modul & Materi
    Route::post('/modul/{id}', [\App\Http\Controllers\Api\AdminKomunitas\ModulController::class, 'update']);
    Route::post('/materi/{id}', [\App\Http\Controllers\Api\AdminKomunitas\MateriController::class, 'update']);
    Route::apiResource('/pembelajaran.modul', \App\Http\Controllers\Api\AdminKomunitas\ModulController::class)->shallow();
    Route::apiResource('/modul.materi', \App\Http\Controllers\Api\AdminKomunitas\MateriController::class)->shallow();

    // Evaluasi
    Route::apiResource('/modul.kuis', \App\Http\Controllers\Api\AdminKomunitas\KuisController::class)->shallow();
    Route::apiResource('/pembelajaran.post-test', \App\Http\Controllers\Api\AdminKomunitas\PostTestController::class)->shallow();
    Route::get('/pembelajaran/{id}/kuesioner', [\App\Http\Controllers\Api\AdminKomunitas\KuesionerController::class, 'index']);
    Route::post('/pembelajaran/{id}/kuesioner', [\App\Http\Controllers\Api\AdminKomunitas\KuesionerController::class, 'storeOrUpdate']);

    // JP & Monitoring
    Route::post('/pembelajaran/{id}/jp', [\App\Http\Controllers\Api\AdminKomunitas\PembelajaranJpController::class, 'store']);
    Route::get('/pembelajaran/{id}/peserta', [\App\Http\Controllers\Api\AdminKomunitas\MonitoringController::class, 'index']);
    Route::get('/laporan-progress', [\App\Http\Controllers\Api\AdminKomunitas\MonitoringController::class, 'laporanProgress']);

    // Pusat Bantuan
    Route::get('/faq', [\App\Http\Controllers\Api\AdminKomunitas\PusatBantuanController::class, 'faq']);
    Route::post('/tiket', [\App\Http\Controllers\Api\AdminKomunitas\PusatBantuanController::class, 'storeTiket']);
    Route::get('/tiket', [\App\Http\Controllers\Api\AdminKomunitas\PusatBantuanController::class, 'myTiket']);
});

// Peserta (User) Routes
Route::middleware(['auth:sanctum', 'role:peserta'])->prefix('user')->group(function () {
    // Dashboard
    Route::get('/dashboard', [\App\Http\Controllers\Api\User\DashboardController::class, 'index']);
    Route::post('/sync-simpeg', [\App\Http\Controllers\Api\User\DashboardController::class, 'syncSimpeg'])
        ->middleware('throttle:10,1');

    // Katalog & Pendaftaran
    Route::get('/katalog', [\App\Http\Controllers\Api\User\KatalogController::class, 'index']);
    Route::post('/katalog/{pembelajaran_id}/enroll', [\App\Http\Controllers\Api\User\KatalogController::class, 'enroll']);

    // Pelatihanku & Detail Pelatihan
    Route::get('/my-courses', [\App\Http\Controllers\Api\User\MyCourseController::class, 'index']);
    Route::get('/courses/{id}', [\App\Http\Controllers\Api\User\CourseDetailController::class, 'show']);
    Route::post('/courses/{id}/mark-read', [\App\Http\Controllers\Api\User\CourseDetailController::class, 'markRead']);
    Route::post('/courses/{id}/ulasan', [\App\Http\Controllers\Api\User\CourseDetailController::class, 'submitUlasan']);
    Route::post('/courses/{pembelajaran_id}/materi/{materi_id}/read', [\App\Http\Controllers\Api\User\CourseDetailController::class, 'markMateriAsRead']);
    Route::post('/courses/{courseId}/materi/{materiId}/session', [\App\Http\Controllers\Api\PrivateMediaStreamController::class, 'initSession']);
    Route::get('/courses/{pembelajaran_id}/materi/{materi_id}/download', [\App\Http\Controllers\Api\User\CourseDetailController::class, 'downloadMateri']);

    // Post Test, Kuis, Pre-Test & Sertifikat
    Route::get('/courses/{pembelajaran_id}/modul/{modul_id}/kuis/{kuis_id}', [\App\Http\Controllers\Api\User\KuisController::class, 'show']);
    Route::post('/courses/{pembelajaran_id}/modul/{modul_id}/kuis/{kuis_id}/submit', [\App\Http\Controllers\Api\User\KuisController::class, 'submit']);
    Route::get('/courses/{pembelajaran_id}/materi/{materi_id}/pre-test', [\App\Http\Controllers\Api\User\KuisController::class, 'showPreTest']);
    Route::post('/courses/{pembelajaran_id}/materi/{materi_id}/pre-test/submit', [\App\Http\Controllers\Api\User\KuisController::class, 'submitPreTest']);

    Route::get('/courses/{pembelajaran_id}/post-test', [\App\Http\Controllers\Api\User\PostTestController::class, 'show']);
    Route::post('/courses/{pembelajaran_id}/post-test/submit', [\App\Http\Controllers\Api\User\PostTestController::class, 'submit']);
    Route::get('/courses/{id}/kuesioner', [\App\Http\Controllers\Api\User\KuesionerController::class, 'index']);
    Route::post('/courses/{id}/kuesioner/submit', [\App\Http\Controllers\Api\User\KuesionerController::class, 'submit']);
    Route::get('/certificates', [\App\Http\Controllers\Api\User\SertifikatController::class, 'index']);
    Route::get('/certificates/{id}/download', [\App\Http\Controllers\Api\User\SertifikatController::class, 'download']);
    Route::get('/courses/{pembelajaran_id}/certificate/download', [\App\Http\Controllers\Api\User\SertifikatController::class, 'downloadByCourse']);

    // Pusat Bantuan
    Route::get('/bantuan/faq', [\App\Http\Controllers\Api\User\BantuanController::class, 'faq']);
    Route::post('/bantuan/tiket', [\App\Http\Controllers\Api\User\BantuanController::class, 'submitTiket']);

    // Komunitas
    Route::get('/komunitas', [\App\Http\Controllers\Api\User\KomunitasController::class, 'index']);
    Route::post('/komunitas/{id}/join', [\App\Http\Controllers\Api\User\KomunitasController::class, 'join']);
});

// Admin System (Root) Routes
Route::middleware(['auth:sanctum', 'role:root'])->prefix('root')->group(function () {
    // 1. Dashboard & Server Health
    Route::get('/dashboard', [RootDashboardController::class, 'index']);
    Route::get('/health-check', [RootDashboardController::class, 'healthCheck']);

    // 2. Log Aktivitas (Audit Trail Sistem)
    Route::get('/log-aktivitas', [RootLogAktivitasController::class, 'index']);
    Route::get('/log-aktivitas/statistik', [RootLogAktivitasController::class, 'statistik']);
    Route::get('/log-aktivitas/export', [RootLogAktivitasController::class, 'export']);
    Route::get('/log-aktivitas/{id}', [RootLogAktivitasController::class, 'show']);
    Route::post('/log-aktivitas/prune', [RootLogAktivitasController::class, 'prune']);

    // 3. Backup Database
    Route::get('/backup-db', [BackupDatabaseController::class, 'index']);
    Route::get('/backup-db/info', [BackupDatabaseController::class, 'dbInfo']);
    Route::post('/backup-db/generate', [BackupDatabaseController::class, 'generate']);
    Route::get('/backup-db/{id}/download', [BackupDatabaseController::class, 'download']);
    Route::delete('/backup-db/{id}', [BackupDatabaseController::class, 'destroy']);

    // 4. Backup Sertifikat ber-TTE (Arsip PDF TTE BSrE)
    Route::get('/backup-sertifikat-tte', [BackupSertifikatTteController::class, 'index']);
    Route::get('/backup-sertifikat-tte/overview', [BackupSertifikatTteController::class, 'overview']);
    Route::get('/backup-sertifikat-tte/certificates', [BackupSertifikatTteController::class, 'certificates']);
    Route::get('/backup-sertifikat-tte/certificates/{sertifikatId}/download', [BackupSertifikatTteController::class, 'downloadSingleCertificate']);
    Route::post('/backup-sertifikat-tte/generate', [BackupSertifikatTteController::class, 'generate']);
    Route::post('/backup-sertifikat-tte/{id}/verify', [BackupSertifikatTteController::class, 'verify']);
    Route::post('/backup-sertifikat-tte/{id}/download-ticket', [BackupSertifikatTteController::class, 'createDownloadTicket']);
    Route::get('/backup-sertifikat-tte/{id}/download', [BackupSertifikatTteController::class, 'download']);
    Route::delete('/backup-sertifikat-tte/{id}', [BackupSertifikatTteController::class, 'destroy']);

    // 5. E-File (Storage Management)
    Route::get('/e-file/summary', [EFileController::class, 'summary']);
    Route::get('/e-file/files', [EFileController::class, 'listFiles']);
    Route::get('/e-file/download', [EFileController::class, 'downloadFile']);
    Route::get('/e-file/scan-orphans', [EFileController::class, 'scanOrphans']);
    Route::post('/e-file/clean-orphans', [EFileController::class, 'cleanOrphans']);
    Route::delete('/e-file/file', [EFileController::class, 'deleteFile']);

    // 6. Manajemen API Client & Token Integrasi
    Route::get('/api-clients/scopes', [ApiClientController::class, 'scopes']);
    Route::get('/api-clients', [ApiClientController::class, 'index']);
    Route::post('/api-clients', [ApiClientController::class, 'store']);
    Route::get('/api-clients/{id}', [ApiClientController::class, 'show'])->whereNumber('id');
    Route::put('/api-clients/{id}', [ApiClientController::class, 'update'])->whereNumber('id');
    Route::patch('/api-clients/{id}/toggle-status', [ApiClientController::class, 'toggleStatus'])->whereNumber('id');
    Route::post('/api-clients/{id}/regenerate-token', [ApiClientController::class, 'regenerateToken'])->whereNumber('id');
    Route::delete('/api-clients/{id}', [ApiClientController::class, 'destroy'])->whereNumber('id');
});

// API Integrasi Eksternal (Autentikasi via Bearer Token Aplikasi Client + Scope)
Route::prefix('integration')->middleware('throttle:120,1')->group(function () {
    Route::get('/ping', [IntegrationSampleController::class, 'ping'])
        ->middleware('api_client:integration:ping');

    Route::get('/kursus', [IntegrationSampleController::class, 'kursus'])
        ->middleware('api_client:kursus:read');

    Route::get('/pegawai', [IntegrationSampleController::class, 'pegawai'])
        ->middleware('api_client:pegawai:read');
    Route::get('/pegawai/{nip}', [IntegrationSampleController::class, 'pegawaiDetail'])
        ->middleware('api_client:pegawai:read');

    Route::get('/jp', [IntegrationSampleController::class, 'rekapJp'])
        ->middleware('api_client:jp:read');
    Route::get('/jp/{nip}', [IntegrationSampleController::class, 'rekapJpByNip'])
        ->middleware('api_client:jp:read');

    Route::get('/sertifikat', [IntegrationSampleController::class, 'sertifikat'])
        ->middleware('api_client:sertifikat:read');
    Route::get('/sertifikat/{id}/pdf', [IntegrationSampleController::class, 'sertifikatPdf'])
        ->middleware('api_client:sertifikat:read');
    Route::get('/sertifikat/{id}', [IntegrationSampleController::class, 'sertifikatDetail'])
        ->middleware('api_client:sertifikat:read')
        ->where('id', '.*');
});

// Streaming Arsip Backup Sertifikat ber-TTE dengan One-Time Ticket (TTL 60 detik, terikat IP & User Root)
Route::get('/root/backup-sertifikat-tte/{id}/stream', [BackupSertifikatTteController::class, 'streamByTicket'])
    ->middleware('throttle:30,1');

// Private Media Streaming (SCORM, H5P, Video, Dokumen)
Route::prefix('media')->group(function () {
    Route::get('/scorm/{folder}/{path?}', [\App\Http\Controllers\Api\PrivateMediaStreamController::class, 'serveScorm'])
        ->where('path', '.*');
    Route::get('/h5p/{folder}/{path?}', [\App\Http\Controllers\Api\PrivateMediaStreamController::class, 'serveH5p'])
        ->where('path', '.*');
    Route::get('/video/{filename}', [\App\Http\Controllers\Api\PrivateMediaStreamController::class, 'serveVideo']);
    Route::get('/dokumen/{filename}', [\App\Http\Controllers\Api\PrivateMediaStreamController::class, 'serveDokumen']);
});

// Knowledge Management System (KMS) API Routes
Route::prefix('kms')->group(base_path('routes/kms.php'));



