<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ApiClient extends Model
{
    use SoftDeletes;

    protected $table = 'tb_api_clients';
    protected $primaryKey = 'client_id';

    public const CREATED_AT = 'dibuat_pada';
    public const UPDATED_AT = 'diperbarui_pada';

    public const STATUS_AKTIF = 'aktif';
    public const STATUS_NONAKTIF = 'nonaktif';
    public const TOKEN_PREFIX = 'corpu_app_';

    protected $fillable = [
        'nama_aplikasi',
        'kode_aplikasi',
        'instansi_pemilik',
        'pic_nama',
        'pic_kontak',
        'deskripsi',
        'token_hash',
        'token_prefix',
        'scopes',
        'status',
        'terakhir_digunakan_pada',
        'dibuat_oleh_pengguna_id',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected $casts = [
        'scopes' => 'array',
        'terakhir_digunakan_pada' => 'datetime',
        'dibuat_pada' => 'datetime',
        'diperbarui_pada' => 'datetime',
    ];

    public function dibuatOleh(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'dibuat_oleh_pengguna_id', 'pengguna_id');
    }

    /**
     * Generate pasangan plaintext token, SHA-256 hash, dan prefix visual.
     *
     * @return array{plain: string, hash: string, prefix: string}
     */
    public static function generateTokenPair(): array
    {
        $plain = self::TOKEN_PREFIX . bin2hex(random_bytes(24));

        return [
            'plain' => $plain,
            'hash' => self::hashToken($plain),
            'prefix' => substr($plain, 0, 16),
        ];
    }

    public static function hashToken(string $plainToken): string
    {
        return hash('sha256', $plainToken);
    }

    /**
     * Daftar key scope resmi dari config/api_scopes.php.
     *
     * @return list<string>
     */
    public static function availableScopes(): array
    {
        return array_keys(config('api_scopes', []));
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_AKTIF;
    }

    public function hasScope(string $scope): bool
    {
        $scopes = is_array($this->scopes) ? $this->scopes : [];

        return in_array($scope, $scopes, true);
    }

    /**
     * @param  array<int, string>  $scopes
     */
    public function hasAnyScope(array $scopes): bool
    {
        if (empty($scopes)) {
            return true;
        }

        foreach ($scopes as $scope) {
            if ($this->hasScope((string) $scope)) {
                return true;
            }
        }

        return false;
    }
}
