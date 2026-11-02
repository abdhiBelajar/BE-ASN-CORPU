<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PendaftaranPembelajaran extends Model
{
    protected $table = 'pendaftaran_pembelajaran';
    protected $primaryKey = 'pendaftaran_id';
    
    const CREATED_AT = 'terdaftar_pada';
    const UPDATED_AT = null;
    
    protected $guarded = [];

    protected $casts = [
        'disetujui_pada' => 'datetime',
        'terdaftar_pada' => 'datetime',
        'diselesaikan_pada' => 'datetime',
    ];

    public function isDisetujui(): bool
    {
        return $this->status_persetujuan === 'disetujui' || is_null($this->status_persetujuan);
    }

    public function disetujuiOleh()
    {
        return $this->belongsTo(Pengguna::class, 'disetujui_oleh_pengguna_id', 'pengguna_id');
    }

    public function pengguna()
    {
        return $this->belongsTo(Pengguna::class, 'pengguna_id', 'pengguna_id');
    }

    public function pembelajaran()
    {
        return $this->belongsTo(Pembelajaran::class, 'pembelajaran_id', 'pembelajaran_id');
    }

    public function progresModul()
    {
        return $this->hasMany(ProgresModul::class, 'pendaftaran_id', 'pendaftaran_id');
    }

    public function progresMateri()
    {
        return $this->hasMany(ProgresMateri::class, 'pendaftaran_id', 'pendaftaran_id');
    }

    public function sertifikat()
    {
        return $this->hasOne(Sertifikat::class, 'pendaftaran_id', 'pendaftaran_id');
    }

    public function ulasan()
    {
        return $this->hasOne(UlasanPembelajaran::class, 'pendaftaran_id', 'pendaftaran_id');
    }
}
