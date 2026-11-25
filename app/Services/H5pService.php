<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class H5pService
{
    /**
     * Ekstrak paket H5P (.h5p) dan hasilkan entry URL player-nya.
     *
     * @param UploadedFile $h5pFile
     * @return array ['url' => string, 'folder_name' => string]
     * @throws \Exception
     */
    public function extractAndGetEntryUrl(UploadedFile $h5pFile): array
    {
        $folderName = 'h5p_' . date('Ymd_His') . '_' . Str::random(8);
        $relativeFolder = 'h5p/' . $folderName;
        $destPath = Storage::disk('private')->path($relativeFolder);

        if (!File::isDirectory($destPath)) {
            File::makeDirectory($destPath, 0755, true);
        }

        $tempZipPath = $h5pFile->getRealPath();

        // 1. Ekstraksi arsip H5P (arsip H5P adalah arsip ZIP)
        $extracted = false;
        if (class_exists('ZipArchive')) {
            $zip = new \ZipArchive();
            if ($zip->open($tempZipPath) === true) {
                // Zip Slip Protection
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $entryName = $zip->getNameIndex($i);
                    if (str_contains($entryName, '../') || str_contains($entryName, '..\\')) {
                        $zip->close();
                        $this->cleanupFolder($folderName);
                        throw new \Exception('Berkas H5P tidak valid: terdeteksi path traversal.');
                    }
                }
                $zip->extractTo($destPath);
                $zip->close();
                $extracted = true;
            }
        }

        // Fallback jika ZipArchive gagal atau tidak tersedia
        if (!$extracted) {
            $escapedZip = escapeshellarg($tempZipPath);
            $escapedDest = escapeshellarg($destPath);
            @exec("tar -xf $escapedZip -C $escapedDest", $outputTar, $codeTar);
            if ($codeTar === 0) {
                $extracted = true;
            } else {
                $psCmd = "powershell -NoProfile -Command \"Expand-Archive -LiteralPath $escapedZip -DestinationPath $escapedDest -Force\"";
                @exec($psCmd, $outputPs, $codePs);
                if ($codePs === 0) {
                    $extracted = true;
                }
            }
        }

        if (!$extracted) {
            $this->cleanupFolder($folderName);
            throw new \Exception('Gagal mengekstrak berkas arsip H5P.');
        }

        // 2. Sanitasi file berbahaya
        $this->sanitizeExtractedFiles($destPath);

        // 3. Validasi apakah ada file h5p.json
        if (!File::exists($destPath . '/h5p.json')) {
            // Cek apakah diekstrak ke dalam subfolder
            $subDirs = File::directories($destPath);
            $foundInSub = false;
            foreach ($subDirs as $sub) {
                if (File::exists($sub . '/h5p.json')) {
                    // Pindahkan seluruh isi subfolder ke root destinasi
                    $files = File::allFiles($sub);
                    foreach ($files as $f) {
                        $rel = Str::after($f->getPathname(), $sub . DIRECTORY_SEPARATOR);
                        $target = $destPath . DIRECTORY_SEPARATOR . $rel;
                        File::ensureDirectoryExists(dirname($target));
                        File::move($f->getPathname(), $target);
                    }
                    $foundInSub = true;
                    break;
                }
            }

            if (!$foundInSub && !File::exists($destPath . '/h5p.json')) {
                $this->cleanupFolder($folderName);
                throw new \Exception('Berkas H5P tidak valid: Berkas metadata h5p.json tidak ditemukan di dalam arsip.');
            }
        }

        // 4. Generate file index.html yang memuat player H5P Standalone
        $indexHtmlContent = $this->generatePlayerHtml();
        File::put($destPath . '/index.html', $indexHtmlContent);

        $mediaUrl = '/api/media/' . $relativeFolder . '/index.html';

        return [
            'url' => str_replace('\\', '/', $mediaUrl),
            'folder_name' => $folderName,
        ];
    }

    /**
     * Hasilkan dokumen HTML untuk memutar H5P
     */
    protected function generatePlayerHtml(): string
    {
        return <<<'HTML'
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>H5P Player</title>
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/h5p-standalone@3.7.0/dist/styles/h5p.css">
  <style>
    html, body {
      margin: 0;
      padding: 0;
      width: 100%;
      height: 100%;
      background: #0f172a;
      overflow: auto;
      font-family: system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
    }
    #h5p-container {
      width: 100%;
      min-height: 100%;
      box-sizing: border-box;
      padding: 0;
      position: relative;
    }
    #loading-spinner {
      position: absolute;
      top: 50%;
      left: 50%;
      transform: translate(-50%, -50%);
      color: #94a3b8;
      text-align: center;
      padding: 20px;
      font-size: 14px;
      z-index: 10;
      transition: opacity 0.25s ease;
      pointer-events: none;
    }
  </style>
