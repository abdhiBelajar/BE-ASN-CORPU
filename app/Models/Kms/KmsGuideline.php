<?php

namespace App\Models\Kms;

use App\Models\Pengguna;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Konten Panduan Kontribusi dan Pengelolaan KMS (4 bagian utama).
 */
class KmsGuideline extends Model
{
    public const SECTION_GENERAL = 'general';
    public const SECTION_CONTENT_QUALITY = 'content_quality';
    public const SECTION_VIDEO_GUIDE = 'video_guide';
    public const SECTION_PDF_GUIDE = 'pdf_guide';

    public const SECTIONS = [
        self::SECTION_GENERAL,
        self::SECTION_CONTENT_QUALITY,
        self::SECTION_VIDEO_GUIDE,
        self::SECTION_PDF_GUIDE,
    ];

    protected $table = 'kms_guidelines';
    protected $primaryKey = 'guideline_id';

    protected $fillable = [
        'section_key',
        'title',
        'subtitle',
        'content_body',
        'checklist_items',
        'sort_order',
        'is_active',
        'updated_by',
    ];

    protected $casts = [
        'checklist_items' => 'array',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    public function updater(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'updated_by', 'pengguna_id');
    }
}
