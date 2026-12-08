<?php

namespace App\Http\Controllers\Api\Kms;

use App\Http\Controllers\Controller;
use App\Models\Kms\KmsGuideline;
use App\Models\Kms\KmsSetting;
use App\Services\Kms\KmsGuidelineService;
use App\Services\Kms\KmsWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pengelolaan 4 bagian Panduan Konten dan parameter teknis dinamis KMS oleh Admin BKPSDM.
 */
class AdminGuidelineController extends Controller
{
    public function __construct(
        protected KmsGuidelineService $guidelines,
        protected KmsWorkflowService $workflow,
    ) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'message' => 'Daftar panduan dan konfigurasi KMS berhasil diambil.',
            'data' => [
                'guidelines' => KmsGuideline::query()->orderBy('sort_order')->get(),
                'settings' => KmsSetting::query()->orderBy('setting_key')->get()->map(fn (KmsSetting $s) => [
                    'setting_id' => $s->setting_id,
                    'setting_key' => $s->setting_key,
                    'setting_value' => $s->setting_value,
                    'typed_value' => $s->typedValue(),
                    'value_type' => $s->value_type,
                    'description' => $s->description,
                ]),
            ],
        ]);
    }

    public function updateGuideline(Request $request, string $sectionKey): JsonResponse
    {
        if (!in_array($sectionKey, KmsGuideline::SECTIONS, true)) {
            return response()->json(['message' => 'Kunci bagian panduan tidak valid.'], 404);
        }

        $validated = $request->validate([
            'title' => 'required|string|min:3|max:180',
            'subtitle' => 'nullable|string|max:255',
            'content_body' => 'required|string|min:10',
            'checklist_items' => 'nullable|array',
            'checklist_items.*' => 'string|max:500',
            'is_active' => 'nullable|boolean',
        ]);

        $updated = $this->guidelines->updateGuideline($sectionKey, $validated, $request->user()->pengguna_id);

        $this->workflow->recordLog(
            knowledge: null,
            actor: $request->user(),
            actorRole: 'admin_bkpsdm',
            action: 'GUIDELINE_UPDATED',
            fromStatus: null,
            toStatus: null,
            description: "Memperbarui panduan konten bagian '{$sectionKey}'.",
            newValues: ['section_key' => $sectionKey, 'title' => $updated->title],
            forwardToSystemAudit: true
        );

        return response()->json([
            'message' => 'Panduan konten berhasil diperbarui.',
            'data' => $updated,
        ]);
    }

    public function settings(): JsonResponse
    {
        return response()->json([
            'message' => 'Pengaturan teknis KMS berhasil diambil.',
            'data' => $this->guidelines->getAllTypedSettings(),
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'settings' => 'required|array',
            'settings.pdf_max_size_kb' => 'sometimes|integer|min:512|max:102400',
            'settings.pdf_allowed_extensions' => 'sometimes|array|min:1',
            'settings.pdf_allowed_extensions.*' => 'in:pdf',
            'settings.video_min_duration_minutes' => 'sometimes|integer|min:1|max:60',
            'settings.video_max_duration_minutes' => 'sometimes|integer|min:2|max:300',
            'settings.video_min_resolution' => 'sometimes|string|max:60',
            'settings.video_aspect_ratio' => 'sometimes|string|max:20',
            'settings.video_allowed_hosts' => 'sometimes|array|min:1',
            'settings.video_allowed_hosts.*' => 'string|max:120',
            'settings.max_attachments_per_knowledge' => 'sometimes|integer|min:1|max:20',
            'settings.thumbnail_max_size_kb' => 'sometimes|integer|min:256|max:10240',
        ]);

        $updated = $this->guidelines->updateSettings($validated['settings'], $request->user()->pengguna_id);

        $this->workflow->recordLog(
            knowledge: null,
            actor: $request->user(),
            actorRole: 'admin_bkpsdm',
            action: 'SETTINGS_UPDATED',
            fromStatus: null,
            toStatus: null,
            description: 'Memperbarui konfigurasi standar teknis panduan KMS.',
            newValues: $validated['settings'],
            forwardToSystemAudit: true
        );

        return response()->json([
            'message' => 'Pengaturan standar teknis KMS berhasil disimpan.',
            'data' => $updated,
        ]);
    }
}
