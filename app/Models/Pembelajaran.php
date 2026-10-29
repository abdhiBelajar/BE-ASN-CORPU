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
    ];

    protected $appends = ['thumbnail_url'];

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
     * Memeriksa apakah kursus ini merupakan kursus KPK pada Komunitas UMUM.
     * Syarat:
     * 1. Berada di Komunitas UMUM (rumpun_jabatan === 'UMUM')
     * 2. Kategori mengandung kata kunci 'KPK' atau 'Korupsi' atau 'ACLC' (case-insensitive)
     */
    public function isKpkCourse(): bool
    {
        $komunitas = $this->komunitas;
        if (!$komunitas && $this->komunitas_id) {
            $komunitas = Komunitas::find($this->komunitas_id);
        }

        $isUmum = $komunitas && $komunitas->isUmum();
        if (!$isUmum) {
            return false;
        }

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

        return (bool) preg_match('/(kpk|korupsi|aclc)/i', $namaKategori);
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
