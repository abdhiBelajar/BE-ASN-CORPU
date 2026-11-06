<?php

namespace App\Jobs;

use App\Models\Sertifikat;
use App\Services\CertificateService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class GenerateCertificateDraftJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 120;

    protected Sertifikat $sertifikat;

    /**
     * Create a new job instance.
     */
    public function __construct(Sertifikat $sertifikat)
    {
        $this->sertifikat = $sertifikat;
    }

    /**
     * Execute the job.
     */
    public function handle(CertificateService $certificateService): void
    {
        try {
            $this->sertifikat->loadMissing([
                'pendaftaran.pembelajaran.pembelajaranJp',
                'pendaftaran.pembelajaran.kategoriKursus',
                'pendaftaran.pengguna'
            ]);

            $certificateService->generateAndStoreDraftPdf($this->sertifikat);

            Log::info("Draft PDF sertifikat berhasil di-generate untuk sertifikat ID: {$this->sertifikat->sertifikat_id}");
        } catch (\Throwable $e) {
            Log::error("Gagal men-generate draft PDF sertifikat (ID: {$this->sertifikat->sertifikat_id}): " . $e->getMessage(), [
                'exception' => $e
            ]);

            throw $e;
        }
    }
}

