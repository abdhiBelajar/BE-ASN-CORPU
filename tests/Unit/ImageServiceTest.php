<?php

namespace Tests\Unit;

use App\Services\ImageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImageServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    public function test_format_bytes()
    {
        $this->assertEquals('500 B', ImageService::formatBytes(500));
        $this->assertEquals('1 KB', ImageService::formatBytes(1024));
        $this->assertEquals('1.5 MB', ImageService::formatBytes(1572864));
    }

    public function test_is_supported_image_extension()
    {
        $this->assertTrue(ImageService::isSupportedImageExtension('jpg'));
        $this->assertTrue(ImageService::isSupportedImageExtension('JPEG'));
        $this->assertTrue(ImageService::isSupportedImageExtension('png'));
        $this->assertTrue(ImageService::isSupportedImageExtension('webp'));
        $this->assertFalse(ImageService::isSupportedImageExtension('pdf'));
        $this->assertFalse(ImageService::isSupportedImageExtension('docx'));
    }

    public function test_convert_jpeg_to_webp()
    {
        $tempDir = sys_get_temp_dir();
        $sourceJpg = $tempDir . DIRECTORY_SEPARATOR . 'test_' . uniqid() . '.jpg';
        $targetWebp = $tempDir . DIRECTORY_SEPARATOR . 'test_' . uniqid() . '.webp';

        // Buat canvas JPEG 400x300
        $img = imagecreatetruecolor(400, 300);
        $blue = imagecolorallocate($img, 30, 80, 180);
        imagefilledrectangle($img, 0, 0, 400, 300, $blue);
        imagejpeg($img, $sourceJpg, 90);
        imagedestroy($img);

        $this->assertFileExists($sourceJpg);

        $result = ImageService::convertFileToWebp($sourceJpg, $targetWebp, 80);

        $this->assertTrue($result);
        $this->assertFileExists($targetWebp);
        $this->assertGreaterThan(0, filesize($targetWebp));

        $info = getimagesize($targetWebp);
        $this->assertEquals(IMAGETYPE_WEBP, $info[2]);
        $this->assertEquals(400, $info[0]);
        $this->assertEquals(300, $info[1]);

        @unlink($sourceJpg);
        @unlink($targetWebp);
    }

    public function test_convert_png_with_transparency_preserves_alpha()
    {
        $tempDir = sys_get_temp_dir();
        $sourcePng = $tempDir . DIRECTORY_SEPARATOR . 'test_alpha_' . uniqid() . '.png';
        $targetWebp = $tempDir . DIRECTORY_SEPARATOR . 'test_alpha_' . uniqid() . '.webp';

        // Buat canvas PNG transparan dengan lingkaran merah di tengah
        $img = imagecreatetruecolor(200, 200);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
        imagefilledrectangle($img, 0, 0, 200, 200, $transparent);

        $red = imagecolorallocate($img, 255, 0, 0);
        imagefilledellipse($img, 100, 100, 100, 100, $red);
        imagepng($img, $sourcePng);
        imagedestroy($img);

        $result = ImageService::convertFileToWebp($sourcePng, $targetWebp, 80);
        $this->assertTrue($result);
        $this->assertFileExists($targetWebp);

        // Periksa bahwa piksel di pojok (0,0) tetap transparan pada berkas WebP hasil
        $webpImg = imagecreatefromwebp($targetWebp);
        $colorIndex = imagecolorat($webpImg, 5, 5);
        $colors = imagecolorsforindex($webpImg, $colorIndex);
        imagedestroy($webpImg);

        // Alpha channel pada GD berkisar 0 (opaque) sampai 127 (transparent)
        $this->assertGreaterThan(100, $colors['alpha'], 'Transparansi latar belakang harus dipertahankan.');

        @unlink($sourcePng);
        @unlink($targetWebp);
    }

    public function test_oversized_image_downscaling()
    {
        $tempDir = sys_get_temp_dir();
        $sourceJpg = $tempDir . DIRECTORY_SEPARATOR . 'test_large_' . uniqid() . '.jpg';
        $targetWebp = $tempDir . DIRECTORY_SEPARATOR . 'test_large_' . uniqid() . '.webp';

        // Buat gambar besar 2000x1000 (aspect ratio 2:1)
        $img = imagecreatetruecolor(2000, 1000);
        imagejpeg($img, $sourceJpg, 80);
        imagedestroy($img);

        // Batasi maksimal 1000x1000
        ImageService::convertFileToWebp($sourceJpg, $targetWebp, 80, 1000, 1000);

        $info = getimagesize($targetWebp);
        $this->assertEquals(1000, $info[0], 'Lebar harus di-scale proporsional ke 1000 px');
        $this->assertEquals(500, $info[1], 'Tinggi harus di-scale proporsional ke 500 px');

        @unlink($sourceJpg);
        @unlink($targetWebp);
    }

    public function test_store_and_convert_uploaded_file()
    {
        $fakeUpload = UploadedFile::fake()->image('cover_test.jpg', 600, 400);

        $storedPath = ImageService::storeAndConvertToWebp($fakeUpload, 'thumbnails/komunitas');

        $this->assertStringStartsWith('thumbnails/komunitas/', $storedPath);
        $this->assertStringEndsWith('.webp', $storedPath);
        $this->assertTrue(Storage::disk('public')->exists($storedPath));

        $fullPath = Storage::disk('public')->path($storedPath);
        $info = getimagesize($fullPath);
        $this->assertEquals(IMAGETYPE_WEBP, $info[2]);
    }

    public function test_convert_existing_file_to_webp()
    {
        $fakeUpload = UploadedFile::fake()->image('modul_old.png', 500, 300);
        $originalRelPath = $fakeUpload->storeAs('thumbnails/modul', 'modul_old.png', 'public');

        $this->assertTrue(Storage::disk('public')->exists($originalRelPath));

        $conversion = ImageService::convertExistingFileToWebp($originalRelPath, 'public', 80, 1600, 1600, true);

        $this->assertNotNull($conversion);
        $this->assertEquals('converted', $conversion['status']);
        $this->assertEquals('thumbnails/modul/modul_old.webp', $conversion['new_path']);

        // Pastikan berkas lama sudah terhapus dan berkas baru .webp telah ada
        $this->assertFalse(Storage::disk('public')->exists('thumbnails/modul/modul_old.png'));
        $this->assertTrue(Storage::disk('public')->exists('thumbnails/modul/modul_old.webp'));
    }

    public function test_artisan_command_execution()
    {
        $this->artisan('images:convert-webp', ['--dry-run' => true])
            ->assertSuccessful();

        $this->artisan('image:convert-webp')
            ->assertSuccessful();
    }
}
