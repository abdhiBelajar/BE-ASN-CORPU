<?php

namespace App\Models\Kms;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Kategori taksonomi pengetahuan KMS (terpisah dari kategori_kursus LMS).
 */
class KmsCategory extends Model
{
    use SoftDeletes;

    protected $table = 'kms_categories';
    protected $primaryKey = 'category_id';

    protected $fillable = [
        'name',
        'slug',
        'description',
        'icon',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    public function knowledge(): HasMany
    {
        return $this->hasMany(KmsKnowledge::class, 'category_id', 'category_id');
    }
}
