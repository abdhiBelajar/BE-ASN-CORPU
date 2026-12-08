<?php

namespace App\Models\Kms;

use App\Models\Pengguna;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Roster ASN/Subject Matter Expert yang diberi mandat sebagai Reviewer KMS.
 */
class KmsReviewer extends Model
{
    protected $table = 'kms_reviewers';
    protected $primaryKey = 'kms_reviewer_id';

    protected $fillable = [
        'pengguna_id',
        'expertise_area',
        'is_active',
        'appointed_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function pengguna(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'pengguna_id', 'pengguna_id');
    }

    public function appointer(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'appointed_by', 'pengguna_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(KmsReview::class, 'reviewer_id', 'pengguna_id');
    }
}
