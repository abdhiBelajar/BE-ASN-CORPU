<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ImageService
{
    public const DEFAULT_WEBP_QUALITY = 82;
    public const DEFAULT_MAX_WIDTH = 1600;
    public const DEFAULT_MAX_HEIGHT = 1600;

    /**
     * Simpan file gambar yang diunggah dan konversi langsung ke format WebP terkompresi.
     *
     * @param UploadedFile|string $file
     * @param string $folder Subdirektori penyimpanan di disk (contoh: 'thumbnails/komunitas')
     * @param int $quality Kualitas kompresi WebP (1-100)
     * @param int|null $maxWidth Resolusi lebar maksimal piksel
     * @param int|null $maxHeight Resolusi tinggi maksimal piksel
     * @param string $disk Nama storage disk Laravel
     * @return string Relatif path file WebP yang tersimpan
     */
    public static function storeAndConvertToWebp(
        UploadedFile|string $file,
        string $folder = 'thumbnails',
        int $quality = self::DEFAULT_WEBP_QUALITY,
        ?int $maxWidth = self::DEFAULT_MAX_WIDTH,
        ?int $maxHeight = self::DEFAULT_MAX_HEIGHT,
        string $disk = 'public'
    ): string {
        $folder = trim(str_replace('\\', '/', $folder), '/');

        try {
            $sourcePath = $file instanceof UploadedFile ? $file->getRealPath() : $file;

            if (!file_exists($sourcePath) || !is_readable($sourcePath)) {
                throw new RuntimeException("Berkas gambar tidak ditemukan atau tidak dapat dibaca: {$sourcePath}");
            }

            $filename = Str::random(40) . '.webp';
            $relativeDestination = $folder . '/' . $filename;
            $fullDestinationPath = Storage::disk($disk)->path($relativeDestination);

            $destinationDir = dirname($fullDestinationPath);
            if (!File::isDirectory($destinationDir)) {
                File::makeDirectory($destinationDir, 0755, true, true);
            }

            self::convertFileToWebp($sourcePath, $fullDestinationPath, $quality, $maxWidth, $maxHeight);

            return $relativeDestination;
        } catch (Throwable $e) {
            Log::error("Gagal mengonversi gambar ke WebP: {$e->getMessage()}. Melakukan fallback penyimpanan standar.");

            if ($file instanceof UploadedFile) {
                return $file->store($folder, $disk);
            }

            throw $e;
        }
    }

    /**
     * Konversi berkas gambar lokal ke target berkas WebP.
     *
     * @param string $sourcePath Path fisik berkas gambar asli
     * @param string $targetWebpPath Path fisik berkas WebP tujuan
     * @param int $quality Kualitas WebP (1-100)
     * @param int|null $maxWidth
     * @param int|null $maxHeight
     * @return bool
     */
    public static function convertFileToWebp(
        string $sourcePath,
        string $targetWebpPath,
        int $quality = self::DEFAULT_WEBP_QUALITY,
        ?int $maxWidth = self::DEFAULT_MAX_WIDTH,
        ?int $maxHeight = self::DEFAULT_MAX_HEIGHT
    ): bool {
        if (!extension_loaded('gd') || !function_exists('imagewebp')) {
            throw new RuntimeException('Ekstensi PHP GD dengan dukungan WebP diperlukan untuk mengompresi gambar.');
        }

        $imageInfo = @getimagesize($sourcePath);
        if ($imageInfo === false) {
            throw new RuntimeException("Berkas bukan format gambar yang valid: {$sourcePath}");
        }

        [$origWidth, $origHeight, $imageType] = $imageInfo;

        $sourceImage = match ($imageType) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($sourcePath),
            IMAGETYPE_PNG => @imagecreatefrompng($sourcePath),
            IMAGETYPE_WEBP => @imagecreatefromwebp($sourcePath),
            IMAGETYPE_GIF => @imagecreatefromgif($sourcePath),
            IMAGETYPE_BMP => @imagecreatefrombmp($sourcePath),
            default => null,
        };

        if (!$sourceImage) {
            throw new RuntimeException("Tipe gambar ({$imageType}) tidak didukung atau berkas rusak: {$sourcePath}");
        }

        if ($imageType === IMAGETYPE_JPEG) {
            $sourceImage = self::correctExifOrientation($sourceImage, $sourcePath, $origWidth, $origHeight);
        }

        [$targetWidth, $targetHeight] = self::calculateTargetDimensions($origWidth, $origHeight, $maxWidth, $maxHeight);

        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        if (!$canvas) {
            imagedestroy($sourceImage);
            throw new RuntimeException("Gagal mengalokasikan memori canvas gambar {$targetWidth}x{$targetHeight}.");
        }

        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 255, 255, 255, 127);
        imagefilledrectangle($canvas, 0, 0, $targetWidth, $targetHeight, $transparent);

        imagecopyresampled(
            $canvas,
            $sourceImage,
            0, 0, 0, 0,
            $targetWidth, $targetHeight,
            $origWidth, $origHeight
        );

        $tempDestination = $targetWebpPath . '.tmp.' . Str::random(8);
        $saved = @imagewebp($canvas, $tempDestination, max(1, min(100, $quality)));

        imagedestroy($canvas);
        if ($sourceImage !== $canvas) {
            imagedestroy($sourceImage);
        }

        if (!$saved || !file_exists($tempDestination) || filesize($tempDestination) === 0) {
            if (file_exists($tempDestination)) {
                @unlink($tempDestination);
            }
            throw new RuntimeException("Gagal menulis berkas WebP ke tujuan: {$targetWebpPath}");
        }

        if (file_exists($targetWebpPath)) {
            @unlink($targetWebpPath);
        }

        if (!@rename($tempDestination, $targetWebpPath)) {
            @copy($tempDestination, $targetWebpPath);
            @unlink($tempDestination);
        }

        @chmod($targetWebpPath, 0644);

        return true;
    }

    /**
     * Konversi berkas gambar yang sudah ada pada disk storage ke WebP.
     *
     * @param string $relativeDiskPath Path relatif di dalam disk (contoh: 'thumbnails/modul/abc.png')
     * @param string $disk
     * @param int $quality
     * @param int|null $maxWidth
     * @param int|null $maxHeight
     * @param bool $deleteSource Hapus berkas asli jika konversi sukses
     * @param bool $force Paksa kompresi jika sudah berformat .webp
     * @return array|null
     */
    public static function convertExistingFileToWebp(
        string $relativeDiskPath,
        string $disk = 'public',
        int $quality = self::DEFAULT_WEBP_QUALITY,
        ?int $maxWidth = self::DEFAULT_MAX_WIDTH,
        ?int $maxHeight = self::DEFAULT_MAX_HEIGHT,
        bool $deleteSource = true,
        bool $force = false
    ): ?array {
        $cleanRelPath = ltrim(str_replace(['/storage/', 'storage/', 'public/'], '', str_replace('\\', '/', $relativeDiskPath)), '/');

        if (!Storage::disk($disk)->exists($cleanRelPath)) {
            return null;
        }

        $fullSourcePath = Storage::disk($disk)->path($cleanRelPath);
        if (!is_file($fullSourcePath)) {
            return null;
        }

        $pathInfo = pathinfo($cleanRelPath);
        $extension = strtolower($pathInfo['extension'] ?? '');

        if (!self::isSupportedImageExtension($extension)) {
            return null;
        }

        $oldSize = filesize($fullSourcePath);

        if ($extension === 'webp' && !$force) {
            return [
                'status'        => 'already_webp',
                'old_path'      => $cleanRelPath,
                'new_path'      => $cleanRelPath,
                'old_size'      => $oldSize,
                'new_size'      => $oldSize,
                'saved_bytes'   => 0,
                'saved_percent' => 0.0,
            ];
        }

        $dirPrefix = (!empty($pathInfo['dirname']) && $pathInfo['dirname'] !== '.') ? $pathInfo['dirname'] . '/' : '';
        $newRelPath = $dirPrefix . $pathInfo['filename'] . '.webp';
        $fullTargetPath = Storage::disk($disk)->path($newRelPath);

        self::convertFileToWebp($fullSourcePath, $fullTargetPath, $quality, $maxWidth, $maxHeight);

        $newSize = filesize($fullTargetPath);
        $savedBytes = max(0, $oldSize - $newSize);
        $savedPercent = $oldSize > 0 ? round(($savedBytes / $oldSize) * 100, 2) : 0.0;

        if ($deleteSource && $fullSourcePath !== $fullTargetPath && file_exists($fullSourcePath)) {
            @unlink($fullSourcePath);
        }

        return [
            'status'        => 'converted',
            'old_path'      => $cleanRelPath,
            'new_path'      => $newRelPath,
            'old_size'      => $oldSize,
            'new_size'      => $newSize,
            'saved_bytes'   => $savedBytes,
            'saved_percent' => $savedPercent,
        ];
    }

    /**
     * Perbaiki orientasi rotasi gambar JPEG berdasarkan metadata EXIF.
     */
    protected static function correctExifOrientation($image, string $sourcePath, int &$width, int &$height)
    {
        if (!function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data($sourcePath);
        if (empty($exif['Orientation'])) {
            return $image;
        }

        $orientation = (int) $exif['Orientation'];
        $rotated = match ($orientation) {
            3 => @imagerotate($image, 180, 0),
            6 => @imagerotate($image, -90, 0),
            8 => @imagerotate($image, 90, 0),
            default => $image,
        };

        if ($rotated && $rotated !== $image) {
            imagedestroy($image);
            if (in_array($orientation, [6, 8], true)) {
                $temp = $width;
                $width = $height;
                $height = $temp;
            }
            return $rotated;
        }

        return $image;
    }

    /**
     * Hitung dimensi gambar terukur proporsional sesuai batas maksimum.
     */
    protected static function calculateTargetDimensions(int $origWidth, int $origHeight, ?int $maxWidth, ?int $maxHeight): array
    {
        if (!$maxWidth || !$maxHeight || ($origWidth <= $maxWidth && $origHeight <= $maxHeight)) {
            return [$origWidth, $origHeight];
        }

        $ratio = min($maxWidth / $origWidth, $maxHeight / $origHeight);
        $targetWidth = max(1, (int) round($origWidth * $ratio));
        $targetHeight = max(1, (int) round($origHeight * $ratio));

        return [$targetWidth, $targetHeight];
    }

    /**
     * Cek apakah ekstensi berkas didukung untuk pemrosesan gambar.
     */
    public static function isSupportedImageExtension(string $extension): bool
    {
        return in_array(strtolower($extension), ['jpg', 'jpeg', 'png', 'webp', 'bmp', 'gif'], true);
    }

    /**
     * Format byte ukuran berkas ke teks satuan yang ramah dibaca.
     */
    public static function formatBytes(int $bytes, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= (1 << (10 * $pow));

        return round($bytes, $precision) . ' ' . $units[$pow];
    }
}
