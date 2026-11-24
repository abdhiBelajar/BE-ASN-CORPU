<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Pembelajaran extends Model
{
    use SoftDeletes;
    protected $table = 'pembelajaran';
    protected $primaryKey = 'pembelajaran_id';
    
    const CREATED_AT = 'dibuat_pada';
    const UPDATED_AT = 'diperbarui_pada';
    
    protected $guarded = [];

    protected $casts = [
        'butuh_persetujuan' => 'boolean',
        'wajib_kode_akses' => 'boolean',
        'memerlukan_tte' => 'boolean',
        'published_snapshot' => 'array',
    ];

    protected $appends = ['thumbnail_url', 'requires_tte'];

    public function getThumbnailUrlAttribute()
    {
        if (!empty($this->attributes['thumbnail'])) {
            if (filter_var($this->attributes['thumbnail'], FILTER_VALIDATE_URL)) {
                return $this->attributes['thumbnail'];
            }
            $clean = ltrim($this->attributes['thumbnail'], '/');
            if (str_starts_with($clean, 'storage/')) {
                $clean = substr($clean, 8);
            }
            return asset('storage/' . $clean);
        }

        // Fallback: jika cover kursus belum diatur, gunakan thumbnail modul yang ada
        try {
            $modulWithThumb = $this->moduls()->whereNotNull('thumbnail')->where('thumbnail', '!=', '')->first();
            if ($modulWithThumb && !empty($modulWithThumb->thumbnail_url)) {
                return $modulWithThumb->thumbnail_url;
            }
        } catch (\Throwable $e) {
            // ignore fallback error if relation fails
        }

        return 'https://images.unsplash.com/photo-1516321318423-f06f85e504b3?q=80&w=2070&auto=format&fit=crop';
    }

    public function getRequiresTteAttribute(): bool
    {
        return $this->requiresTteCooldown();
    }

    protected $attributes = [
        'kategori' => 'Pengembangan Kompetensi',
    ];

    public function getKategoriAttribute($value)
    {
        if ($this->relationLoaded('kategoriKursus') && $this->kategoriKursus) {
            return $this->kategoriKursus->nama_kategori;
        }
        return $value ?: 'Pengembangan Kompetensi';
    }

    public function kategoriKursus()
    {
        return $this->belongsTo(KategoriKursus::class, 'kategori_id', 'kategori_id');
    }

    public function komunitas()
    {
        return $this->belongsTo(Komunitas::class, 'komunitas_id', 'komunitas_id');
    }

    /**
     * Memeriksa apakah kursus ini merupakan kursus KPK.
     * Syarat / Indikator pengenalan:
     * 1. Kategori kursus (baik bawaan sistem maupun dibuat manual) mengandung kata kunci 'KPK', 'Korupsi', atau 'ACLC' (case-insensitive).
     * 2. Atau judul pembelajaran secara spesifik mengandung kata kunci 'KPK' / 'ACLC'.
     */
    public function isKpkCourse(): bool
    {
        $namaKategori = '';
        if ($this->relationLoaded('kategoriKursus') && $this->kategoriKursus) {
            $namaKategori = $this->kategoriKursus->nama_kategori;
        } elseif ($this->kategori_id) {
            $kat = KategoriKursus::find($this->kategori_id);
            $namaKategori = $kat ? $kat->nama_kategori : '';
        }

        if (empty($namaKategori)) {
            $namaKategori = $this->attributes['kategori'] ?? '';
        }

        // 1. Kenali kursus KPK dari kata kunci nama kategori (manual maupun sistem)
        if (!empty($namaKategori) && preg_match('/(kpk|korupsi|aclc)/i', $namaKategori)) {
            return true;
        }

        // 2. Fallback: Kenali jika judul pembelajaran secara spesifik menyebutkan KPK / ACLC
        $judul = $this->judul_pembelajaran ?? '';
        if (!empty($judul) && preg_match('/\b(kpk|aclc)\b/i', $judul)) {
            return true;
        }

        return false;
    }

    /**
     * Memeriksa apakah kursus berada pada Komunitas Perbendaharaan atau
     * Komunitas Badan Layanan Umum Daerah (BLUD) dalam Rumpun Jabatan UMUM.
     */
    public function isPerbendaharaanOrBludUmumCourse(): bool
    {
        $komunitas = null;
        if ($this->relationLoaded('komunitas')) {
            $komunitas = $this->komunitas;
        } elseif ($this->komunitas_id) {
            $komunitas = Komunitas::find($this->komunitas_id);
        }

        if (!$komunitas) {
            return false;
        }

        $rumpun = strtoupper(trim((string)($komunitas->rumpun_jabatan ?? '')));
        if ($rumpun !== Komunitas::RUMPUN_UMUM) {
            return false;
        }

        $nama = strtoupper(trim((string)($komunitas->nama_komunitas ?? '')));

        // 1. KOMUNITAS PERBENDAHARAAN
        $isPerbendaharaan = str_contains($nama, 'PERBENDAHARAAN');

        // 2. KOMUNITAS BADAN LAYANAN UMUM DAERAH (atau BLUD)
        $isBlud = str_contains($nama, 'BADAN LAYANAN UMUM') || str_contains($nama, 'BLUD');

        return $isPerbendaharaan || $isBlud;
    }

    /**
     * Memeriksa apakah kursus memerlukan alur TTE dan masa tunggu (cooldown) 3 hari.
     * Evaluasi prioritas:
     * 1. Flag eksplisit true pada kursus (memerlukan_tte = true) -> Wajib TTE & 2 Halaman
     * 2. Flag eksplisit false pada kursus (memerlukan_tte = false) -> Tidak TTE (1 Halaman Reguler)
     * 3. Flag komunitas induk jika diset (komunitas->memerlukan_tte = true) -> Wajib TTE
     * 4. Fallback kompatibilitas: kursus KPK atau Komunitas Perbendaharaan & BLUD (Rumpun UMUM)
     */
    public function requiresTteCooldown(): bool
    {
        // 1. Prioritaskan flag eksplisit pada kursus jika bernilai true
        if ($this->memerlukan_tte === true || $this->memerlukan_tte === 1 || $this->memerlukan_tte === '1') {
            return true;
        }

        // 2. Jika secara eksplisit dimatikan pada kursus (override false)
        if ($this->memerlukan_tte === false || $this->memerlukan_tte === 0 || $this->memerlukan_tte === '0') {
            return false;
        }

        // 3. Jika null (belum di-override pada kursus), ikuti setting komunitas induknya
        $komunitas = null;
        if ($this->relationLoaded('komunitas')) {
            $komunitas = $this->komunitas;
        } elseif ($this->komunitas_id) {
            $komunitas = Komunitas::find($this->komunitas_id);
        }

        if ($komunitas && (bool)$komunitas->memerlukan_tte) {
            return true;
        }

        // 4. Fallback backward-compatibility untuk kursus KPK atau Perbendaharaan/BLUD eksisting
        return $this->isKpkCourse() || $this->isPerbendaharaanOrBludUmumCourse();
    }

    /**
     * Memeriksa apakah sertifikat kursus memiliki 2 halaman (Halaman 1 Muka + Halaman 2 Lampiran JP).
     */
    public function hasJpAttachment(): bool
    {
        return $this->requiresTteCooldown();
    }

    /**
     * Memeriksa apakah sertifikat harus menyertakan Logo KPK.
     * Hanya bernilai true untuk kursus KPK;
     * Untuk kursus Komunitas Perbendaharaan & BLUD UMUM bernilai false (tanpa logo KPK).
     */
    public function shouldShowKpkLogo(): bool
    {
        return $this->isKpkCourse();
    }

    public function perancang()
    {
        return $this->belongsTo(Pengguna::class, 'dirancang_oleh_pengguna_id', 'pengguna_id');
    }

    public function modul()
    {
        return $this->hasMany(Modul::class, 'pembelajaran_id', 'pembelajaran_id');
    }

    public function moduls() {
        return $this->hasMany(Modul::class, 'pembelajaran_id', 'pembelajaran_id')->orderBy('urutan');
    }

    public function hasPublishedVersion(): bool
    {
        return $this->status === 'dipublikasikan' || $this->dipublikasikan_pada !== null;
    }

    public function shouldServePublishedSnapshot(): bool
    {
        return $this->status !== 'dipublikasikan'
            && $this->dipublikasikan_pada !== null
            && is_array($this->published_snapshot)
            && !empty($this->published_snapshot);
    }

    public function buildPublishedSnapshot(): array
    {
        $fresh = self::with([
            'kategoriKursus',
            'komunitas:komunitas_id,nama_komunitas,rumpun_jabatan',
            'pembelajaranJp',
            'postTest',
            'modul' => function ($q) {
                $q->orderBy('urutan', 'asc')->with([
                    'materi' => function ($mq) {
                        $mq->orderBy('urutan', 'asc')->with('preTest.soalKuis');
                    },
                    'kuis.soalKuis',
                    'kuisBerbobot.soalKuis',
                    'semuaKuis.soalKuis',
                ]);
            },
        ])->find($this->pembelajaran_id);

        if (!$fresh) {
            return [];
        }

        $jp = $fresh->pembelajaranJp->first();
        $jpl = $jp ? (float) ($jp->jp_final ?? $jp->jp_dihitung_sistem ?? 0) : 0;

        $mappedModuls = $fresh->modul->map(function ($m) {
            $kuisBerbobot = $m->kuisBerbobot ?? ($m->semuaKuis ? $m->semuaKuis->where('tipe_kuis', 'kuis_berbobot')->first() : null);

            return [
                'modul_id' => $m->modul_id,
                'judul_modul' => $m->judul_modul,
                'urutan' => (int) $m->urutan,
                'materi' => $m->materi->map(function ($mat) {
                    $preTest = $mat->preTest;
                    return [
                        'materi_id' => $mat->materi_id,
                        'judul_materi' => $mat->judul_materi,
                        'deskripsi' => $mat->deskripsi,
                        'tipe_materi' => $mat->tipe_materi,
                        'urutan' => (int) $mat->urutan,
                        'tautan_atau_berkas' => $mat->tautan_atau_berkas,
                        'durasi_menit' => max(1, (int) ($mat->durasi_menit ?: 1)),
                        'gunakan_tombol_selesai' => $mat->gunakan_tombol_selesai !== null ? (bool) $mat->gunakan_tombol_selesai : true,
                        'waktu_muncul_tombol_menit' => max(1, (int) ($mat->waktu_muncul_tombol_menit ?: ($mat->durasi_menit ?: 1))),
                        'pre_test' => $preTest ? [
                            'kuis_id' => $preTest->kuis_id,
                            'judul_kuis' => $preTest->judul_kuis,
                            'durasi_menit' => (int) $preTest->durasi_menit,
                            'tipe_soal_list' => $preTest->soalKuis ? $preTest->soalKuis->pluck('tipe_soal')->unique()->values()->all() : [],
                        ] : null,
                    ];
                })->values()->all(),
                'kuis' => $m->kuis ? [
                    'kuis_id' => $m->kuis->kuis_id,
                    'judul_kuis' => $m->kuis->judul_kuis,
                    'durasi_menit' => (int) $m->kuis->durasi_menit,
                    'nilai_kelulusan' => (float) ($m->kuis->nilai_kelulusan ?? 70),
                    'tipe_soal_list' => $m->kuis->soalKuis ? $m->kuis->soalKuis->pluck('tipe_soal')->unique()->values()->all() : [],
                ] : null,
                'kuis_berbobot' => $kuisBerbobot ? [
                    'kuis_id' => $kuisBerbobot->kuis_id,
                    'judul_kuis' => $kuisBerbobot->judul_kuis,
                    'durasi_menit' => (int) $kuisBerbobot->durasi_menit,
                    'tipe_soal_list' => $kuisBerbobot->soalKuis ? $kuisBerbobot->soalKuis->pluck('tipe_soal')->unique()->values()->all() : [],
                ] : null,
            ];
        })->values()->all();

        return [
            'judul_pembelajaran' => $fresh->judul_pembelajaran,
            'deskripsi' => $fresh->deskripsi,
            'kategori_id' => $fresh->kategori_id,
            'kategori' => $fresh->kategoriKursus?->nama_kategori ?? $fresh->kategori ?? 'Pengembangan Kompetensi',
            'capaian_pembelajaran' => $fresh->capaian_pembelajaran,
            'nama_narasumber' => $fresh->nama_narasumber,
            'nilai_kelulusan' => (float) $fresh->nilai_kelulusan,
            'butuh_persetujuan' => (bool) $fresh->butuh_persetujuan,
            'wajib_kode_akses' => (bool) ($fresh->wajib_kode_akses && !empty($fresh->kode_akses)),
            'kode_akses' => $fresh->kode_akses,
            'thumbnail' => $fresh->thumbnail,
            'thumbnail_url' => $fresh->thumbnail_url,
            'jpl' => $jpl,
            'modul_count' => count($mappedModuls),
            'modul' => $mappedModuls,
            'post_test' => $fresh->postTest ? [
                'post_test_id' => $fresh->postTest->post_test_id,
                'durasi_menit' => (int) $fresh->postTest->durasi_menit,
                'nilai_kelulusan' => (float) $fresh->postTest->nilai_kelulusan,
                'maks_percobaan' => (int) $fresh->postTest->maks_percobaan,
            ] : null,
            'captured_at' => now()->toIso8601String(),
        ];
    }

    public function capturePublishedSnapshot(bool $onlyIfMissing = false): void
    {
        if ($onlyIfMissing && is_array($this->published_snapshot) && !empty($this->published_snapshot)) {
            return;
        }

        $snapshot = $this->buildPublishedSnapshot();
        if (!empty($snapshot)) {
            self::where('pembelajaran_id', $this->pembelajaran_id)->update([
                'published_snapshot' => json_encode($snapshot),
            ]);
            $this->setAttribute('published_snapshot', $snapshot);
        }
    }

    public function getPublishedMetadata(): array
    {
        $jp = $this->relationLoaded('pembelajaranJp') ? $this->pembelajaranJp->first() : $this->pembelajaranJp()->first();
        $liveJpl = $jp ? (float) ($jp->jp_final ?? $jp->jp_dihitung_sistem ?? 0) : 0;
        $liveCategory = $this->kategoriKursus?->nama_kategori ?? $this->kategori ?? 'Lainnya';
        $liveModulCount = $this->modul_count ?? ($this->relationLoaded('modul') ? $this->modul->count() : $this->modul()->count());

        if ($this->shouldServePublishedSnapshot()) {
            $snap = $this->published_snapshot;
            return [
                'judul_pembelajaran' => $snap['judul_pembelajaran'] ?? $this->judul_pembelajaran,
                'deskripsi' => $snap['deskripsi'] ?? $this->deskripsi,
                'kategori_id' => $snap['kategori_id'] ?? $this->kategori_id,
                'kategori' => $snap['kategori'] ?? $liveCategory,
                'thumbnail_url' => $snap['thumbnail_url'] ?? $this->thumbnail_url,
                'jpl' => array_key_exists('jpl', $snap) ? (float) $snap['jpl'] : $liveJpl,
                'modul_count' => array_key_exists('modul_count', $snap) ? (int) $snap['modul_count'] : (int) $liveModulCount,
                'butuh_persetujuan' => array_key_exists('butuh_persetujuan', $snap) ? (bool) $snap['butuh_persetujuan'] : (bool) $this->butuh_persetujuan,
                'wajib_kode_akses' => array_key_exists('wajib_kode_akses', $snap) ? (bool) $snap['wajib_kode_akses'] : (bool) ($this->wajib_kode_akses && !empty($this->kode_akses)),
                'kode_akses' => array_key_exists('kode_akses', $snap) ? $snap['kode_akses'] : $this->kode_akses,
            ];
        }

        return [
            'judul_pembelajaran' => $this->judul_pembelajaran,
            'deskripsi' => $this->deskripsi,
            'kategori_id' => $this->kategori_id,
            'kategori' => $liveCategory,
            'thumbnail_url' => $this->thumbnail_url,
            'jpl' => $liveJpl,
            'modul_count' => (int) $liveModulCount,
            'butuh_persetujuan' => (bool) $this->butuh_persetujuan,
            'wajib_kode_akses' => (bool) ($this->wajib_kode_akses && !empty($this->kode_akses)),
            'kode_akses' => $this->kode_akses,
        ];
    }

    public function pembelajaranJp()
    {
        return $this->hasMany(PembelajaranJp::class, 'pembelajaran_id', 'pembelajaran_id');
    }

    public function postTest()
    {
        return $this->hasOne(PostTest::class, 'pembelajaran_id', 'pembelajaran_id');
    }

    public function postTests() {
        return $this->hasMany(PostTest::class, 'pembelajaran_id', 'pembelajaran_id');
    }

    public function validasi()
    {
        return $this->hasOne(ValidasiPembelajaran::class, 'pembelajaran_id', 'pembelajaran_id')->latestOfMany('divalidasi_pada');
    }

    public function pendaftaran()
    {
        return $this->hasMany(PendaftaranPembelajaran::class, 'pembelajaran_id', 'pembelajaran_id');
    }

    public function pendaftaranPending()
    {
        return $this->hasMany(PendaftaranPembelajaran::class, 'pembelajaran_id', 'pembelajaran_id')
            ->where('status_persetujuan', 'menunggu');
    }

    public function ulasans()
    {
        return $this->hasManyThrough(
            UlasanPembelajaran::class,
            PendaftaranPembelajaran::class,
            'pembelajaran_id',
            'pendaftaran_id',
            'pembelajaran_id',
            'pendaftaran_id'
        );
    }

    public function kuesioner()
    {
        return $this->hasMany(KuesionerPembelajaran::class, 'pembelajaran_id', 'pembelajaran_id')->orderBy('urutan', 'asc');
    }
}
