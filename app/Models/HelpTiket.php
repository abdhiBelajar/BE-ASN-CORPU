<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

class HelpTiket extends Model
{
    use HasUuids;

    protected $table = 'help_tiket';
    protected $primaryKey = 'help_tiket_id';
    
    const CREATED_AT = 'dibuat_pada';
    const UPDATED_AT = null;
    
    protected $guarded = [];

    protected $casts = [
        'dibuat_pada' => 'datetime',
        'diselesaikan_pada' => 'datetime',
    ];

    public function pengguna()
    {
        return $this->belongsTo(Pengguna::class, 'pengguna_id', 'pengguna_id');
    }

    public function penangan()
    {
        return $this->belongsTo(Pengguna::class, 'ditangani_oleh_pengguna_id', 'pengguna_id');
    }
}
