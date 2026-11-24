<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * App\Models\Komunitas
 *
 * @method static Builder|Komunitas aktif()
 * @method static Builder|Komunitas menungguPersetujuan()
 * @method static Builder|Komunitas umum()
 */
class Komunitas extends Model
{
    use SoftDeletes;

    protected $table = 'komunitas';

    protected $primaryKey = 'komunitas_id';

    public const CREATED_AT = 'dibuat_pada';

    public const UPDATED_AT = 'diperbarui_pada';

    public const RUMPUN_UMUM = 'UMUM';

    protected $guarded = [];

    protected $casts = [
        'disetujui_pada' => 'datetime',
        'jumlah_anggota' => 'integer',
        'memerlukan_tte' => 'boolean',
    ];

    protected $appends = ['thumbnail_url'];

    public static ?int $umumIdCache = null;

    public function isUmum(): bool
    {
        return $this->rumpun_jabatan === self::RUMPUN_UMUM;
    }

    public function scopeUmum($query)
    {
        return $query->where('rumpun_jabatan', self::RUMPUN_UMUM);
    }

    public static function resetUmumIdCache(): void
    {
        static::$umumIdCache = null;
    }

    /** ID Komunitas Umum (di-cache per request; null jika belum di-seed). */
    public static function umumId(): ?int
    {
        if (app()->environment('testing')) {
            $val = static::query()->where('rumpun_jabatan', self::RUMPUN_UMUM)->value('komunitas_id');

            return $val ? (int) $val : null;
        }

        if (static::$umumIdCache === null) {
            $cache = static::query()->where('rumpun_jabatan', self::RUMPUN_UMUM)->value('komunitas_id');
            static::$umumIdCache = $cache ? (int) $cache : 0;
        }

        return static::$umumIdCache > 0 ? static::$umumIdCache : null;
    }

    public function getThumbnailUrlAttribute(): string
    {
        if (! empty($this->attributes['thumbnail'])) {
            if (filter_var($this->attributes['thumbnail'], FILTER_VALIDATE_URL)) {
                return $this->attributes['thumbnail'];
            }

            return asset('storage/'.$this->attributes['thumbnail']);
        }

        return 'https://images.unsplash.com/photo-1522071820081-009f0129c71c?q=80&w=2070&auto=format&fit=crop';
    }

    public function scopeAktif($query)
    {
        return $query->where('status', 'aktif');
    }

    public function scopeMenungguPersetujuan($query)
    {
        return $query->where('status', 'menunggu_persetujuan');
    }

    public function pembuat(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'dibuat_oleh_pengguna_id', 'pengguna_id');
    }

    public function disetujuiOleh(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'disetujui_oleh_pengguna_id', 'pengguna_id');
    }

    public function pembelajaran(): HasMany
    {
        return $this->hasMany(Pembelajaran::class, 'komunitas_id', 'komunitas_id');
    }

    public function adminKomunitas(): HasMany
    {
        return $this->hasMany(AdminKomunitas::class, 'komunitas_id', 'komunitas_id');
    }

    public function anggota(): BelongsToMany
    {
        return $this->belongsToMany(Pengguna::class, 'komunitas_pengguna', 'komunitas_id', 'pengguna_id')
            ->withPivot('bergabung_pada');
    }

    /** Alias untuk relasi anggota */
    public function pengguna(): BelongsToMany
    {
        return $this->anggota();
    }
}
