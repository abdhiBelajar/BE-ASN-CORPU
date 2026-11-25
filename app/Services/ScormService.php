<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ScormService
{
    /**
     * Ekstrak paket SCORM ZIP dan temukan entry point URL-nya.
     *
     * @param UploadedFile $zipFile
     * @return array ['url' => string, 'folder_name' => string]
     * @throws \Exception
     */
    public function extractAndGetEntryUrl(UploadedFile $zipFile): array
    {
        $folderName = 'scorm_' . date('Ymd_His') . '_' . Str::random(8);
        $relativeFolder = 'scorm/' . $folderName;
        $destPath = Storage::disk('private')->path($relativeFolder);

        if (!File::isDirectory($destPath)) {
            File::makeDirectory($destPath, 0755, true);
        }

        $tempZipPath = $zipFile->getRealPath();

        // 1. Ekstraksi arsip ZIP (Native ZipArchive atau Fallback OS)
        $extracted = false;
        if (class_exists('ZipArchive')) {
            $zip = new \ZipArchive();
            if ($zip->open($tempZipPath) === true) {
                // Zip Slip Protection: validasi nama file di dalam arsip
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $entryName = $zip->getNameIndex($i);
                    // Cegah path traversal
                    if (str_contains($entryName, '../') || str_contains($entryName, '..\\')) {
                        $zip->close();
                        $this->cleanupFolder($folderName);
                        throw new \Exception('Arsip ZIP tidak valid: terdeteksi path traversal.');
                    }
                }
                $zip->extractTo($destPath);
                $zip->close();
                $extracted = true;
            }
        }

        // Fallback jika ZipArchive tidak tersedia atau gagal
        if (!$extracted) {
            $escapedZip = escapeshellarg($tempZipPath);
            $escapedDest = escapeshellarg($destPath);
            // Coba tar terlebih dahulu (bawaan Windows 10/11 & Linux)
            @exec("tar -xf $escapedZip -C $escapedDest", $outputTar, $codeTar);
            if ($codeTar === 0) {
                $extracted = true;
            } else {
                // Fallback ke PowerShell Expand-Archive
                $psCmd = "powershell -NoProfile -Command \"Expand-Archive -LiteralPath $escapedZip -DestinationPath $escapedDest -Force\"";
                @exec($psCmd, $outputPs, $codePs);
                if ($codePs === 0) {
                    $extracted = true;
                }
            }
        }

        if (!$extracted) {
            $this->cleanupFolder($folderName);
            throw new \Exception('Gagal mengekstrak berkas ZIP SCORM.');
        }

        // 2. Keamanan: Hapus file skrip server berbahaya (.php, .phtml, .sh, .exe)
        $this->sanitizeExtractedFiles($destPath);

        // 2b. Patch h5p-adaptor.js jika paket SCORM berasal dari ekspor H5P/Lumi
        $this->patchH5pAdaptor($destPath);

        // 3. Temukan entry point utama (imsmanifest.xml atau HTML launcher)
        $entryRelPath = $this->findLaunchFile($destPath);

        if (!$entryRelPath) {
            $this->cleanupFolder($folderName);
            throw new \Exception('Berkas SCORM tidak valid: Tidak ditemukan file peluncur (imsmanifest.xml atau index.html).');
        }

        $mediaUrl = '/api/media/' . $relativeFolder . '/' . ltrim($entryRelPath, '/\\');

        return [
            'url' => str_replace('\\', '/', $mediaUrl),
            'folder_name' => $folderName,
        ];
    }

    /**
     * Cari file entry point SCORM
     */
    protected function findLaunchFile(string $dir): ?string
    {
        // 1. Cek imsmanifest.xml di root atau di subfolder level-1
        $manifestPath = $dir . DIRECTORY_SEPARATOR . 'imsmanifest.xml';
        $subPrefix = '';

        if (!File::exists($manifestPath)) {
            // Jika zip memiliki 1 folder pembungkus di dalamnya
            $subdirs = File::directories($dir);
            if (count($subdirs) === 1) {
                $candidate = $subdirs[0] . DIRECTORY_SEPARATOR . 'imsmanifest.xml';
                if (File::exists($candidate)) {
                    $manifestPath = $candidate;
                    $subPrefix = basename($subdirs[0]) . '/';
                }
            }
        }

        if (File::exists($manifestPath)) {
            $href = $this->parseManifestHref($manifestPath);
            if ($href) {
                return $subPrefix . $href;
            }
        }

        // 2. Fallback: Cari file HTML peluncur umum
        $commonLaunchers = [
            'index.html',
            'index_lms.html',
            'story.html',
            'story_html5.html',
            'launcher.html',
            'index.htm'
        ];

        // Cek di root
        foreach ($commonLaunchers as $launcher) {
            if (File::exists($dir . DIRECTORY_SEPARATOR . $launcher)) {
                return $launcher;
            }
        }

        // Cek di subfolder jika ada
        if (!empty($subdirs)) {
            foreach ($subdirs as $sdir) {
                $base = basename($sdir);
                foreach ($commonLaunchers as $launcher) {
                    if (File::exists($sdir . DIRECTORY_SEPARATOR . $launcher)) {
                        return $base . '/' . $launcher;
                    }
                }
            }
        }

        // Fallback rekursif: cari file .html pertama yang ditemukan
        $allHtmlFiles = File::glob($dir . '/*.html');
        if (!empty($allHtmlFiles)) {
            return basename($allHtmlFiles[0]);
        }

        return null;
    }

    /**
     * Baca tag <resource ... href="..."> dari imsmanifest.xml
     */
    protected function parseManifestHref(string $manifestFile): ?string
    {
        try {
            $xmlContent = file_get_contents($manifestFile);
            if (!$xmlContent) return null;

            // Hapus namespace agar parsing XML sederhana dan tidak rentan error XML schema
            $xmlContent = preg_replace('/xmlns[^=]*="[^"]*"/i', '', $xmlContent);
            $xml = @simplexml_load_string($xmlContent);
            if ($xml === false) return null;

            // Cari resource dengan tipe scorm
            if (isset($xml->resources) && isset($xml->resources->resource)) {
                foreach ($xml->resources->resource as $res) {
                    $href = (string)$res['href'];
                    if (!empty($href)) {
                        return str_replace('\\', '/', $href);
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Gagal parse imsmanifest.xml SCORM: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * Hapus file berbahaya dari hasil ekstraksi
     */
    protected function sanitizeExtractedFiles(string $dir): void
    {
        try {
            $files = File::allFiles($dir);
            $forbiddenExtensions = ['php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'phps', 'cgi', 'pl', 'exe', 'bat', 'cmd', 'sh'];
            foreach ($files as $file) {
                $ext = strtolower($file->getExtension());
                if (in_array($ext, $forbiddenExtensions)) {
                    @File::delete($file->getPathname());
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Gagal sanitasi SCORM: ' . $e->getMessage());
        }
    }

    /**
     * Patch h5p-adaptor.js jika ditemukan di paket SCORM yang diekstrak
     * agar event xAPI 'answered' di tengah video tidak dianggap sebagai selesai (completed).
     */
    public function patchH5pAdaptor(string $dir): void
    {
        try {
            $allFiles = File::allFiles($dir);
            foreach ($allFiles as $file) {
                if (strtolower($file->getFilename()) !== 'h5p-adaptor.js') {
                    continue;
                }

                $filePath = $file->getPathname();
                $content = File::get($filePath);

                // Lewati jika sudah di-patch sebelumnya
                if (str_contains($content, "verb.indexOf('completed')") || str_contains($content, 'verb.indexOf("completed")')) {
                    continue;
                }

                if (str_contains($content, 'event.data.statement.result')) {
                    $replacement = "var verb = event.data && event.data.statement && event.data.statement.verb && event.data.statement.verb.id;\n" .
                        "  var isSubContent = Boolean(event.data && event.data.statement && ((event.data.statement.object && event.data.statement.object.definition && event.data.statement.object.definition.extensions && event.data.statement.object.definition.extensions['http://h5p.org/x-api/h5p-subContentId']) || (event.data.statement.context && event.data.statement.context.contextActivities && event.data.statement.context.contextActivities.parent)));\n" .
                        "  var inst = (window.H5P && Array.isArray(window.H5P.instances)) ? window.H5P.instances[0] : null;\n" .
                        "  var vidEl = document.querySelector('video');\n" .
                        "  var hasVideo = Boolean((inst && inst.video) || vidEl);\n" .
                        "  var videoAtEnd = false;\n" .
                        "  if (hasVideo) {\n" .
                        "    var dur = (inst && typeof inst.getDuration === 'function' ? Number(inst.getDuration()) : 0) || (inst && inst.video && typeof inst.video.getDuration === 'function' ? Number(inst.video.getDuration()) : 0) || (vidEl && vidEl.duration > 0 ? Number(vidEl.duration) : 0);\n" .
                        "    var cur = (inst && inst.video && typeof inst.video.getCurrentTime === 'function' ? Number(inst.video.getCurrentTime()) : 0) || (vidEl ? Number(vidEl.currentTime) : 0);\n" .
                        "    videoAtEnd = dur > 0 && (cur >= dur - 1.5 || Boolean(vidEl && vidEl.ended));\n" .
                        "  }\n" .
                        "  if (videoAtEnd && !isSubContent && verb && (verb.indexOf('completed') !== -1 || verb.indexOf('passed') !== -1)) {\n" .
                        "    if (event.data.statement.result) {\n" .
                        "      onCompleted(event.data.statement.result);\n" .
                        "    } else {\n" .
                        "      scorm.status(\"set\", \"completed\");\n" .
                        "    }\n" .
                        "  }";

                    $patched = preg_replace(
                        '/if\s*\(\s*event\.data\.statement\.result\s*\)\s*\{\s*onCompleted\s*\(\s*event\.data\.statement\.result\s*\)\s*;?\s*\}/s',
                        $replacement,
                        $content
                    );

                    if ($patched && $patched !== $content) {
                        File::put($filePath, $patched);
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Gagal mem-patch h5p-adaptor.js pada SCORM: ' . $e->getMessage());
        }
    }

    /**
     * Hapus folder SCORM dari private/public storage jika tautannya bertipe lokal
     */
    public function deleteScormByUrl(?string $url): void
    {
        if (!$url) {
            return;
        }

        try {
            // Contoh URL: /storage/scorm/scorm_xxx/... atau /api/media/scorm/scorm_xxx/...
            if (preg_match('#(?:/storage/scorm/|/api/media/scorm/|scorm/)([^/?#]+)#', $url, $matches)) {
                $folder = $matches[1];
                $this->cleanupFolder($folder);
            }
        } catch (\Throwable $e) {
            Log::warning('Gagal menghapus folder SCORM: ' . $e->getMessage());
        }
    }

    public function cleanupFolder(string $folderName): void
    {
        $dir = 'scorm/' . $folderName;
        if (Storage::disk('private')->exists($dir)) {
            Storage::disk('private')->deleteDirectory($dir);
        }
        if (Storage::disk('public')->exists($dir)) {
            Storage::disk('public')->deleteDirectory($dir);
        }
    }
}
