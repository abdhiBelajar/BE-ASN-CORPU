<?php

namespace App\Http\Controllers\Api\Kms;

use App\Http\Controllers\Controller;
use App\Models\Kms\KmsAttachment;
use App\Models\Kms\KmsKnowledge;
use App\Models\Kms\KmsReviewer;
use App\Services\Kms\KmsAttachmentService;
use App\Services\Kms\KmsWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/**
 * Endpoint kontributor ASN: kelola draft, unggah PDF, ajukan, dan perbaiki revisi.
 */
class ContributorKnowledgeController extends Controller
{
    public function __construct(
        protected KmsWorkflowService $workflow,
        protected KmsAttachmentService $attachmentService,
    ) {}

    public function capabilities(Request $request): JsonResponse
    {
        $user = $request->user();
        $roles = $user->roles_list;

        $reviewerProfile = KmsReviewer::query()
            ->where('pengguna_id', $user->pengguna_id)
            ->where('is_active', true)
            ->first();

        return response()->json([
            'message' => 'Kapabilitas KMS pengguna berhasil dimuat.',
            'data' => [
                'pengguna_id' => $user->pengguna_id,
                'nama_lengkap' => $user->nama_lengkap,
                'unit_kerja' => $user->unit_kerja,
                'roles' => $roles,
                'can_contribute' => $user->status === 'aktif' && $user->adalahAdminKomunitas(),
                'is_reviewer' => (bool) $reviewerProfile,
                'reviewer_expertise' => $reviewerProfile?->expertise_area,
                'is_admin_bkpsdm' => in_array('admin_bkpsdm', $roles, true),
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!Gate::forUser($user)->allows('create', KmsKnowledge::class)) {
            return response()->json([
                'message' => 'Hanya pengguna dengan peran Admin Komunitas yang dapat membuat atau mengajukan pengetahuan KMS.',
            ], 403);
        }

        $query = KmsKnowledge::query()
            ->where('contributor_id', $user->pengguna_id)
            ->with([
                'category:category_id,name,slug',
                'tags:tag_id,name,slug',
                'attachments',
                'statementLetter',
                'submissions' => fn ($q) => $q->orderByDesc('submission_cycle'),
            ]);

        if ($status = trim((string) $request->query('status', ''))) {
            if (in_array($status, KmsKnowledge::STATUSES, true)) {
                $query->where('status', $status);
            }
        }

        if ($search = trim((string) $request->query('q', ''))) {
            $like = '%' . $search . '%';
            $query->where(function ($q) use ($like) {
                $q->where('title', 'like', $like)
                    ->orWhere('document_code', 'like', $like);
            });
        }

        $perPage = max(5, min(50, (int) $request->query('per_page', 12)));
        $paginated = $query->orderByDesc('updated_at')->paginate($perPage);

        return response()->json([
            'message' => 'Daftar kontribusi Anda berhasil diambil.',
            'data' => $paginated->items(),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'from' => $paginated->firstItem(),
                'to' => $paginated->lastItem(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (!Gate::forUser($request->user())->allows('create', KmsKnowledge::class)) {
            return response()->json([
                'message' => 'Hanya pengguna dengan peran Admin Komunitas yang dapat membuat atau mengajukan pengetahuan KMS.',
            ], 403);
        }

        $validated = $request->validate([
            'title' => 'required|string|min:8|max:255',
            'summary' => 'required|string|min:20|max:2000',
            'category_id' => 'required|integer|exists:kms_categories,category_id',
            'content_type' => 'required|in:pdf,video,article,external_link',
            'visibility' => 'nullable|in:public,internal_asn',
            'content_body' => 'nullable|string',
            'youtube_url' => 'nullable|string|max:500',
            'external_url' => 'nullable|string|max:500',
            'source_reference' => 'nullable|string|max:2000',
            'tags' => 'nullable|array|max:10',
            'tags.*' => 'string|max:60',
            'pdf_file' => 'nullable|file',
            'statement_letter' => 'nullable|file',
            'surat_pernyataan' => 'nullable|file',
            'thumbnail' => 'nullable|image|mimes:jpg,jpeg,png,webp',
        ], [
            'title.required' => 'Judul pengetahuan wajib diisi.',
            'title.min' => 'Judul pengetahuan minimal 8 karakter.',
            'summary.required' => 'Deskripsi singkat wajib diisi.',
            'summary.min' => 'Deskripsi singkat minimal 20 karakter.',
            'category_id.required' => 'Kategori wajib dipilih.',
        ]);

        if ($request->hasFile('thumbnail')) {
            $validated['thumbnail_path'] = $this->attachmentService->storeThumbnail($request->file('thumbnail'));
        }

        $knowledge = $this->workflow->createDraft($request->user(), $validated);

        if ($request->hasFile('pdf_file')) {
            $this->attachmentService->validateAndStorePdf(
                $request->file('pdf_file'),
                $knowledge,
                $request->user(),
                true
            );
            $knowledge->load('attachments');
        }

        $statementFile = $request->file('statement_letter') ?: $request->file('surat_pernyataan');
        if ($statementFile) {
            $this->attachmentService->validateAndStoreStatementLetter(
                $statementFile,
                $knowledge,
                $request->user()
            );
            $knowledge->load('statementLetter');
        }

        return response()->json([
            'message' => 'Draft pengetahuan berhasil disimpan.',
            'data' => $knowledge,
        ], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $knowledge = KmsKnowledge::query()
            ->with([
                'category',
                'tags',
                'attachments',
                'statementLetter',
                'contributor:pengguna_id,nama_lengkap,jabatan,unit_kerja',
                'submissions.reviews.reviewer:pengguna_id,nama_lengkap',
                'revisions' => fn ($q) => $q->orderByDesc('version_number'),
                'activityLogs' => fn ($q) => $q->with('actor:pengguna_id,nama_lengkap')->orderByDesc('created_at'),
            ])
            ->find($id);

        if (!$knowledge) {
            return response()->json(['message' => 'Pengetahuan tidak ditemukan.'], 404);
        }

        if (!Gate::forUser($request->user())->allows('update', $knowledge)) {
            return response()->json(['message' => 'Anda tidak berhak mengakses draft kontribusi ini.'], 403);
        }

        return response()->json([
            'message' => 'Detail kontribusi berhasil diambil.',
            'data' => $knowledge,
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $knowledge = KmsKnowledge::query()->find($id);
        if (!$knowledge) {
            return response()->json(['message' => 'Pengetahuan tidak ditemukan.'], 404);
        }

        if (!Gate::forUser($request->user())->allows('update', $knowledge)) {
            return response()->json(['message' => 'Anda tidak berhak mengubah pengetahuan ini.'], 403);
        }

        $validated = $request->validate([
            'title' => 'sometimes|string|min:8|max:255',
            'summary' => 'sometimes|string|min:20|max:2000',
            'category_id' => 'sometimes|integer|exists:kms_categories,category_id',
            'content_type' => 'sometimes|in:pdf,video,article,external_link',
            'visibility' => 'sometimes|in:public,internal_asn',
            'content_body' => 'nullable|string',
            'youtube_url' => 'nullable|string|max:500',
            'external_url' => 'nullable|string|max:500',
            'source_reference' => 'nullable|string|max:2000',
            'tags' => 'nullable|array|max:10',
            'tags.*' => 'string|max:60',
            'pdf_file' => 'nullable|file',
            'statement_letter' => 'nullable|file',
            'surat_pernyataan' => 'nullable|file',
            'thumbnail' => 'nullable|image|mimes:jpg,jpeg,png,webp',
            'remove_thumbnail' => 'nullable|boolean',
        ]);

        if ($request->hasFile('thumbnail')) {
            $oldThumb = $knowledge->thumbnail_path;
            $validated['thumbnail_path'] = $this->attachmentService->storeThumbnail($request->file('thumbnail'));
            if ($oldThumb && Storage::disk('public')->exists($oldThumb)) {
                Storage::disk('public')->delete($oldThumb);
            }
        } elseif ($request->boolean('remove_thumbnail') && $knowledge->thumbnail_path) {
            if (Storage::disk('public')->exists($knowledge->thumbnail_path)) {
                Storage::disk('public')->delete($knowledge->thumbnail_path);
            }
            $validated['thumbnail_path'] = null;
        }

        $wasPostSubmission = !in_array($knowledge->status, [
            KmsKnowledge::STATUS_DRAFT,
            KmsKnowledge::STATUS_REVISION_REQUESTED,
        ], true);

        $updated = $this->workflow->updateEditable($knowledge, $request->user(), $validated);

        if ($request->hasFile('pdf_file')) {
            $this->attachmentService->validateAndStorePdf(
                $request->file('pdf_file'),
                $updated,
                $request->user(),
                $updated->attachments()->where('is_primary', true)->doesntExist()
            );
            $updated->load('attachments');
        }

        $statementFile = $request->file('statement_letter') ?: $request->file('surat_pernyataan');
        if ($statementFile) {
            $this->attachmentService->validateAndStoreStatementLetter(
                $statementFile,
                $updated,
                $request->user()
            );
            $updated->load('statementLetter');
        }

        return response()->json([
            'message' => $wasPostSubmission
                ? 'Perubahan disimpan sebagai draft. Silakan ajukan ulang agar divalidasi kembali oleh Admin BKPSDM.'
                : 'Perubahan pengetahuan berhasil disimpan.',
            'requires_resubmission' => $wasPostSubmission,
            'data' => $updated,
        ]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $knowledge = KmsKnowledge::query()->find($id);
        if (!$knowledge) {
            return response()->json(['message' => 'Pengetahuan tidak ditemukan.'], 404);
        }

        if (!Gate::forUser($request->user())->allows('delete', $knowledge)) {
            return response()->json(['message' => 'Anda tidak berhak menghapus pengetahuan ini.'], 403);
        }

        $this->workflow->deleteByContributor($knowledge, $request->user(), $this->attachmentService);

        return response()->json(['message' => 'Pengetahuan berhasil dihapus.']);
    }

    public function uploadAttachment(Request $request, string $id): JsonResponse
    {
        $knowledge = KmsKnowledge::query()->find($id);
        if (!$knowledge) {
            return response()->json(['message' => 'Pengetahuan tidak ditemukan.'], 404);
        }

        if (!Gate::forUser($request->user())->allows('update', $knowledge)) {
            return response()->json(['message' => 'Anda tidak berhak mengunggah lampiran ke pengetahuan ini.'], 403);
        }

        $request->validate([
            'file' => 'required|file',
            'is_primary' => 'nullable|boolean',
        ]);

        $knowledge = $this->workflow->resetToDraftIfPostSubmission(
            $knowledge,
            $request->user(),
            "Mengunggah lampiran PDF baru pada \"{$knowledge->title}\", status dikembalikan ke draft untuk validasi ulang Admin BKPSDM."
        );

        $attachment = $this->attachmentService->validateAndStorePdf(
            $request->file('file'),
            $knowledge,
            $request->user(),
            $request->boolean('is_primary', $knowledge->attachments()->count() === 0)
        );

        return response()->json([
            'message' => 'Lampiran PDF berhasil diunggah.',
            'data' => $attachment,
        ], 201);
    }

    public function uploadStatementLetter(Request $request, string $id): JsonResponse
    {
        $knowledge = KmsKnowledge::query()->find($id);
        if (!$knowledge) {
            return response()->json(['message' => 'Pengetahuan tidak ditemukan.'], 404);
        }

        if (!Gate::forUser($request->user())->allows('update', $knowledge)) {
            return response()->json(['message' => 'Anda tidak berhak mengunggah Surat Pernyataan untuk pengetahuan ini.'], 403);
        }

        $request->validate([
            'file' => 'required_without_all:statement_letter,surat_pernyataan|file',
            'statement_letter' => 'required_without_all:file,surat_pernyataan|file',
            'surat_pernyataan' => 'required_without_all:file,statement_letter|file',
        ], [
            'file.required_without_all' => 'Berkas Surat Pernyataan (PDF) wajib diunggah.',
        ]);

        $uploadedFile = $request->file('file') ?: $request->file('statement_letter') ?: $request->file('surat_pernyataan');

        $knowledge = $this->workflow->resetToDraftIfPostSubmission(
            $knowledge,
            $request->user(),
            "Memperbarui Surat Pernyataan pada \"{$knowledge->title}\", status dikembalikan ke draft untuk validasi ulang Admin BKPSDM."
        );

        $attachment = $this->attachmentService->validateAndStoreStatementLetter(
            $uploadedFile,
            $knowledge,
            $request->user()
        );

        return response()->json([
            'message' => 'Surat Pernyataan berhasil diunggah.',
            'data' => $attachment,
        ], 201);
    }

    public function deleteAttachment(Request $request, string $attachmentId): JsonResponse
    {
        $attachment = KmsAttachment::query()->with('knowledge')->find($attachmentId);
        if (!$attachment || !$attachment->knowledge) {
            return response()->json(['message' => 'Lampiran tidak ditemukan.'], 404);
        }

        $knowledge = $attachment->knowledge;
        if (!Gate::forUser($request->user())->allows('update', $knowledge)) {
            return response()->json(['message' => 'Anda tidak berhak menghapus lampiran ini.'], 403);
        }

        if ($attachment->revision_number < $knowledge->current_version) {
            return response()->json(['message' => 'Lampiran dari versi pengajuan sebelumnya tidak boleh dihapus.'], 409);
        }

        $this->workflow->resetToDraftIfPostSubmission(
            $knowledge,
            $request->user(),
            "Menghapus lampiran pada \"{$knowledge->title}\", status dikembalikan ke draft untuk validasi ulang Admin BKPSDM."
        );

        $this->attachmentService->deleteAttachment($attachment);

        return response()->json(['message' => 'Lampiran berhasil dihapus.']);
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        $knowledge = KmsKnowledge::query()->find($id);
        if (!$knowledge) {
            return response()->json(['message' => 'Pengetahuan tidak ditemukan.'], 404);
        }

        if (!Gate::forUser($request->user())->allows('submit', $knowledge)) {
            return response()->json(['message' => 'Anda tidak berhak mengajukan pengetahuan ini.'], 403);
        }

        $validated = $request->validate([
            'contributor_notes' => 'nullable|string|max:2000',
            'statement_letter' => 'nullable|file',
            'surat_pernyataan' => 'nullable|file',
        ]);

        $statementFile = $request->file('statement_letter') ?: $request->file('surat_pernyataan');
        if ($statementFile && $knowledge->status === KmsKnowledge::STATUS_DRAFT) {
            $this->attachmentService->validateAndStoreStatementLetter(
                $statementFile,
                $knowledge,
                $request->user()
            );
        }

        $submission = $this->workflow->submit($knowledge, $request->user(), $validated['contributor_notes'] ?? null);

        return response()->json([
            'message' => 'Pengetahuan berhasil diajukan ke Admin BKPSDM.',
            'data' => $submission,
        ]);
    }

    public function resubmit(Request $request, string $id): JsonResponse
    {
        $knowledge = KmsKnowledge::query()->find($id);
        if (!$knowledge) {
            return response()->json(['message' => 'Pengetahuan tidak ditemukan.'], 404);
        }

        if (!Gate::forUser($request->user())->allows('submit', $knowledge)) {
            return response()->json(['message' => 'Anda tidak berhak mengajukan ulang pengetahuan ini.'], 403);
        }

        $validated = $request->validate([
            'revision_summary' => 'required|string|min:10|max:2000',
            'contributor_notes' => 'nullable|string|max:2000',
            'statement_letter' => 'nullable|file',
            'surat_pernyataan' => 'nullable|file',
        ], [
            'revision_summary.required' => 'Ringkasan perbaikan revisi wajib diisi.',
            'revision_summary.min' => 'Ringkasan perbaikan revisi minimal 10 karakter.',
        ]);

        $statementFile = $request->file('statement_letter') ?: $request->file('surat_pernyataan');
        if ($statementFile && in_array($knowledge->status, [KmsKnowledge::STATUS_REVISION_REQUESTED, KmsKnowledge::STATUS_DRAFT], true)) {
            $this->attachmentService->validateAndStoreStatementLetter(
                $statementFile,
                $knowledge,
                $request->user()
            );
        }

        $submission = $this->workflow->resubmit(
            $knowledge,
            $request->user(),
            $validated['revision_summary'],
            $validated['contributor_notes'] ?? null
        );

        return response()->json([
            'message' => 'Perbaikan pengetahuan berhasil dikirim ulang ke Admin BKPSDM.',
            'data' => $submission,
        ]);
    }

    public function reopen(Request $request, string $id): JsonResponse
    {
        $knowledge = KmsKnowledge::query()->find($id);
        if (!$knowledge) {
            return response()->json(['message' => 'Pengetahuan tidak ditemukan.'], 404);
        }

        if (!Gate::forUser($request->user())->allows('update', $knowledge)) {
            return response()->json(['message' => 'Anda tidak berhak membuka ulang pengetahuan ini.'], 403);
        }

        $reopened = $this->workflow->reopenRejectedAsDraft($knowledge, $request->user());

        return response()->json([
            'message' => 'Pengajuan yang ditolak berhasil dibuka kembali sebagai draft.',
            'data' => $reopened,
        ]);
    }

    public function history(Request $request, string $id): JsonResponse
    {
        $knowledge = KmsKnowledge::query()->find($id);
        if (!$knowledge) {
            return response()->json(['message' => 'Pengetahuan tidak ditemukan.'], 404);
        }

        if (!Gate::forUser($request->user())->allows('update', $knowledge)) {
            return response()->json(['message' => 'Anda tidak berhak melihat riwayat pengajuan ini.'], 403);
        }

        return response()->json([
            'message' => 'Riwayat pengajuan berhasil diambil.',
            'data' => [
                'submissions' => $knowledge->submissions()->with('reviews.reviewer:pengguna_id,nama_lengkap')->orderByDesc('submission_cycle')->get(),
                'revisions' => $knowledge->revisions()->with('creator:pengguna_id,nama_lengkap')->orderByDesc('version_number')->get(),
                'activity_logs' => $knowledge->activityLogs()->with('actor:pengguna_id,nama_lengkap')->orderByDesc('created_at')->get(),
            ],
        ]);
    }
}
