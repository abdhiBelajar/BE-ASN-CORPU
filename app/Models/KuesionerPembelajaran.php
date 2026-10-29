<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class KuesionerPembelajaran extends Model
{
    protected $table = 'kuesioner_pembelajaran';
    protected $primaryKey = 'kuesioner_id';

    protected $guarded = [];

    protected $casts = [
        'opsi_jawaban' => 'array',
        'apakah_wajib' => 'boolean',
    ];

    public function pembelajaran()
    {
        return $this->belongsTo(Pembelajaran::class, 'pembelajaran_id', 'pembelajaran_id');
    }

    public function jawaban()
    {
        return $this->hasMany(JawabanKuesionerPembelajaran::class, 'kuesioner_id', 'kuesioner_id');
    }
}

