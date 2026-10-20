<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BackupDatabase extends Model
{
    protected $table = 'tb_backup_database';
    protected $primaryKey = 'backup_id';

    const CREATED_AT = 'dibuat_pada';
    const UPDATED_AT = null;

    protected $guarded = ['backup_id'];

    protected $casts = [
        'ukuran_bytes' => 'integer',
        'dibuat_pada' => 'datetime',
    ];

    /**
     * Relasi ke Pengguna pembuat backup
     */
    public function dibuatOleh(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'dibuat_oleh_pengguna_id', 'pengguna_id');
    }
}
