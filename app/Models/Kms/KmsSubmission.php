<?php

namespace App\Models\Kms;

use App\Models\Pengguna;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Siklus pengajuan pengetahuan agar riwayat pengajuan dan revisi tetap terpisah.
 */
class KmsSubmission extends Model
{
    use HasUuids;

    protected $table = 'kms_submissions';
    protected $primaryKey = 'submission_id';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'knowledge_id',
        'submitted_by',
        'submission_cycle',
        'revision_number',
        'status',
        'contributor_notes',
        'admin_notes',
        'triaged_by',
        'triaged_at',
        'decided_by',
        'decided_at',
    ];

    protected $casts = [
        'submission_cycle' => 'integer',
        'revision_number' => 'integer',
        'triaged_at' => 'datetime',
        'decided_at' => 'datetime',
    ];

    public function knowledge(): BelongsTo
    {
        return $this->belongsTo(KmsKnowledge::class, 'knowledge_id', 'knowledge_id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'submitted_by', 'pengguna_id');
    }

    public function triager(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'triaged_by', 'pengguna_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'decided_by', 'pengguna_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(KmsReview::class, 'submission_id', 'submission_id');
    }
}
