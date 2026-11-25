<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Materi;
use App\Models\Pembelajaran;
use App\Models\PendaftaranPembelajaran;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PrivateMediaStreamController extends Controller
{
    /**
     * Inisialisasi sesi media pembelajaran terproteksi.
     * Dipanggil oleh frontend sebelum memuat player iframe atau video.
     */
    public function initSession(Request $request, $courseId, $materiId)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Otentikasi diperlukan.'], 401);
        }

        $pembelajaran = Pembelajaran::find($courseId);
        if (!$pembelajaran) {
            return response()->json(['message' => 'Pelatihan tidak ditemukan.'], 404);
        }

        $materi = Materi::with('modul')->find($materiId);
        if (!$materi || !$materi->modul || (string) $materi->modul->pembelajaran_id !== (string) $courseId) {
            return response()->json(['message' => 'Materi tidak valid dalam pelatihan ini.'], 404);
        }

        // Otorisasi hak akses
        $userRole = $user->peran ?? 'peserta';
        $isPrivileged = in_array($userRole, ['root', 'admin_bkpsdm', 'admin_komunitas']);

        if (!$isPrivileged) {
            $pendaftaran = PendaftaranPembelajaran::where('pengguna_id', $user->pengguna_id)
                ->where('pembelajaran_id', $courseId)
                ->first();

            if (!$pendaftaran || !$pendaftaran->isDisetujui()) {
                return response()->json([
                    'message' => 'Akses materi belum disetujui atau Anda belum terdaftar dalam pelatihan ini.'
                ], 403);
            }
        }

        // Generate encrypted session payload
        $sessionId = Str::random(40);
        $payload = [
            'user_id'    => $user->pengguna_id,
            'course_id'  => (string) $courseId,
            'materi_id'  => (string) $materiId,
            'session_id' => $sessionId,
            'expires_at' => now()->addHours(3)->timestamp,
        ];

        $token = Crypt::encryptString(json_encode($payload));

        // Cookie scoped ke /api/media/
        $cookie = cookie(
            'corpu_media_session',
            $token,
            180,              // 180 menit = 3 jam
            '/api/media',      // path
            null,             // domain (default host)
            $request->secure(),
            true,             // HttpOnly
            false,            // raw
            'Lax'             // SameSite
        );

        return response()->json([
            'success'            => true,
            'media_token'        => $token,
            'expires_in_seconds' => 10800,
        ])->withCookie($cookie);
    }

    /**
     * Alirkan berkas paket SCORM
     */
    public function serveScorm(Request $request, string $folder, string $path = 'index.html')
    {
        if (!preg_match('/^[a-zA-Z0-9_-]+$/', $folder)) {
            abort(400, 'Identifier folder SCORM tidak valid.');
        }

        $cleanPath = ltrim(str_replace('\\', '/', $path), '/');
        if (empty($cleanPath)) {
            $cleanPath = 'index.html';
        }

        if (str_contains($cleanPath, '../') || str_contains($cleanPath, '..\\')) {
            abort(400, 'Deteksi path traversal.');
        }

        $this->resolveMediaAuthorization($request, 'scorm', $folder);

        $relPath = 'scorm/' . $folder . '/' . $cleanPath;
        $absolutePath = $this->resolvePhysicalPath($relPath);

        if (!$absolutePath || !File::exists($absolutePath) || File::isDirectory($absolutePath)) {
            abort(404, 'Berkas SCORM tidak ditemukan.');
        }

        return $this->streamFileResponse($request, $absolutePath, $relPath);
    }

    /**
     * Alirkan berkas paket H5P
     */
    public function serveH5p(Request $request, string $folder, string $path = 'index.html')
    {
        if (!preg_match('/^[a-zA-Z0-9_-]+$/', $folder)) {
            abort(400, 'Identifier folder H5P tidak valid.');
        }

        $cleanPath = ltrim(str_replace('\\', '/', $path), '/');
        if (empty($cleanPath)) {
            $cleanPath = 'index.html';
        }

        if (str_contains($cleanPath, '../') || str_contains($cleanPath, '..\\')) {
            abort(400, 'Deteksi path traversal.');
        }

        $this->resolveMediaAuthorization($request, 'h5p', $folder);

        $relPath = 'h5p/' . $folder . '/' . $cleanPath;
        $absolutePath = $this->resolvePhysicalPath($relPath);

        if (!$absolutePath || !File::exists($absolutePath) || File::isDirectory($absolutePath)) {
            abort(404, 'Berkas H5P tidak ditemukan.');
        }

        return $this->streamFileResponse($request, $absolutePath, $relPath);
    }

    /**
     * Alirkan video MP4 materi terproteksi
     */
    public function serveVideo(Request $request, string $filename)
    {
        $cleanFilename = basename($filename);
        if ($cleanFilename !== $filename || empty($cleanFilename)) {
            abort(400, 'Nama berkas video tidak valid.');
        }

        $this->resolveMediaAuthorization($request, 'video', $cleanFilename);

        $relPath = 'materi_video/' . $cleanFilename;
        $absolutePath = $this->resolvePhysicalPath($relPath);

        if (!$absolutePath || !File::exists($absolutePath) || File::isDirectory($absolutePath)) {
            abort(404, 'Berkas video pembelajaran tidak ditemukan.');
        }

        return $this->streamFileResponse($request, $absolutePath, $relPath);
    }

    /**
     * Alirkan dokumen PDF materi terproteksi
     */
    public function serveDokumen(Request $request, string $filename)
    {
        $cleanFilename = basename($filename);
        if ($cleanFilename !== $filename || empty($cleanFilename)) {
            abort(400, 'Nama berkas dokumen tidak valid.');
        }

        $this->resolveMediaAuthorization($request, 'dokumen', $cleanFilename);

        $relPath = 'materi_pdf/' . $cleanFilename;
        $absolutePath = $this->resolvePhysicalPath($relPath);

        // Fallback cek nama alternatif materi_dokumen jika ada
        if (!$absolutePath || !File::exists($absolutePath)) {
            $altRel = 'materi_dokumen/' . $cleanFilename;
            $altPath = $this->resolvePhysicalPath($altRel);
            if ($altPath && File::exists($altPath)) {
                $relPath = $altRel;
                $absolutePath = $altPath;
            }
        }

        if (!$absolutePath || !File::exists($absolutePath) || File::isDirectory($absolutePath)) {
            abort(404, 'Berkas dokumen pembelajaran tidak ditemukan.');
        }

        return $this->streamFileResponse($request, $absolutePath, $relPath);
    }

    /**
     * Validasi sesi otentikasi media
     */
    protected function resolveMediaAuthorization(Request $request, string $mediaType, string $identifier): array
    {
        $token = $request->cookie('corpu_media_session')
            ?: $request->query('media_token')
            ?: $request->bearerToken();

        if (!$token) {
            // Cek jika pengguna sudah terotentikasi via session/sanctum web
            $user = $request->user('sanctum') ?: auth('sanctum')->user();
            if ($user) {
                return ['user_id' => $user->pengguna_id];
            }

            abort(401, 'Akses ditolak: Sesi otentikasi media tidak ditemukan. Silakan login terlebih dahulu.');
        }

        try {
            $decrypted = null;
            try {
                $decrypted = Crypt::decryptString($token);
            } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
                // Tangani kasus ketika karakter '+' pada base64 URL diubah menjadi spasi oleh PHP query parser
                $decrypted = Crypt::decryptString(str_replace(' ', '+', $token));
            }
            $data = json_decode($decrypted, true);

            if (!is_array($data) || !isset($data['expires_at'])) {
                abort(403, 'Format token sesi media tidak valid.');
            }

            if ($data['expires_at'] < now()->timestamp) {
                abort(403, 'Sesi media telah kadaluarsa. Silakan muat ulang halaman pelatihan.');
            }

            return $data;
        } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
            // Jika token bukan encrypted string tetapi Sanctum token
            $user = auth('sanctum')->user();
            if ($user) {
                return ['user_id' => $user->pengguna_id];
            }

            abort(403, 'Token sesi media tidak valid atau telah kadaluarsa.');
        }
    }

    /**
     * Cari jalur fisik berkas pada disk private terlebih dahulu, fallback ke public
     */
    protected function resolvePhysicalPath(string $relativePath): ?string
    {
        $privatePath = Storage::disk('private')->path($relativePath);
        if (File::exists($privatePath)) {
            return $privatePath;
        }

        $publicPath = Storage::disk('public')->path($relativePath);
        if (File::exists($publicPath)) {
            return $publicPath;
        }

        return null;
    }

    /**
     * Kirim respons berkas dengan dukungan HTTP 206 Partial Content (Byte-Range) dan X-Accel
     */
    protected function streamFileResponse(Request $request, string $absolutePath, string $internalRelativePath)
    {
        $mime = $this->getMimeType($absolutePath);

        // Jika mode Nginx X-Accel diaktifkan di production
        if (config('filesystems.use_x_accel', false)) {
            $response = response('', 200, [
                'X-Accel-Redirect' => '/internal-private-media/' . ltrim($internalRelativePath, '/'),
                'Content-Type'     => $mime,
                'Accept-Ranges'    => 'bytes',
            ]);
        } else {
            // Native Symfony BinaryFileResponse (mendukung HTTP 206 Range untuk pemutaran video)
            $response = new BinaryFileResponse($absolutePath);
            $response->headers->set('Content-Type', $mime);
            $response->headers->set('Accept-Ranges', 'bytes');
            $response->setAutoEtag();
            $response->prepare($request);
        }

        // Jika permintaan menggunakan media_token via query dan browser belum memiliki cookie corpu_media_session,
        // pasang cookie pada respons agar sub-asset dalam iframe (video, script, gambar) mewarisi cookie secara otomatis.
        $tokenFromQuery = $request->query('media_token');
        if ($tokenFromQuery && !$request->hasCookie('corpu_media_session')) {
            $response->headers->setCookie(
                cookie(
                    'corpu_media_session',
                    $tokenFromQuery,
                    180,
                    '/api/media',
                    null,
                    $request->secure(),
                    true,
                    false,
                    'Lax'
                )
            );
        }

        return $response;
    }

    /**
     * Pemetaan MIME type berdasarkan ekstensi berkas
     */
    protected function getMimeType(string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        $map = [
            'html'  => 'text/html; charset=UTF-8',
            'htm'   => 'text/html; charset=UTF-8',
            'js'    => 'application/javascript; charset=UTF-8',
            'mjs'   => 'application/javascript; charset=UTF-8',
            'css'   => 'text/css; charset=UTF-8',
            'json'  => 'application/json',
            'xml'   => 'application/xml',
            'mp4'   => 'video/mp4',
            'webm'  => 'video/webm',
            'ogg'   => 'video/ogg',
            'mp3'   => 'audio/mpeg',
            'wav'   => 'audio/wav',
            'png'   => 'image/png',
            'jpg'   => 'image/jpeg',
            'jpeg'  => 'image/jpeg',
            'gif'   => 'image/gif',
            'svg'   => 'image/svg+xml',
            'webp'  => 'image/webp',
            'ico'   => 'image/x-icon',
            'pdf'   => 'application/pdf',
            'woff'  => 'font/woff',
            'woff2' => 'font/woff2',
            'ttf'   => 'font/ttf',
            'eot'   => 'application/vnd.ms-fontobject',
            'vtt'   => 'text/vtt',
            'txt'   => 'text/plain; charset=UTF-8',
        ];

        return $map[$ext] ?? (mime_content_type($path) ?: 'application/octet-stream');
    }
}
