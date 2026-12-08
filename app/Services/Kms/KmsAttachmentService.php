<?php

namespace App\Services\Kms;

use App\Exceptions\KmsWorkflowException;
use App\Models\Kms\KmsAttachment;
use App\Models\Kms\KmsKnowledge;
use App\Models\Pengguna;
use App\Services\ImageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Layanan validasi dan penyimpanan berkas PDF privat serta thumbnail WebP KMS.
 */
class KmsAttachmentService
{
    public function __construct(
        protected KmsGuidelineService $guidelines,
    ) {}

    public function validateAndStorePdf(
        UploadedFile $file,
        KmsKnowledge $knowledge,
        Pengguna $uploader,
        bool $isPrimary = false
    ): KmsAttachment {
        $maxAttachments = (int) $this->guidelines->getSetting('max_attachments_per_knowledge', 5);
        $currentCount = $knowledge->attachments()
            ->where('revision_number', $knowledge->current_version)
            ->count();

        if ($currentCount >= $maxAttachments) {
            throw new KmsWorkflowException("Maksimal {$maxAttachments} lampiran per versi pengetahuan tercapai.", 422);
        }

        $maxSizeKb = (int) $this->guidelines->getSetting('pdf_max_size_kb', 10240);
        $fileSizeBytes = (int) $file->getSize();
        if ($fileSizeBytes <= 0 || $fileSizeBytes > ($maxSizeKb * 1024)) {
            $maxMb = round($maxSizeKb / 1024, 1);
            throw new KmsWorkflowException("Ukuran file PDF tidak boleh melebihi {$maxMb} MB ({$maxSizeKb} KB).", 422);
        }

        $extension = strtolower($file->getClientOriginalExtension());
        $allowedExtensions = $this->guidelines->getSetting('pdf_allowed_extensions', ['pdf']);
        if (!in_array($extension, $allowedExtensions, true)) {
            throw new KmsWorkflowException('Format lampiran yang diizinkan hanya PDF (.pdf).', 422);
        }

        $realPath = $file->getRealPath();
        if (!$realPath || !is_readable($realPath)) {
            throw new KmsWorkflowException('Berkas unggahan tidak dapat dibaca.', 422);
        }

        // Validasi magic bytes PDF untuk menolak file palsu yang hanya diubah ekstensinya.
        $handle = @fopen($realPath, 'rb');
        $header = $handle ? fread($handle, 5) : '';
        if ($handle) {
            fclose($handle);
        }
        if ($header !== '%PDF-') {
            throw new KmsWorkflowException('Berkas bukan dokumen PDF yang valid (header PDF tidak ditemukan).', 422);
        }

        $mimeType = strtolower((string) ($file->getMimeType() ?: $file->getClientMimeType()));
        if (!in_array($mimeType, ['application/pdf', 'application/x-pdf', 'application/acrobat'], true)) {
            throw new KmsWorkflowException('Tipe MIME berkas bukan PDF yang sah.', 422);
        }

        $checksum = hash_file('sha256', $realPath);
        $directory = 'kms/attachments/' . now()->format('Y/m');
        $storedName = Str::uuid() . '.pdf';
        $relativePath = $file->storeAs($directory, $storedName, 'private');

        if (!$relativePath) {
            throw new KmsWorkflowException('Gagal menyimpan berkas lampiran ke penyimpanan privat.', 500);
        }

        return KmsAttachment::create([
            'knowledge_id' => $knowledge->knowledge_id,
            'uploaded_by' => $uploader->pengguna_id,
            'disk' => 'private',
            'file_path' => $relativePath,
            'original_name' => $this->sanitizeDownloadFilename($file->getClientOriginalName()),
            'mime_type' => 'application/pdf',
            'file_extension' => 'pdf',
            'file_size_bytes' => $fileSizeBytes,
            'sha256_checksum' => $checksum,
            'revision_number' => $knowledge->current_version,
            'is_primary' => $isPrimary,
        ]);
    }

    public function storeThumbnail(UploadedFile $file): string
    {
        $maxKb = (int) $this->guidelines->getSetting('thumbnail_max_size_kb', 2048);
        if ((int) $file->getSize() > ($maxKb * 1024)) {
            throw new KmsWorkflowException("Ukuran thumbnail melebihi batas {$maxKb} KB.", 422);
        }

        return ImageService::storeAndConvertToWebp($file, 'kms_thumbnails');
    }

    public function deleteAttachment(KmsAttachment $attachment): void
    {
        if (Storage::disk($attachment->disk)->exists($attachment->file_path)) {
            Storage::disk($attachment->disk)->delete($attachment->file_path);
        }

        $attachment->delete();
    }

    public function sanitizeDownloadFilename(string $filename): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9._ -]/', '_', basename($filename));
        $clean = trim((string) $clean);

        return $clean !== '' ? Str::limit($clean, 200, '') : 'dokumen-kms.pdf';
    }
}
