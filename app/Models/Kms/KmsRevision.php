<?php

namespace App\Models\Kms;

use App\Models\Pengguna;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Snapshot versi immutable yang dibekukan saat submit maupun resubmit pengetahuan.
 */
class KmsRevision extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'kms_revisions';
    protected $primaryKey = 'revision_id';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'knowledge_id',
        'created_by',
        'version_number',
        'title_snapshot',
        'summary_snapshot',
        'content_body_snapshot',
        'metadata_snapshot',
        'revision_summary',
        'created_at',
    ];

    protected $casts = [
        'version_number' => 'integer',
        'metadata_snapshot' => 'array',
        'created_at' => 'datetime',
    ];

    public function knowledge(): BelongsTo
    {
        return $this->belongsTo(KmsKnowledge::class, 'knowledge_id', 'knowledge_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'created_by', 'pengguna_id');
    }
}
