<?php

namespace App\Models\Kms;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Tag kata kunci untuk pencarian dan pengelompokan pengetahuan KMS.
 */
class KmsTag extends Model
{
    protected $table = 'kms_tags';
    protected $primaryKey = 'tag_id';

    protected $fillable = [
        'name',
        'slug',
    ];

    public function knowledge(): BelongsToMany
    {
        return $this->belongsToMany(
            KmsKnowledge::class,
            'kms_knowledge_tags',
            'tag_id',
            'knowledge_id',
            'tag_id',
            'knowledge_id'
        );
    }
}
