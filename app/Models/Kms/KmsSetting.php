<?php

namespace App\Models\Kms;

use App\Models\Pengguna;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pengaturan teknis dinamis KMS (ukuran maksimal PDF, resolusi/durasi video, batas lampiran).
 */
class KmsSetting extends Model
{
    protected $table = 'kms_settings';
    protected $primaryKey = 'setting_id';

    protected $fillable = [
        'setting_key',
        'setting_value',
        'value_type',
        'description',
        'updated_by',
    ];

    public function updater(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'updated_by', 'pengguna_id');
    }

    /**
     * Mengonversi setting_value mentah sesuai value_type menjadi tipe PHP yang tepat.
     */
    public function typedValue(): mixed
    {
        return match ($this->value_type) {
            'integer' => (int) $this->setting_value,
            'boolean' => filter_var($this->setting_value, FILTER_VALIDATE_BOOLEAN),
            'json' => json_decode((string) $this->setting_value, true) ?? [],
            default => (string) $this->setting_value,
        };
    }

    /**
     * Mengambil nilai setting bertipe berdasarkan key dengan fallback default.
     */
    public static function getValue(string $key, mixed $default = null): mixed
    {
        $record = static::where('setting_key', $key)->first();

        return $record ? $record->typedValue() : $default;
    }
}
