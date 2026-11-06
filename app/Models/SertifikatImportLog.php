<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

class SertifikatImportLog extends Model
{
    use HasUuids;

    protected $table = 'sertifikat_import_logs';
    protected $primaryKey = 'import_id';
    public $incrementing = false;
    protected $keyType = 'string';

    const CREATED_AT = 'dibuat_pada';
    const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = [
        'detail_hasil_json' => 'array',
        'total_file_ditemukan' => 'integer',
        'total_berhasil' => 'integer',
        'total_gagal' => 'integer',
        'dibuat_pada' => 'datetime',
        'selesai_pada' => 'datetime',
    ];

    public function pembelajaran()
    {
        return $this->belongsTo(Pembelajaran::class, 'pembelajaran_id', 'pembelajaran_id');
    }

    public function diunggahOleh()
    {
        return $this->belongsTo(Pengguna::class, 'diunggah_oleh', 'pengguna_id');
    }
}

