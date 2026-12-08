<?php

namespace App\Models\Kms;

use App\Models\Pengguna;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Penugasan dan hasil evaluasi Reviewer / Subject Matter Expert terhadap pengajuan KMS.
 */
class KmsReview extends Model
{
    use HasUuids;

    public const STATUS_ASSIGNED = 'assigned';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    public const RECOMMENDATION_APPROVE = 'approve';
    public const RECOMMENDATION_REQUEST_REVISION = 'request_revision';
    public const RECOMMENDATION_REJECT = 'reject';

    protected $table = 'kms_reviews';
    protected $primaryKey = 'review_id';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'submission_id',
        'knowledge_id',
        'reviewer_id',
        'assigned_by',
        'status',
        'recommendation',
        'evaluation_scores',
        'notes',
        'assigned_at',
        'started_at',
        'reviewed_at',
    ];

    protected $casts = [
        'evaluation_scores' => 'array',
        'assigned_at' => 'datetime',
        'started_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    public function submission(): BelongsTo
    {
        return $this->belongsTo(KmsSubmission::class, 'submission_id', 'submission_id');
    }

    public function knowledge(): BelongsTo
    {
        return $this->belongsTo(KmsKnowledge::class, 'knowledge_id', 'knowledge_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'reviewer_id', 'pengguna_id');
    }

    public function assigner(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'assigned_by', 'pengguna_id');
    }
}
