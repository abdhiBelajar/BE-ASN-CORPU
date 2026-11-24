<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

class Sertifikat extends Model
{
    use HasUuids;

    protected $table = 'sertifikat';
    protected $primaryKey = 'sertifikat_id';
    
    const CREATED_AT = 'dibuat_pada';
    const UPDATED_AT = null;

    public const STATUS_GENERATING_DRAFT = 'generating_draft';
    public const STATUS_DRAFT_READY = 'draft_ready';
    public const STATUS_EXPORTED_FOR_TTE = 'exported_for_tte';
    public const STATUS_SIGNED = 'signed';
    
    protected $guarded = [];

    protected $casts = [
        'jp_snapshot' => 'float',
        'tanggal_terbit' => 'date',
        'tersedia_untuk_peserta_pada' => 'datetime',
        'diekspor_tte_pada' => 'datetime',
        'ditandatangani_pada' => 'datetime',
        'dibuat_pada' => 'datetime',
    ];

    /**
     * Memeriksa apakah sertifikat sudah dapat diakses dan diunduh oleh peserta:
     * 1. Jika file TTE resmi dari B-Sign sudah diimpor (status_tte == 'signed'),
     *    sistem otomatis bypass cooldown (Early Release).
     * 2. Jika bukan kursus KPK, sertifikat langsung dapat diunduh begitu terbit.
     * 3. Jika kursus KPK dan belum ada file TTE, peserta harus menunggu masa cooldown 3 hari.
     */
    public function isAccessibleByParticipant(?Pembelajaran $pembelajaran = null): bool
    {
        // 1. Jika sudah ber-TTE resmi, langsung buka akses (Early Release)
        if ($this->status_tte === self::STATUS_SIGNED && !empty($this->signed_file_path)) {
            return true;
        }

        // 2. Evaluasi kursus TTE Cooldown vs Non-TTE
        $pembelajaran = $pembelajaran ?: $this->pendaftaran?->pembelajaran;
        if (!$pembelajaran && $this->pendaftaran?->pembelajaran_id) {
            $pembelajaran = Pembelajaran::with('komunitas')->find($this->pendaftaran->pembelajaran_id);
        }
        $requiresTte = $pembelajaran ? $pembelajaran->requiresTteCooldown() : false;

        if (!$requiresTte) {
            return true;
        }

        // 3. Khusus TTE: verifikasi batas waktu cooldown 3 hari
        if ($this->tersedia_untuk_peserta_pada && now()->greaterThanOrEqualTo($this->tersedia_untuk_peserta_pada)) {
            return true;
        }

        return false;
    }

    /**
     * Menghitung sisa jam cooldown sebelum sertifikat dapat diunduh oleh peserta
     */
    public function remainingCooldownHours(): int
    {
        if ($this->isAccessibleByParticipant() || !$this->tersedia_untuk_peserta_pada) {
            return 0;
        }

        $diffSeconds = now()->diffInSeconds($this->tersedia_untuk_peserta_pada, false);
        return $diffSeconds > 0 ? (int) ceil($diffSeconds / 3600) : 0;
    }

    public function pendaftaran()
    {
        return $this->belongsTo(PendaftaranPembelajaran::class, 'pendaftaran_id', 'pendaftaran_id');
    }

    public function diimportOleh()
    {
        return $this->belongsTo(Pengguna::class, 'diimport_oleh', 'pengguna_id');
    }

    public function validasiSertifikats()
    {
        return $this->hasMany(ValidasiSertifikat::class, 'sertifikat_id', 'sertifikat_id');
    }
}
