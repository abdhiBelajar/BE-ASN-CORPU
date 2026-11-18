<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PenggunaPeran extends Model
{
    protected $table = 'pengguna_peran';
    protected $primaryKey = 'pengguna_peran_id';

    const CREATED_AT = 'dibuat_pada';
    const UPDATED_AT = null;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::saving(function ($peran) {
            if ($peran->peran === 'root') {
                $nip = null;
                if ($peran->relationLoaded('pengguna') && $peran->pengguna) {
                    $nip = $peran->pengguna->nip;
                } else {
                    $nip = Pengguna::where('pengguna_id', $peran->pengguna_id)->value('nip');
                }

                if (strtolower(trim((string) $nip)) !== 'root') {
                    throw new \DomainException("Pelanggaran Keamanan: Peran 'root' di tabel pivot dilindungi dan hanya dapat dialokasikan untuk akun sistem dengan NIP root.");
                }
            }
        });
    }

    public function pengguna()
    {
        return $this->belongsTo(Pengguna::class, 'pengguna_id', 'pengguna_id');
    }

    public function komunitas()
    {
        return $this->belongsTo(Komunitas::class, 'komunitas_id', 'komunitas_id');
    }
}
