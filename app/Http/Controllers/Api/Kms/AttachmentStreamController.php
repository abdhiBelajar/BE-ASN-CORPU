<?php

namespace App\Http\Controllers\Api\Kms;

use App\Http\Controllers\Controller;
use App\Models\Kms\KmsAttachment;
use App\Models\Pengguna;
use App\Services\Kms\KmsAttachmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Streaming inline dan unduhan berkas PDF privat KMS dengan kontrol otorisasi ketat.
 */
class AttachmentStreamController extends Controller
{
    public function __construct(
        protected KmsAttachmentService $attachmentService,
    ) {}

    public function preview(Request $request, string $id): Response
    {
        return $this->serve($request, $id, false);
    }

    public function download(Request $request, string $id): Response
    {
        return $this->serve($request, $id, true);
    }

    protected function serve(Request $request, string $id, bool $asDownload): Response
    {
        $attachment = KmsAttachment::query()->with('knowledge')->find($id);
        if (!$attachment) {
            return response()->json(['message' => 'Lampiran tidak ditemukan.'], 404);
        }

        $viewer = $this->resolveViewer($request);
        if (!Gate::forUser($viewer)->allows('access', $attachment)) {
            $status = $viewer ? 403 : 401;

            return response()->json([
                'message' => $viewer
                    ? 'Anda tidak memiliki izin mengakses dokumen ini.'
                    : 'Silakan login terlebih dahulu untuk mengakses dokumen ini.',
            ], $status);
        }

        if (!Storage::disk($attachment->disk)->exists($attachment->file_path)) {
            return response()->json(['message' => 'Berkas fisik lampiran tidak ditemukan di server.'], 404);
        }

        $absolutePath = Storage::disk($attachment->disk)->path($attachment->file_path);
        $safeFilename = $this->attachmentService->sanitizeDownloadFilename($attachment->original_name);

        if ($asDownload && $attachment->knowledge_id && $attachment->attachment_type !== KmsAttachment::TYPE_STATEMENT_LETTER) {
            DB::table('kms_knowledge')
                ->where('knowledge_id', $attachment->knowledge_id)
                ->increment('downloads_count');
        }

        $disposition = $asDownload ? 'attachment' : 'inline';

        return response()->file($absolutePath, [
            'Content-Type' => $attachment->mime_type ?: 'application/pdf',
            'Content-Disposition' => "{$disposition}; filename=\"{$safeFilename}\"",
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    protected function resolveViewer(Request $request): ?Pengguna
    {
        $user = $request->user('sanctum');
        if ($user instanceof Pengguna && $user->status === 'aktif') {
            return $user;
        }

        $rawToken = trim((string) $request->query('token', ''));
        if ($rawToken === '') {
            return null;
        }

        $pat = PersonalAccessToken::findToken($rawToken);
        if (!$pat) {
            return null;
        }

        if ($pat->expires_at && $pat->expires_at->isPast()) {
            return null;
        }

        $tokenable = $pat->tokenable;
        if ($tokenable instanceof Pengguna && $tokenable->status === 'aktif') {
            return $tokenable;
        }

        return null;
    }
}
