<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MasterNamaKomunitas extends Model
{
    protected $table = 'master_nama_komunitas';

    protected $fillable = [
        'nama_komunitas',
        'rumpun_jabatan',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];
}
