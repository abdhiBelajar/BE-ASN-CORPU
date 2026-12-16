<?php

namespace App\Http\Controllers\Api\Integration;

use App\Http\Controllers\Controller;
use App\Models\ApiClient;
use App\Models\Pembelajaran;
use App\Models\PendaftaranPembelajaran;
use App\Models\Pengguna;
use App\Models\Sertifikat;
use App\Services\CertificateService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class IntegrationSampleController extends Controller
{
    /**
     * Endpoint uji konektivitas dan verifikasi identitas + scope client.
     */
    public function ping(Request $request): JsonResponse
    {
        /** @var ApiClient $client */
        $client = $request->attributes->get('api_client');

        return response()->json([
            'status' => 'success',
            'message' => 'Koneksi API integrasi ASN-CORPU berhasil terautentikasi.',
            'data' => [
                'client_id' => $client->client_id,
                'nama_aplikasi' => $client->nama_aplikasi,
                'kode_aplikasi' => $client->kode_aplikasi,
                'instansi_pemilik' => $client->instansi_pemilik,
                'scopes' => $client->scopes ?? [],
                'server_time' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Daftar katalog pembelajaran terpublikasi untuk client ber-scope kursus:read.
     */
    public function kursus(Request $request): JsonResponse
    {
        $perPage = max(5, min(50, (int) $request->query('per_page', 15)));
        $search = trim((string) $request->query('search', ''));

        $query = Pembelajaran::query()
            ->where(function ($q) {
                $q->where('status', 'dipublikasikan')
                    ->orWhereNotNull('dipublikasikan_pada');
            })
            ->with([
                'kategoriKursus:kategori_id,nama_kategori',
                'pembelajaranJp',
                'komunitas:komunitas_id,nama_komunitas',
            ])
            ->orderByDesc('dipublikasikan_pada')
            ->orderByDesc('dibuat_pada');

        if ($search !== '') {
            $query->where('judul_pembelajaran', 'like', "%{$search}%");
        }

        $paginator = $query->paginate($perPage);

        $paginator->getCollection()->transform(function (Pembelajaran $item) {
            $meta = $item->getPublishedMetadata();

            return [
                'pembelajaran_id' => $item->pembelajaran_id,
                'judul' => $meta['judul_pembelajaran'],
                'kategori' => $meta['kategori'],
                'total_jp' => $meta['jpl'],
                'komunitas' => $item->komunitas?->nama_komunitas,
                'dipublikasikan_pada' => $this->toIsoString($item->dipublikasikan_pada),
                'dibuat_pada' => $item->dibuat_pada?->toIso8601String(),
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
        ]);
    }

    /**
     * Daftar data pegawai ASN terfilter untuk client ber-scope pegawai:read.
     */
    public function pegawai(Request $request): JsonResponse
    {
        $perPage = max(5, min(50, (int) $request->query('per_page', 15)));
        $query = $this->basePegawaiQuery($request);

        if ($request->filled('status') && in_array($request->query('status'), ['aktif', 'nonaktif'], true)) {
            $query->where('status', $request->query('status'));
        }

        $paginator = $query->orderBy('nama_lengkap')->paginate($perPage);
        $paginator->getCollection()->transform(fn (Pengguna $u) => $this->formatPegawai($u));

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
        ]);
    }

    /**
     * Detail pegawai ASN berdasarkan NIP untuk client ber-scope pegawai:read.
     */
    public function pegawaiDetail(string $nip): JsonResponse
    {
        $cleanNip = trim($nip);
        if ($cleanNip === '' || strtolower($cleanNip) === 'root') {
            return response()->json([
                'status' => 'error',
                'message' => 'Data pegawai tidak ditemukan.',
            ], 404);
        }

        $user = Pengguna::query()
            ->whereRaw('LOWER(nip) != ?', ['root'])
            ->where('nip', $cleanNip)
            ->first();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Data pegawai tidak ditemukan.',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->formatPegawai($user),
        ]);
    }

    /**
     * Rekap capaian Jam Pelajaran (JP) pegawai untuk client ber-scope jp:read.
     */
    public function rekapJp(Request $request): JsonResponse
    {
        $perPage = max(5, min(50, (int) $request->query('per_page', 15)));
        $tahun = $this->parseFilterTahun($request);

        $paginator = $this->basePegawaiQuery($request)
            ->orderBy('nama_lengkap')
            ->paginate($perPage);

        $userIds = $paginator->getCollection()->pluck('pengguna_id')->all();
        $completedByUser = empty($userIds)
            ? collect()
            : $this->completedRegistrationsQuery($userIds, $tahun)
                ->with(['pembelajaran.pembelajaranJp', 'sertifikat'])
                ->get()
                ->groupBy('pengguna_id');

        $paginator->getCollection()->transform(function (Pengguna $u) use ($completedByUser) {
            $registrations = $completedByUser->get($u->pengguna_id, collect());
            $totalJp = 0.0;
            $latestCompletedAt = null;

            foreach ($registrations as $reg) {
                $totalJp += $this->resolveRegistrationJp($reg);
                $completedAt = $reg->diselesaikan_pada ?? $reg->terdaftar_pada;
                if ($completedAt && (!$latestCompletedAt || $completedAt->gt($latestCompletedAt))) {
                    $latestCompletedAt = $completedAt;
                }
            }

            return array_merge($this->formatPegawai($u), [
                'jumlah_pelatihan_selesai' => $registrations->count(),
                'total_jp' => round($totalJp, 2),
                'terakhir_selesai_pada' => $latestCompletedAt?->toIso8601String(),
            ]);
        });

        return response()->json([
            'status' => 'success',
            'filter_tahun' => $tahun,
            'data' => $paginator,
        ]);
    }

    /**
     * Rincian capaian JP beserta riwayat pelatihan selesai milik 1 pegawai berdasarkan NIP.
     */
    public function rekapJpByNip(Request $request, string $nip): JsonResponse
    {
        $cleanNip = trim($nip);
        if ($cleanNip === '' || strtolower($cleanNip) === 'root') {
            return response()->json([
                'status' => 'error',
                'message' => 'Data pegawai tidak ditemukan.',
            ], 404);
        }

        $user = Pengguna::query()
            ->whereRaw('LOWER(nip) != ?', ['root'])
            ->where('nip', $cleanNip)
            ->first();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Data pegawai tidak ditemukan.',
            ], 404);
        }

        $tahun = $this->parseFilterTahun($request);
        $registrations = $this->completedRegistrationsQuery([$user->pengguna_id], $tahun)
            ->with([
                'pembelajaran.kategoriKursus:kategori_id,nama_kategori',
                'pembelajaran.pembelajaranJp',
                'sertifikat',
            ])
            ->orderByDesc('diselesaikan_pada')
            ->orderByDesc('terdaftar_pada')
            ->get();

        $totalJp = 0.0;
        $riwayat = $registrations->map(function (PendaftaranPembelajaran $reg) use (&$totalJp) {
            $jp = $this->resolveRegistrationJp($reg);
            $totalJp += $jp;
            $pemb = $reg->pembelajaran;

            return [
                'pembelajaran_id' => $reg->pembelajaran_id,
                'judul' => $pemb?->judul_pembelajaran ?? '-',
                'kategori' => $pemb?->kategoriKursus?->nama_kategori ?? ($pemb?->kategori ?? 'Pengembangan Kompetensi'),
                'jp' => $jp,
                'status_pendaftaran' => $reg->status_pendaftaran,
                'diselesaikan_pada' => $reg->diselesaikan_pada?->toIso8601String(),
                'nomor_sertifikat' => $reg->sertifikat?->nomor_sertifikat,
            ];
        })->values();

        return response()->json([
            'status' => 'success',
            'filter_tahun' => $tahun,
            'data' => [
                'pegawai' => $this->formatPegawai($user),
                'jumlah_pelatihan_selesai' => $riwayat->count(),
                'total_jp' => round($totalJp, 2),
                'riwayat_pelatihan' => $riwayat,
            ],
        ]);
    }

    /**
     * Daftar & filter sertifikat pelatihan ASN untuk client ber-scope sertifikat:read.
     */
    public function sertifikat(Request $request): JsonResponse
    {
        $perPage = max(5, min(50, (int) $request->query('per_page', 15)));

        $query = Sertifikat::query()
            ->with([
                'pendaftaran.pengguna:pengguna_id,nip,nama_lengkap,unit_kerja',
                'pendaftaran.pembelajaran.pembelajaranJp',
                'pendaftaran.pembelajaran.kategoriKursus:kategori_id,nama_kategori',
                'pendaftaran.pembelajaran.komunitas:komunitas_id,nama_komunitas',
            ])
            ->orderByDesc('tanggal_terbit')
            ->orderByDesc('dibuat_pada');

        if ($request->filled('id')) {
            $query->where('sertifikat_id', trim((string) $request->query('id')));
        }

        if ($request->filled('nip')) {
            $nip = trim((string) $request->query('nip'));
            $query->where(function ($q) use ($nip) {
                $q->where('nip_snapshot', $nip)
                    ->orWhereHas('pendaftaran.pengguna', fn ($uq) => $uq->where('nip', $nip));
            });
        }

        if ($request->filled('nomor_sertifikat')) {
            $nomor = trim((string) $request->query('nomor_sertifikat'));
            $query->where(function ($q) use ($nomor) {
                $q->where('nomor_sertifikat', $nomor)
                    ->orWhere('verification_code', $nomor);
            });
        }

        if ($request->filled('pembelajaran_id')) {
            $pembId = (int) $request->query('pembelajaran_id');
            $query->whereHas('pendaftaran', fn ($pq) => $pq->where('pembelajaran_id', $pembId));
        }

        if ($request->filled('status_tte')) {
            $query->where('status_tte', trim((string) $request->query('status_tte')));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->query('search'));
            $query->where(function ($q) use ($search) {
                $q->where('nomor_sertifikat', 'like', "%{$search}%")
                    ->orWhere('verification_code', 'like', "%{$search}%")
                    ->orWhere('nama_lengkap_snapshot', 'like', "%{$search}%")
                    ->orWhere('nip_snapshot', 'like', "%{$search}%");
            });
        }

        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (Sertifikat $s) => $this->formatSertifikat($s));

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
        ]);
    }

    /**
     * Detail & verifikasi sertifikat berdasarkan sertifikat_id, verification_code, atau nomor_sertifikat.
     */
    public function sertifikatDetail(string $id): JsonResponse
    {
        $cleanId = trim(urldecode($id));
        $sertifikat = $this->findSertifikatByIdentifier($cleanId);

        if (!$sertifikat) {
            return response()->json([
                'status' => 'error',
                'message' => 'Data sertifikat tidak ditemukan.',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->formatSertifikat($sertifikat),
        ]);
    }

    /**
     * Streaming dokumen PDF sertifikat (inline untuk visualisasi preview, atau ?download=1 untuk unduhan).
     */
    public function sertifikatPdf(Request $request, string $id): BinaryFileResponse|Response|JsonResponse
    {
        $cleanId = trim(urldecode($id));
        $sertifikat = $this->findSertifikatByIdentifier($cleanId);

        if (!$sertifikat) {
            return response()->json([
                'status' => 'error',
                'message' => 'Data sertifikat tidak ditemukan.',
            ], 404);
        }

        $certService = app(CertificateService::class);
        $useSignedSuffix = $sertifikat->status_tte === Sertifikat::STATUS_SIGNED;
        $filename = $certService->getCertificateFilename($sertifikat, $useSignedSuffix);
        $asDownload = $request->boolean('download');
        $disposition = $asDownload ? 'attachment' : 'inline';

        $headers = [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition . '; filename="' . $filename . '"',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ];

        $diskPath = $certService->getCertificateStoragePath($sertifikat);
        if ($diskPath && file_exists($diskPath)) {
            if ($sertifikat->status_tte !== Sertifikat::STATUS_SIGNED && $certService->isDraftOutdated($sertifikat, $diskPath)) {
                try {
                    $certService->generateAndStoreDraftPdf($sertifikat);
                    $diskPath = $certService->getCertificateStoragePath($sertifikat);
                } catch (\Throwable $e) {
                    // Tetap sajikan berkas yang tersedia di disk jika regenerasi draft gagal
                }
            }

            if ($asDownload) {
                return response()->download($diskPath, $filename, $headers);
            }

            return response()->file($diskPath, $headers);
        }

        $pdf = $certService->renderPdf($sertifikat);

        return response($pdf->output(), 200, $headers);
    }

    private function basePegawaiQuery(Request $request)
    {
        $query = Pengguna::query()
            ->whereRaw('LOWER(nip) != ?', ['root']);

        if ($request->filled('nip')) {
            $nip = trim((string) $request->query('nip'));
            $query->where('nip', 'like', "%{$nip}%");
        }

        if ($request->filled('unit_kerja')) {
            $unitKerja = trim((string) $request->query('unit_kerja'));
            $query->where('unit_kerja', 'like', "%{$unitKerja}%");
        }

        if ($request->filled('rumpun_jabatan')) {
            $query->where('rumpun_jabatan', trim((string) $request->query('rumpun_jabatan')));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->query('search'));
            $query->where(function ($q) use ($search) {
                $q->where('nama_lengkap', 'like', "%{$search}%")
                    ->orWhere('nip', 'like', "%{$search}%")
                    ->orWhere('jabatan', 'like', "%{$search}%")
                    ->orWhere('unit_kerja', 'like', "%{$search}%");
            });
        }

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatPegawai(Pengguna $u): array
    {
        return [
            'pengguna_id' => $u->pengguna_id,
            'nip' => $u->nip,
            'nama_lengkap' => $u->nama_lengkap,
            'email' => $u->email,
            'jabatan' => $u->jabatan,
            'rumpun_jabatan' => $u->rumpun_jabatan,
            'sub_bidang_jf' => $u->sub_bidang_jf,
            'unit_kerja' => $u->unit_kerja,
            'status' => $u->status,
        ];
    }

    private function parseFilterTahun(Request $request): ?int
    {
        if (!$request->filled('tahun')) {
            return null;
        }

        $tahun = (int) $request->query('tahun');

        return ($tahun >= 2000 && $tahun <= 2100) ? $tahun : null;
    }

    /**
     * @param  array<int, string>  $userIds
     */
    private function completedRegistrationsQuery(array $userIds, ?int $tahun)
    {
        $query = PendaftaranPembelajaran::query()
            ->whereIn('pengguna_id', $userIds)
            ->where(function ($q) {
                $q->whereNull('status_persetujuan')
                    ->orWhere('status_persetujuan', 'disetujui');
            })
            ->where(function ($q) {
                $q->whereIn('status_pendaftaran', ['selesai', 'lulus'])
                    ->orWhere('persentase_progres', '>=', 100);
            });

        if ($tahun !== null) {
            $start = Carbon::create($tahun, 1, 1, 0, 0, 0)->startOfDay();
            $end = Carbon::create($tahun, 12, 31, 23, 59, 59)->endOfDay();

            $query->where(function ($q) use ($start, $end) {
                $q->whereBetween('diselesaikan_pada', [$start, $end])
                    ->orWhere(function ($sub) use ($start, $end) {
                        $sub->whereNull('diselesaikan_pada')
                            ->whereBetween('terdaftar_pada', [$start, $end]);
                    });
            });
        }

        return $query;
    }

    private function resolveRegistrationJp(PendaftaranPembelajaran $reg): float
    {
        $snapshot = (float) ($reg->sertifikat?->jp_snapshot ?? 0);
        if ($snapshot > 0) {
            return $snapshot;
        }

        $jp = $reg->pembelajaran?->pembelajaranJp?->first();

        return $jp ? (float) ($jp->jp_final ?? $jp->jp_dihitung_sistem ?? 0) : 0.0;
    }

    private function findSertifikatByIdentifier(string $identifier): ?Sertifikat
    {
        if ($identifier === '') {
            return null;
        }

        return Sertifikat::query()
            ->with([
                'pendaftaran.pengguna:pengguna_id,nip,nama_lengkap,unit_kerja',
                'pendaftaran.pembelajaran.pembelajaranJp',
                'pendaftaran.pembelajaran.kategoriKursus:kategori_id,nama_kategori',
                'pendaftaran.pembelajaran.komunitas:komunitas_id,nama_komunitas',
            ])
            ->where(function ($q) use ($identifier) {
                $q->where('sertifikat_id', $identifier)
                    ->orWhere('verification_code', $identifier)
                    ->orWhere('nomor_sertifikat', $identifier);
            })
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function formatSertifikat(Sertifikat $s): array
    {
        $pendaftaran = $s->pendaftaran;
        $pemb = $pendaftaran?->pembelajaran;
        $pengguna = $pendaftaran?->pengguna;
        $jpDet = $pemb?->pembelajaranJp?->first();

        $totalJp = (float) ($s->jp_snapshot ?? 0);
        if ($totalJp <= 0 && $jpDet) {
            $totalJp = (float) ($jpDet->jp_final ?? $jpDet->jp_dihitung_sistem ?? 0);
        }

        $verifyKey = $s->verification_code ?: $s->nomor_sertifikat;

        return [
            'sertifikat_id' => $s->sertifikat_id,
            'nomor_sertifikat' => $s->nomor_sertifikat,
            'verification_code' => $s->verification_code,
            'nama_lengkap' => $s->nama_lengkap_snapshot ?: ($pengguna?->nama_lengkap ?? '-'),
            'nip' => $s->nip_snapshot ?: ($pengguna?->nip ?? '-'),
            'unit_kerja' => $s->unit_kerja_snapshot ?: ($pengguna?->unit_kerja ?? '-'),
            'pembelajaran_id' => $pemb?->pembelajaran_id,
            'judul_pelatihan' => $pemb?->judul_pembelajaran ?? '-',
            'kategori' => $pemb?->kategoriKursus?->nama_kategori ?? ($pemb?->kategori ?? 'Pengembangan Kompetensi'),
            'komunitas' => $pemb?->komunitas?->nama_komunitas,
            'total_jp' => $totalJp,
            'tanggal_terbit' => $s->tanggal_terbit?->format('Y-m-d'),
            'status_tte' => $s->status_tte,
            'is_signed' => $s->status_tte === Sertifikat::STATUS_SIGNED,
            'is_valid' => true,
            'ditandatangani_pada' => $this->toIsoString($s->ditandatangani_pada),
            'pdf_url' => url("/api/integration/sertifikat/{$s->sertifikat_id}/pdf"),
            'verify_url' => $verifyKey ? url('/api/sertifikat/validasi/' . rawurlencode($verifyKey)) : null,
        ];
    }

    private function toIsoString(mixed $value): ?string
    {
        if (empty($value)) {
            return null;
        }

        return $value instanceof \DateTimeInterface
            ? $value->toIso8601String()
            : Carbon::parse((string) $value)->toIso8601String();
    }
}