</head>
<body>
  <div id="h5p-container">
    <div id="loading-spinner">Memuat materi interaktif H5P...</div>
  </div>
  <script src="https://cdn.jsdelivr.net/npm/h5p-standalone@3.7.0/dist/main.bundle.js"></script>
  <script>
    document.addEventListener('DOMContentLoaded', function () {
      var el = document.getElementById('h5p-container');
      var loadingEl = document.getElementById('loading-spinner');

      function hideLoading() {
        if (loadingEl) {
          loadingEl.style.opacity = '0';
          setTimeout(function () {
            if (loadingEl && loadingEl.parentNode) {
              loadingEl.parentNode.removeChild(loadingEl);
            }
          }, 250);
        }
      }

      // Deteksi elemen H5P muncul di container
      if (window.MutationObserver) {
        var observer = new MutationObserver(function () {
          if (el.querySelector('iframe') || el.querySelector('.h5p-content') || el.querySelector('.h5p-iframe-wrapper')) {
            hideLoading();
            observer.disconnect();
          }
        });
        observer.observe(el, { childList: true, subtree: true });
      }

      var H5PClass = (window.H5PStandalone && window.H5PStandalone.H5P) || window.H5P;

      if (!H5PClass) {
        if (loadingEl) {
          loadingEl.innerHTML = '<span style="color:#f87171;">Gagal menginisialisasi H5P Player. Silakan muat ulang halaman.</span>';
        }
        return;
      }

      var currentDir = window.location.pathname.substring(0, window.location.pathname.lastIndexOf('/'));
      var options = {
        h5pJsonPath: currentDir,
        librariesPath: currentDir,
        contentJsonPath: currentDir + '/content',
        frameJs: 'https://cdn.jsdelivr.net/npm/h5p-standalone@3.7.0/dist/frame.bundle.js',
        frameCss: 'https://cdn.jsdelivr.net/npm/h5p-standalone@3.7.0/dist/styles/h5p.css'
      };

      function pauseAllH5pMedia() {
        try {
          document.querySelectorAll('video, audio').forEach(function (m) { m.pause(); });
          document.querySelectorAll('iframe').forEach(function (ifr) {
            try {
              if (ifr.contentDocument) {
                ifr.contentDocument.querySelectorAll('video, audio').forEach(function (m) { m.pause(); });
              }
              if (ifr.contentWindow && ifr.contentWindow.H5P && Array.isArray(ifr.contentWindow.H5P.instances)) {
                ifr.contentWindow.H5P.instances.forEach(function (inst) {
                  if (inst && inst.video && typeof inst.video.pause === 'function') inst.video.pause();
                  if (inst && typeof inst.pause === 'function') inst.pause();
                });
              }
            } catch (e) {}
          });
          if (window.H5P && Array.isArray(window.H5P.instances)) {
            window.H5P.instances.forEach(function (inst) {
              if (inst && inst.video && typeof inst.video.pause === 'function') inst.video.pause();
              if (inst && typeof inst.pause === 'function') inst.pause();
            });
          }
        } catch (e) {}
      }

      window.addEventListener('message', function (ev) {
        if (ev.data && (ev.data.action === 'pause' || ev.data === 'pause')) {
          pauseAllH5pMedia();
        }
      });

      document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
          pauseAllH5pMedia();
        }
      });

      var h5pCompletionSent = false;
      function notifyParentCompleted() {
        if (h5pCompletionSent) return;
        h5pCompletionSent = true;
        window.parent.postMessage({ event: 'h5p-completed', type: 'h5p-completed' }, '*');
      }

      function canCompleteInstance(inst) {
        if (!inst) return true;
        try {
          if (typeof inst.hasUncompletedRequiredInteractions === 'function' && inst.hasUncompletedRequiredInteractions()) {
            return false;
          }
          if (Array.isArray(inst.interactions)) {
            for (var i = 0; i < inst.interactions.length; i++) {
              var inter = inst.interactions[i];
              if (inter && typeof inter.getRequiresCompletion === 'function' && inter.getRequiresCompletion()) {
                if (typeof inter.hasFullScore === 'function' && !inter.hasFullScore()) {
                  return false;
                }
              }
            }
          }
        } catch (e) {}
        return true;
      }

      function isVideoPlaybackAtEnd(rootWin, rootDoc) {
        if (!rootWin || !rootDoc) return false;
        try {
          var inst = rootWin.H5P && Array.isArray(rootWin.H5P.instances) ? rootWin.H5P.instances[0] : null;
          var vidEl = rootDoc.querySelector('video');
          var hasH5pVideo = Boolean(inst && inst.video);

          if (!hasH5pVideo && !vidEl) {
            return false;
          }

          var duration = 0;
          var currentTime = 0;

          if (inst && typeof inst.getDuration === 'function') {
            duration = Number(inst.getDuration()) || 0;
          }
          if (!duration && inst && inst.video && typeof inst.video.getDuration === 'function') {
            duration = Number(inst.video.getDuration()) || 0;
          }
          if (!duration && vidEl && vidEl.duration > 0 && isFinite(vidEl.duration)) {
            duration = Number(vidEl.duration) || 0;
          }

          if (inst && inst.video && typeof inst.video.getCurrentTime === 'function') {
            currentTime = Number(inst.video.getCurrentTime()) || 0;
          }
          if (vidEl && vidEl.currentTime > currentTime) {
            currentTime = Number(vidEl.currentTime) || 0;
          }

          if (duration <= 0) {
            return false;
          }

          if (vidEl && vidEl.ended && currentTime >= duration - 2) {
            return true;
          }

          return currentTime >= duration - 1.5;
        } catch (e) {
          return false;
        }
      }

      function canCompleteAllContexts() {
        var contexts = [{ win: window, doc: document }];
        document.querySelectorAll('iframe').forEach(function (ifr) {
          try {
            var cw = ifr.contentWindow;
            var cd = ifr.contentDocument || (cw && cw.document);
            if (cw && cd) {
              contexts.push({ win: cw, doc: cd });
            }
          } catch (e) {}
        });

        var foundH5pOrVideo = false;
        for (var i = 0; i < contexts.length; i++) {
          var ctx = contexts[i];
          var instances = (ctx.win.H5P && Array.isArray(ctx.win.H5P.instances)) ? ctx.win.H5P.instances : [];
          var hasVid = Boolean(ctx.doc.querySelector('video'));
          if (instances.length > 0 || hasVid) {
            foundH5pOrVideo = true;
            if (!isVideoPlaybackAtEnd(ctx.win, ctx.doc)) {
              return false;
            }
            for (var j = 0; j < instances.length; j++) {
              if (!canCompleteInstance(instances[j])) {
                return false;
              }
            }
          }
        }
        return foundH5pOrVideo;
      }

      function attachVideoEndListeners(rootWin, rootDoc) {
        if (!rootWin || !rootDoc) return;
        try {
          if (rootWin.H5P && Array.isArray(rootWin.H5P.instances)) {
            rootWin.H5P.instances.forEach(function (inst) {
              if (!inst || inst.__completionHooked) return;
              inst.__completionHooked = true;
              if (inst.video && typeof inst.video.on === 'function') {
                inst.video.on('stateChange', function (ev) {
                  if (ev && typeof ev.data === 'number' && ev.data === 0) {
                    if (isVideoPlaybackAtEnd(rootWin, rootDoc) && canCompleteInstance(inst)) {
                      notifyParentCompleted();
                    }
                  }
                });
              }
            });
          }

          rootDoc.querySelectorAll('video').forEach(function (vid) {
            if (vid.__completionHooked) return;
            vid.__completionHooked = true;
            vid.addEventListener('ended', function () {
              var inst = rootWin.H5P && Array.isArray(rootWin.H5P.instances) ? rootWin.H5P.instances[0] : null;
              if (isVideoPlaybackAtEnd(rootWin, rootDoc) && canCompleteInstance(inst)) {
                notifyParentCompleted();
              }
            });
            vid.addEventListener('timeupdate', function () {
              if (vid.duration > 0 && vid.currentTime >= vid.duration - 0.5) {
                var inst = rootWin.H5P && Array.isArray(rootWin.H5P.instances) ? rootWin.H5P.instances[0] : null;
                if (isVideoPlaybackAtEnd(rootWin, rootDoc) && canCompleteInstance(inst)) {
                  notifyParentCompleted();
                }
              }
            });
          });
        } catch (e) {}
      }

      function handleXApiEvent(event) {
        if (!event) return;
        var stmt = event.data && event.data.statement;
        var verb = (event.getVerb && event.getVerb()) || (stmt && stmt.verb && stmt.verb.id) || '';
        var subContentId = stmt && stmt.object && stmt.object.definition && stmt.object.definition.extensions
          ? stmt.object.definition.extensions['http://h5p.org/x-api/h5p-subContentId']
          : null;
        var categories = (stmt && stmt.context && stmt.context.contextActivities && stmt.context.contextActivities.category) || [];
        var isSummaryTask = Boolean(
          (subContentId && String(subContentId).indexOf('summary') !== -1) ||
          (Array.isArray(categories) && categories.some(function (c) { return c && String(c.id || '').indexOf('H5P.Summary') !== -1; }))
        );
        var isResultCompleted = Boolean(
          stmt && stmt.result && (
            stmt.result.completion === true ||
            (stmt.result.score && Number(stmt.result.score.scaled) >= 1)
          )
        );

        // Gerbang Mutlak: Untuk Video Interaktif, tolak semua sinyal xAPI jika durasi video belum mencapai akhir
        if (!canCompleteAllContexts()) {
          return;
        }

        if (isSummaryTask && isResultCompleted) {
          notifyParentCompleted();
          return;
        }

        var isSubContent = Boolean(
          stmt && (
            subContentId ||
            (stmt.context && stmt.context.contextActivities && stmt.context.contextActivities.parent)
          )
        );
        if (!isSubContent && (verb === 'completed' || verb === 'passed' || String(verb).indexOf('completed') !== -1 || String(verb).indexOf('passed') !== -1)) {
          notifyParentCompleted();
        }
      }

      new H5PClass(el, options).then(function () {
        hideLoading();
        if (window.H5P && window.H5P.externalDispatcher) {
          window.H5P.externalDispatcher.on('xAPI', handleXApiEvent);
        }

        attachVideoEndListeners(window, document);
        var pollCount = 0;
        var pollTimer = setInterval(function () {
          pollCount++;
          attachVideoEndListeners(window, document);
          document.querySelectorAll('iframe').forEach(function (ifr) {
            try {
              var cw = ifr.contentWindow;
              var cd = ifr.contentDocument || (cw && cw.document);
              attachVideoEndListeners(cw, cd);
              if (cw && cw.H5P && cw.H5P.externalDispatcher && !cw.__xapiHooked) {
                cw.__xapiHooked = true;
                cw.H5P.externalDispatcher.on('xAPI', handleXApiEvent);
              }
            } catch (e) {}
          });
          if (h5pCompletionSent) {
            clearInterval(pollTimer);
          }
        }, 1000);
      }).catch(function (err) {
        console.error('Gagal memuat H5P:', err);
        if (loadingEl) {
          loadingEl.innerHTML = '<span style="color:#f87171;">Gagal memuat berkas H5P: ' + (err.message || err) + '</span>';
        }
      });
    });
  </script>
</body>
</html>
HTML;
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
            Log::warning('Gagal sanitasi berkas H5P: ' . $e->getMessage());
        }
    }

    /**
     * Hapus folder H5P dari private/public storage jika tautannya bertipe lokal
     */
    public function deleteH5pByUrl(?string $url): void
    {
        if (!$url) {
            return;
        }

        try {
            // Contoh URL: /storage/h5p/h5p_xxx/... atau /api/media/h5p/h5p_xxx/...
            if (preg_match('#(?:/storage/h5p/|/api/media/h5p/|h5p/)([^/?#]+)#', $url, $matches)) {
                $folder = $matches[1];
                $this->cleanupFolder($folder);
            }
        } catch (\Throwable $e) {
            Log::warning('Gagal menghapus folder H5P: ' . $e->getMessage());
        }
    }

    public function cleanupFolder(string $folderName): void
    {
        $dir = 'h5p/' . $folderName;
        if (Storage::disk('private')->exists($dir)) {
            Storage::disk('private')->deleteDirectory($dir);
        }
        if (Storage::disk('public')->exists($dir)) {
            Storage::disk('public')->deleteDirectory($dir);
        }
    }
}
