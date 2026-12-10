<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BackupSertifikatTte extends Model
{
    protected $table = 'tb_backup_sertifikat_tte';
    protected $primaryKey = 'backup_tte_id';

    public const CREATED_AT = 'dibuat_pada';
    public const UPDATED_AT = null;

    public const STATUS_BERJALAN = 'berjalan';
    public const STATUS_SUKSES = 'sukses';
    public const STATUS_GAGAL = 'gagal';

    public const CAKUPAN_SEMUA = 'semua';
    public const CAKUPAN_PEMBELAJARAN = 'pembelajaran';
    public const CAKUPAN_KOMUNITAS = 'komunitas';
    public const CAKUPAN_RENTANG_TANGGAL = 'rentang_tanggal';

    protected $guarded = ['backup_tte_id'];

    protected $casts = [
        'ukuran_bytes' => 'integer',
        'filter_pembelajaran_id' => 'integer',
        'filter_komunitas_id' => 'integer',
        'filter_tanggal_mulai' => 'date:Y-m-d',
        'filter_tanggal_selesai' => 'date:Y-m-d',
        'total_sertifikat_terdata' => 'integer',
        'total_berkas_dikemas' => 'integer',
        'total_berkas_hilang' => 'integer',
        'total_hash_mismatch' => 'integer',
        'ringkasan_json' => 'array',
        'terakhir_diverifikasi_pada' => 'datetime',
        'dibuat_pada' => 'datetime',
    ];

    public function dibuatOleh(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'dibuat_oleh_pengguna_id', 'pengguna_id');
    }

    public function pembelajaran(): BelongsTo
    {
        return $this->belongsTo(Pembelajaran::class, 'filter_pembelajaran_id', 'pembelajaran_id')->withTrashed();
    }

    public function komunitas(): BelongsTo
    {
        return $this->belongsTo(Komunitas::class, 'filter_komunitas_id', 'komunitas_id')->withTrashed();
    }
}
