<?php

namespace App\Models\Kms;

use App\Models\Pengguna;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Audit trail append-only untuk seluruh perubahan status dan tata kelola KMS.
 */
class KmsActivityLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'kms_activity_logs';
    protected $primaryKey = 'log_id';

    protected $fillable = [
        'knowledge_id',
        'actor_id',
        'actor_role',
        'action',
        'from_status',
        'to_status',
        'description',
        'old_values',
        'new_values',
        'ip_address',
        'user_agent',
        'created_at',
    ];

    protected $casts = [
        'old_values' => 'array',
        'new_values' => 'array',
        'created_at' => 'datetime',
    ];

    public function knowledge(): BelongsTo
    {
        return $this->belongsTo(KmsKnowledge::class, 'knowledge_id', 'knowledge_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'actor_id', 'pengguna_id');
    }
}
