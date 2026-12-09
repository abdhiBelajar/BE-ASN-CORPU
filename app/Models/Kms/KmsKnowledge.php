<?php

namespace App\Models\Kms;

use App\Models\Pengguna;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Entitas utama aset pengetahuan pada Knowledge Management System.
 */
class KmsKnowledge extends Model
{
    use HasUuids, SoftDeletes;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_UNDER_REVIEW = 'under_review';
    public const STATUS_REVISION_REQUESTED = 'revision_requested';
    public const STATUS_RESUBMITTED = 'resubmitted';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_SUBMITTED,
        self::STATUS_UNDER_REVIEW,
        self::STATUS_REVISION_REQUESTED,
        self::STATUS_RESUBMITTED,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_PUBLISHED,
        self::STATUS_ARCHIVED,
    ];

    public const TYPE_PDF = 'pdf';
    public const TYPE_VIDEO = 'video';
    public const TYPE_ARTICLE = 'article';
    public const TYPE_EXTERNAL_LINK = 'external_link';

    public const CONTENT_TYPES = [
        self::TYPE_PDF,
        self::TYPE_VIDEO,
        self::TYPE_ARTICLE,
        self::TYPE_EXTERNAL_LINK,
    ];

    public const VISIBILITY_PUBLIC = 'public';
    public const VISIBILITY_INTERNAL_ASN = 'internal_asn';

    protected $table = 'kms_knowledge';
    protected $primaryKey = 'knowledge_id';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'document_code',
        'contributor_id',
        'category_id',
        'title',
        'slug',
        'summary',
        'content_body',
        'content_type',
        'youtube_url',
        'youtube_video_id',
        'external_url',
        'source_reference',
        'thumbnail_path',
        'contributor_unit_kerja',
        'status',
        'visibility',
        'current_version',
        'views_count',
        'downloads_count',
        'rejection_reason',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'published_by',
        'published_at',
        'archived_by',
        'archived_at',
    ];

    protected $casts = [
        'current_version' => 'integer',
        'views_count' => 'integer',
        'downloads_count' => 'integer',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'published_at' => 'datetime',
        'archived_at' => 'datetime',
    ];

    protected $appends = [
        'thumbnail_url',
    ];

    public function getThumbnailUrlAttribute(): ?string
    {
        if (!$this->thumbnail_path) {
            return null;
        }

        if (str_starts_with($this->thumbnail_path, 'http://') || str_starts_with($this->thumbnail_path, 'https://')) {
            return $this->thumbnail_path;
        }

        return asset('storage/' . ltrim($this->thumbnail_path, '/'));
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    public function scopePublicVisible(Builder $query): Builder
    {
        return $query->published()->where('visibility', self::VISIBILITY_PUBLIC);
    }

    public function contributor(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'contributor_id', 'pengguna_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'approved_by', 'pengguna_id');
    }

    public function rejector(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'rejected_by', 'pengguna_id');
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'published_by', 'pengguna_id');
    }

    public function archiver(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'archived_by', 'pengguna_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(KmsCategory::class, 'category_id', 'category_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(
            KmsTag::class,
            'kms_knowledge_tags',
            'knowledge_id',
            'tag_id',
            'knowledge_id',
            'tag_id'
        );
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(KmsAttachment::class, 'knowledge_id', 'knowledge_id')
            ->where('attachment_type', KmsAttachment::TYPE_MATERIAL);
    }

    public function allAttachments(): HasMany
    {
        return $this->hasMany(KmsAttachment::class, 'knowledge_id', 'knowledge_id');
    }

    public function statementLetters(): HasMany
    {
        return $this->hasMany(KmsAttachment::class, 'knowledge_id', 'knowledge_id')
            ->where('attachment_type', KmsAttachment::TYPE_STATEMENT_LETTER)
            ->orderByDesc('created_at');
    }

    public function statementLetter(): HasOne
    {
        return $this->hasOne(KmsAttachment::class, 'knowledge_id', 'knowledge_id')
            ->where('attachment_type', KmsAttachment::TYPE_STATEMENT_LETTER)
            ->orderByDesc('revision_number')
            ->orderByDesc('created_at');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(KmsSubmission::class, 'knowledge_id', 'knowledge_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(KmsReview::class, 'knowledge_id', 'knowledge_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(KmsRevision::class, 'knowledge_id', 'knowledge_id');
    }

    public function activityLogs(): HasMany
    {
        return $this->hasMany(KmsActivityLog::class, 'knowledge_id', 'knowledge_id');
    }
}
