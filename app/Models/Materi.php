<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Materi extends Model
{
    protected $table = 'materi';
    protected $primaryKey = 'materi_id';
    
    const CREATED_AT = 'dibuat_pada';
    const UPDATED_AT = null;
    
    protected $guarded = [];

    protected $casts = [
        'durasi_menit' => 'integer',
        'gunakan_tombol_selesai' => 'boolean',
        'waktu_muncul_tombol_menit' => 'integer',
        'apakah_wajib' => 'boolean',
        'urutan' => 'integer',
    ];

    public function modul()
    {
        return $this->belongsTo(Modul::class, 'modul_id', 'modul_id');
    }

    public function progresMateri()
    {
        return $this->hasMany(ProgresMateri::class, 'materi_id', 'materi_id');
    }

    public function preTest()
    {
        return $this->hasOne(Kuis::class, 'materi_id', 'materi_id')->where('tipe_kuis', 'pre_test');
    }

    public function setTautanAtauBerkasAttribute($value)
    {
        $clean = trim((string) $value);
        if ($clean === '/storage/' || $clean === '/storage' || $clean === '') {
            $this->attributes['tautan_atau_berkas'] = null;
        } else {
            $this->attributes['tautan_atau_berkas'] = $clean;
        }
    }

    public function getTautanAtauBerkasAttribute($value)
    {
        $clean = trim((string) $value);
        if ($clean === '/storage/' || $clean === '/storage' || $clean === '') {
            return null;
        }
        return $value;
    }
}
