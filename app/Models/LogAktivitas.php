<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LogAktivitas extends Model
{
    protected $table = 'tb_log_aktivitas';
    protected $primaryKey = 'log_id';

    // Model log bersifat immutable, tidak menggunakan updated_at
    const CREATED_AT = 'dibuat_pada';
    const UPDATED_AT = null;

    protected $guarded = ['log_id'];

    protected $casts = [
        'old_data' => 'array',
        'new_data' => 'array',
        'dibuat_pada' => 'datetime',
    ];

    /**
     * Relasi ke Pengguna
     */
    public function pengguna(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'pengguna_id', 'pengguna_id');
    }

    /**
     * Scope filter pencarian multi-kriteria untuk Admin BKPSDM
     */
    public function scopeFilter($query, array $filters)
    {
        $query->when($filters['search'] ?? null, function ($q, $search) {
            $search = trim($search);
            $q->where(function ($sub) use ($search) {
                $sub->where('nama_pengguna', 'like', "%{$search}%")
                    ->orWhere('nip', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('ip_address', 'like', "%{$search}%")
                    ->orWhere('module', 'like', "%{$search}%");
            });
        });

        $query->when($filters['module'] ?? null, function ($q, $module) {
            $q->where('module', $module);
        });

        $query->when($filters['action'] ?? null, function ($q, $action) {
            $q->where('action', $action);
        });

        $query->when($filters['status'] ?? null, function ($q, $status) {
            $q->where('status', $status);
        });

        $query->when($filters['severity'] ?? null, function ($q, $severity) {
            $q->where('severity', $severity);
        });

        $query->when($filters['peran'] ?? null, function ($q, $peran) {
            $q->where('peran', $peran);
        });

        $query->when($filters['kode_ukerja'] ?? null, function ($q, $kodeUkerja) {
            $q->where('kode_ukerja', $kodeUkerja);
        });

        // Filter Rentang Tanggal
        $query->when($filters['tanggal_mulai'] ?? null, function ($q, $tanggalMulai) {
            $q->whereDate('dibuat_pada', '>=', $tanggalMulai);
        });

        $query->when($filters['tanggal_selesai'] ?? null, function ($q, $tanggalSelesai) {
            $q->whereDate('dibuat_pada', '<=', $tanggalSelesai);
        });
    }
}
