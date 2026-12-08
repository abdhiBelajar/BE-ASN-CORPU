<?php

namespace Tests\Unit\Kms;

use App\Services\Kms\KmsSanitizerService;
use PHPUnit\Framework\TestCase;

class KmsSanitizerAndWorkflowUnitTest extends TestCase
{
    public function test_sanitizer_strips_xss_scripts_and_unsafe_links(): void
    {
        $sanitizer = new KmsSanitizerService();

        $dirty = '<p onclick="alert(1)">Materi <strong>Penting</strong></p>'
            . '<script>alert("xss")</script>'
            . '<iframe src="https://evil.example/frame"></iframe>'
            . '<a href="javascript:alert(2)">Link Berbahaya</a>'
            . '<a href="https://bulelengkab.go.id/dokumen">Link Resmi</a>';

        $clean = $sanitizer->sanitizeHtml($dirty);

        $this->assertNotNull($clean);
        $this->assertStringContainsString('<strong>Penting</strong>', $clean);
        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringNotContainsString('<iframe', $clean);
        $this->assertStringNotContainsString('onclick', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);
        $this->assertStringContainsString('href="https://bulelengkab.go.id/dokumen"', $clean);
        $this->assertStringContainsString('rel="noopener noreferrer"', $clean);
    }

    public function test_youtube_video_id_extractor_validates_allowed_hosts(): void
    {
        $sanitizer = new KmsSanitizerService();
        $hosts = ['youtube.com', 'www.youtube.com', 'youtu.be'];

        $this->assertSame('dQw4w9WgXcQ', $sanitizer->extractYoutubeVideoId('https://www.youtube.com/watch?v=dQw4w9WgXcQ', $hosts));
        $this->assertSame('dQw4w9WgXcQ', $sanitizer->extractYoutubeVideoId('https://youtu.be/dQw4w9WgXcQ?t=12', $hosts));
        $this->assertSame('dQw4w9WgXcQ', $sanitizer->extractYoutubeVideoId('https://youtube.com/shorts/dQw4w9WgXcQ', $hosts));
        $this->assertNull($sanitizer->extractYoutubeVideoId('https://vimeo.com/123456789', $hosts));
        $this->assertNull($sanitizer->extractYoutubeVideoId('javascript:alert(1)', $hosts));
    }

    public function test_external_url_validator_blocks_local_and_private_ips(): void
    {
        $sanitizer = new KmsSanitizerService();

        $this->assertTrue($sanitizer->isSafeExternalUrl('https://peraturan.bpk.go.id/Details/12345'));
        $this->assertFalse($sanitizer->isSafeExternalUrl('http://127.0.0.1:8000/secret'));
        $this->assertFalse($sanitizer->isSafeExternalUrl('http://192.168.1.10/admin'));
        $this->assertFalse($sanitizer->isSafeExternalUrl('http://localhost/internal'));
        $this->assertFalse($sanitizer->isSafeExternalUrl('data:text/html,<script>alert(1)</script>'));
    }
}
