<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JawabanKuesionerPembelajaran extends Model
{
    protected $table = 'jawaban_kuesioner_pembelajaran';
    protected $primaryKey = 'jawaban_id';

    protected $guarded = [];

    public function pendaftaran()
    {
        return $this->belongsTo(PendaftaranPembelajaran::class, 'pendaftaran_id', 'pendaftaran_id');
    }

    public function kuesioner()
    {
        return $this->belongsTo(KuesionerPembelajaran::class, 'kuesioner_id', 'kuesioner_id');
    }
}

