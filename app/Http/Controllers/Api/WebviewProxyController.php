<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WebviewProxyController extends Controller
{
    /**
     * Proxy webview content to bypass X-Frame-Options and allow embedded viewing.
     */
    public function proxy(Request $request)
    {
        $targetUrl = trim($request->query('url', ''));

        if (empty($targetUrl) || !filter_var($targetUrl, FILTER_VALIDATE_URL)) {
            return response(
                '<div style="font-family:sans-serif;padding:30px;text-align:center;color:#64748b;">'
                . '<h3>Tautan Tidak Valid</h3><p>Alamat URL yang diberikan tidak valid atau kosong.</p>'
                . '</div>',
                400,
                ['Content-Type' => 'text/html; charset=utf-8']
            );
        }

        // Proteksi Keamanan Anti-SSRF (Server-Side Request Forgery)
        $parsed = parse_url($targetUrl);
        $scheme = strtolower($parsed['scheme'] ?? '');
        $host = strtolower($parsed['host'] ?? '');
        $port = isset($parsed['port']) ? (int) $parsed['port'] : null;

        // 1. Skema hanya boleh http atau https
        if (!in_array($scheme, ['http', 'https'], true)) {
            return response(
                '<div style="font-family:sans-serif;padding:30px;text-align:center;color:#e11d48;">'
                . '<h3>Akses Ditolak</h3><p>Protokol URL tidak didukung demi keamanan sistem.</p>'
                . '</div>',
                403,
                ['Content-Type' => 'text/html; charset=utf-8']
            );
        }

        // 2. Blokir alamat internal/loopback/hostnames
        if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0', 'host.docker.internal'], true)) {
            return response(
                '<div style="font-family:sans-serif;padding:30px;text-align:center;color:#e11d48;">'
                . '<h3>Akses Ditolak</h3><p>Akses ke host internal/loopback diblokir demi keamanan server (Anti-SSRF).</p>'
                . '</div>',
                403,
                ['Content-Type' => 'text/html; charset=utf-8']
            );
        }

        // 3. Resolusi DNS dan validasi rentang IP privat/reserved (RFC 1918, RFC 3927)
        $ip = @gethostbyname($host);
        if ($ip && filter_var($ip, FILTER_VALIDATE_IP)) {
            $isPublicIp = filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );

            if ($isPublicIp === false) {
                return response(
                    '<div style="font-family:sans-serif;padding:30px;text-align:center;color:#e11d48;">'
                    . '<h3>Akses Ditolak</h3><p>Akses ke alamat IP jaringan privat server diblokir demi keamanan (Anti-SSRF).</p>'
                    . '</div>',
                    403,
                    ['Content-Type' => 'text/html; charset=utf-8']
                );
            }
        }

        // 4. Batasi port non-standar (hanya izinkan port web standar)
        if ($port !== null && !in_array($port, [80, 443, 8080, 8443], true)) {
            return response(
                '<div style="font-family:sans-serif;padding:30px;text-align:center;color:#e11d48;">'
                . '<h3>Akses Ditolak</h3><p>Port jaringan yang diminta tidak diizinkan.</p>'
                . '</div>',
                403,
                ['Content-Type' => 'text/html; charset=utf-8']
            );
        }

        try {
            // Gunakan Cache agar navigasi, preview, dan refresh super cepat tanpa timeout berulang
            $cacheKey = 'webview_proxy_' . md5($targetUrl);
            $cached = \Illuminate\Support\Facades\Cache::get($cacheKey);

            if ($cached && is_array($cached) && !empty($cached['html'])) {
                $html = $cached['html'];
                $contentType = $cached['contentType'] ?? 'text/html';
            } else {
                $response = Http::withoutVerifying()
                    ->timeout(30)
                    ->connectTimeout(15)
                    ->withOptions([
                        'force_ip_resolve' => 'v4',
                    ])
                    ->withHeaders([
                        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
                        'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
                        'Accept-Language' => 'id-ID,id;q=0.9,en-US;q=0.8,en;q=0.7',
                    ])
                    ->get($targetUrl);

                $contentType = $response->header('Content-Type') ?: 'text/html';

                if (!$response->successful() && $response->status() >= 400 && $response->status() !== 403) {
                    return $this->renderFallbackView($targetUrl, 'Halaman web memberikan respon kode status ' . $response->status());
                }

                $html = $response->body();

                if (!empty($html)) {
                    \Illuminate\Support\Facades\Cache::put($cacheKey, [
                        'html' => $html,
                        'contentType' => $contentType,
                    ], 3600);
                }
            }

            // Tentukan base URL untuk elemen relatif
            $parsed = parse_url($targetUrl);
            $baseUrl = ($parsed['scheme'] ?? 'https') . '://' . ($parsed['host'] ?? '');
            if (!empty($parsed['port'])) {
                $baseUrl .= ':' . $parsed['port'];
            }
            $baseUrl .= '/';

            // 1. Tangani halaman SPA (seperti Quasar/Vue pada ACLC KPK) yang memiliki konten di dalam <noscript>
            if (stripos($html, '<noscript>') !== false) {
                // Konversi noscript menjadi div aktif agar konten artikel langsung dirender oleh browser
                $html = str_ireplace('<noscript>', '<div class="embedded-article-content">', $html);
                $html = str_ireplace('</noscript>', '</div>', $html);

                // Hilangkan container mounting SPA Quasar agar tidak terjadi re-mount atau blanking
                $html = preg_replace('/<div\b[^>]*id=[\'"]?q-app[\'"]?[^>]*><\/div>/i', '', $html);

                // Netralisir semua script bundle SPA (vendor, app, keycloak, recaptcha, gtm) baik yang memakai kutip maupun tanpa tanda kutip
                $html = preg_replace('/<script\b[^>]*src=[\'"]?[^\'">]*(vendor|app\.|recaptcha|gtag|analytics|googletagmanager)[^\'">]*[\'"]?[^>]*><\/script>/is', '<!-- SPA bundle neutralized -->', $html);

                // Netralisir inline script tracker secara aman tanpa menghapus tag HTML lain di antaranya
                $html = preg_replace_callback('/<script\b[^>]*>(.*?)<\/script>/is', function ($matches) {
                    $content = $matches[1];
                    if (preg_match('/(dataLayer|gtag|vueRecaptcha|redirectToHome|keycloak|login-status|initialData)/i', $content)) {
                        return '<!-- inline tracker neutralized -->';
                    }
                    return $matches[0];
                }, $html);
            }

            // Netralisir script keycloak & recaptcha umum jika ada di halaman mana pun
            $html = preg_replace('/<script\b[^>]*src=[\'"]?[^\'">]*(recaptcha|keycloak)[^\'">]*[\'"]?[^>]*><\/script>/is', '', $html);

            // 2. Sisipkan tag <base> agar seluruh aset CSS dan gambar tetap memuat dari domain aslinya
            $baseTag = '<base href="' . htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') . '" target="_blank">' . "\n";

            // 3. Tambahkan polyfill safety script & styling optimal untuk membaca materi/artikel
            $customHeadInjection = '<link rel="preconnect" href="https://fonts.googleapis.com">
            <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
            <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
            <script>
                // Polyfill agar script SPA tidak melempar SecurityError saat history diakses lintas origin
                window.vueRecaptchaApiLoaded = function(){};
                (function() {
                    try {
                        var noop = function(){};
                        history.replaceState = noop;
                        history.pushState = noop;
                    } catch(e) {}
                })();
            </script>
            <style>
                /* BKPSDM Webview Embedded Optimizer */
                html { 
                    scroll-behavior: smooth;
                    background-color: #f8fafc;
                }
                body { 
                    font-family: "Inter", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif !important;
                    background-color: #ffffff !important;
                    color: #1e293b !important;
                    margin: 0 !important;
                    padding: 0 !important;
                    overflow-x: hidden;
                }

                /* Sembunyikan popup modal, banner overlay, dialog peringatan yang menutupi materi */
                .q-dialog, 
                .q-dialog__inner, 
                .modal, 
                .q-banner, 
                [role="dialog"], 
                .q-notifications,
                .q-loading-bar,
                .q-tooltip {
                    display: none !important;
                    visibility: hidden !important;
                    opacity: 0 !important;
                    pointer-events: none !important;
                }

                /* Container materi dan artikel */
                .embedded-article-content, .q-page {
                    max-width: 860px !important;
                    margin: 0 auto !important;
                    padding: 24px 20px 48px !important;
                    display: block !important;
                    visibility: visible !important;
                    background: #ffffff !important;
                }

                /* Judul artikel & tipografi */
                .embedded-article-content .text-h4, 
                .embedded-article-content h1, 
                .embedded-article-content h2 {
                    font-family: "Inter", sans-serif !important;
                    font-size: 24px !important;
                    font-weight: 700 !important;
                    line-height: 1.4 !important;
                    color: #0f172a !important;
                    margin-top: 16px !important;
                    margin-bottom: 20px !important;
                }

                .embedded-article-content p, .q-page p {
                    font-family: "Inter", sans-serif !important;
                    font-size: 16px !important;
                    line-height: 1.85 !important;
                    color: #334155 !important;
                    margin-bottom: 1.25rem !important;
                }

                /* Gambar artikel */
                .q-img {
                    position: relative !important;
                    display: block !important;
                    max-width: 720px !important;
                    margin: 20px auto !important;
                    border-radius: 12px !important;
                    overflow: hidden !important;
                    box-shadow: 0 4px 18px rgba(0,0,0,0.08) !important;
                }
                .q-img__image {
                    position: absolute !important;
                    top: 0; left: 0; right: 0; bottom: 0;
                    width: 100% !important;
                    height: 100% !important;
                    background-size: cover !important;
                    background-position: center !important;
                }
                .embedded-article-content img {
                    max-width: 100% !important;
                    height: auto !important;
                    border-radius: 10px !important;
                    margin: 16px 0 !important;
                    box-shadow: 0 4px 12px rgba(0,0,0,0.06);
                }
            </style>';

            if (stripos($html, '<head>') !== false) {
                $html = preg_replace('/<head>/i', "<head>\n" . $baseTag . $customHeadInjection, $html, 1);
            } elseif (stripos($html, '<head ') !== false) {
                $html = preg_replace('/(<head[^>]*>)/i', "$1\n" . $baseTag . $customHeadInjection, $html, 1);
            } else {
                $html = $baseTag . $customHeadInjection . $html;
            }

            // Hapus frame-busting JavaScript jika ada
            $html = preg_replace('/top\.location\s*=\s*(self\.location|location)/i', '// top.location neutralized', $html);
            $html = preg_replace('/window\.top\.location\s*=/i', '// window.top.location neutralized', $html);

            return response($html, 200, [
                'Content-Type' => $contentType,
                'Cache-Control' => 'public, max-age=300',
            ])
            ->withoutHeader('X-Frame-Options')
            ->withoutHeader('Content-Security-Policy');

        } catch (\Throwable $e) {
            Log::warning('Webview proxy error: ' . $e->getMessage() . ' for URL: ' . $targetUrl);
            return $this->renderFallbackView($targetUrl, 'Gagal terhubung ke website eksternal (' . $e->getMessage() . ')');
        }
    }

    private function renderFallbackView($url, $reason)
    {
        $escapedUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $escapedReason = htmlspecialchars($reason, ENT_QUOTES, 'UTF-8');
        $parsed = parse_url($url);
        $domain = $parsed['host'] ?? $url;

        return response(
            '<!DOCTYPE html><html><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<style>'
            . 'body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;margin:0;padding:24px;background:#f8fafc;display:flex;align-items:center;justify-content:center;min-height:90vh;color:#334155;}'
            . '.card{background:#ffffff;border:1px solid #e2e8f0;border-radius:16px;max-width:540px;width:100%;padding:32px;text-align:center;box-shadow:0 10px 25px -5px rgba(0,0,0,0.05);}'
            . '.icon{width:56px;height:56px;border-radius:50%;background:#e0f2fe;color:#0284c7;display:inline-flex;align-items:center;justify-content:center;margin-bottom:16px;font-size:24px;}'
            . 'h2{margin:0 0 8px;font-size:18px;color:#0f172a;}'
            . 'p{margin:0 0 20px;font-size:13px;line-height:1.6;color:#64748b;}'
            . '.btn{display:inline-block;padding:12px 24px;background:#0f766e;color:#ffffff;text-decoration:none;border-radius:10px;font-weight:600;font-size:13px;box-shadow:0 2px 4px rgba(15,118,110,0.2);}'
            . '.btn:hover{background:#115e59;}'
            . '.domain{display:inline-block;margin-top:12px;font-size:11px;color:#94a3b8;}'
            . '</style></head><body>'
            . '<div class="card">'
            . '<div class="icon">🌐</div>'
            . '<h2>Materi Tautan Web Eksternal</h2>'
            . '<p>Konten dari portal <b>' . htmlspecialchars($domain, ENT_QUOTES, 'UTF-8') . '</b> menerapkan kebijakan keamanan proteksi ketat. Silakan buka halaman materi menggunakan tombol di bawah ini:</p>'
            . '<a href="' . $escapedUrl . '" target="_blank" rel="noopener noreferrer" class="btn">🚀 Buka Halaman Materi di Jendela Baru</a>'
            . '<div class="domain">' . $escapedUrl . '</div>'
            . '</div></body></html>',
            200,
            ['Content-Type' => 'text/html; charset=utf-8']
        )
        ->withoutHeader('X-Frame-Options')
        ->withoutHeader('Content-Security-Policy');
    }
}
