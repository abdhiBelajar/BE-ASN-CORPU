<?php

namespace App\Models\Kms;

use App\Models\Pengguna;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lampiran dokumen PDF/pendukung yang disimpan pada disk privat KMS.
 */
class KmsAttachment extends Model
{
    use HasUuids;

    public const TYPE_MATERIAL = 'material';
    public const TYPE_STATEMENT_LETTER = 'statement_letter';

    protected $table = 'kms_attachments';
    protected $primaryKey = 'attachment_id';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'knowledge_id',
        'attachment_type',
        'uploaded_by',
        'disk',
        'file_path',
        'original_name',
        'mime_type',
        'file_extension',
        'file_size_bytes',
        'sha256_checksum',
        'revision_number',
        'is_primary',
    ];

    protected $attributes = [
        'attachment_type' => self::TYPE_MATERIAL,
    ];

    protected $casts = [
        'file_size_bytes' => 'integer',
        'revision_number' => 'integer',
        'is_primary' => 'boolean',
    ];

    public function knowledge(): BelongsTo
    {
        return $this->belongsTo(KmsKnowledge::class, 'knowledge_id', 'knowledge_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'uploaded_by', 'pengguna_id');
    }
}
