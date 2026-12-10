<?php

namespace App\Http\Controllers\Api\Kms;

use App\Http\Controllers\Controller;
use App\Models\Kms\KmsKnowledge;
use App\Models\Kms\KmsReviewer;
use App\Models\Kms\KmsSubmission;
use App\Services\Kms\KmsWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Endpoint Admin BKPSDM untuk pemeriksaan pengajuan, penunjukan SME, approval, publikasi, dan arsip.
 */
class AdminSubmissionController extends Controller
{
    public function __construct(
        protected KmsWorkflowService $workflow,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = KmsSubmission::query()
            ->whereHas('knowledge', fn ($q) => $q->where('status', '!=', KmsKnowledge::STATUS_DRAFT))
            ->whereRaw(
                'kms_submissions.submission_cycle = (SELECT MAX(s2.submission_cycle) FROM kms_submissions s2 WHERE s2.knowledge_id = kms_submissions.knowledge_id)'
            )
            ->with([
                'knowledge.category:category_id,name,slug',
                'knowledge.contributor:pengguna_id,nama_lengkap,unit_kerja',
                'knowledge.statementLetter',
                'submitter:pengguna_id,nama_lengkap,unit_kerja',
                'reviews.reviewer:pengguna_id,nama_lengkap',
            ]);

        if ($status = trim((string) $request->query('status', ''))) {
            $query->whereHas('knowledge', fn ($q) => $q->where('status', $status));
        }

        if ($categoryId = trim((string) $request->query('category_id', ''))) {
            if (ctype_digit($categoryId)) {
                $query->whereHas('knowledge', fn ($q) => $q->where('category_id', (int) $categoryId));
            }
        }

        if ($contentType = trim((string) $request->query('content_type', ''))) {
            if (in_array($contentType, KmsKnowledge::CONTENT_TYPES, true)) {
                $query->whereHas('knowledge', fn ($q) => $q->where('content_type', $contentType));
            }
        }

        if ($search = trim((string) $request->query('q', ''))) {
            $like = '%' . $search . '%';
            $query->whereHas('knowledge', function ($q) use ($like) {
                $q->where('title', 'like', $like)
                    ->orWhere('document_code', 'like', $like);
            });
        }

        $perPage = max(5, min(50, (int) $request->query('per_page', 12)));
        $paginated = $query->orderByDesc('created_at')->paginate($perPage);

        return response()->json([
            'message' => 'Daftar pengajuan KMS berhasil diambil.',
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

    public function show(string $id): JsonResponse
    {
        $submission = KmsSubmission::query()
            ->with([
                'knowledge.category',
                'knowledge.tags',
                'knowledge.attachments',
                'knowledge.statementLetter',
                'knowledge.statementLetters',
                'knowledge.contributor:pengguna_id,nama_lengkap,nip,jabatan,unit_kerja',
                'knowledge.revisions' => fn ($q) => $q->with('creator:pengguna_id,nama_lengkap')->orderByDesc('version_number'),
                'knowledge.submissions' => fn ($q) => $q->with('reviews.reviewer:pengguna_id,nama_lengkap')->orderByDesc('submission_cycle'),
                'knowledge.activityLogs' => fn ($q) => $q->with('actor:pengguna_id,nama_lengkap')->orderByDesc('created_at'),
                'reviews.reviewer:pengguna_id,nama_lengkap,jabatan,unit_kerja',
                'triager:pengguna_id,nama_lengkap',
                'decider:pengguna_id,nama_lengkap',
            ])
            ->find($id);

        if (!$submission) {
            return response()->json(['message' => 'Data pengajuan tidak ditemukan.'], 404);
        }

        $activeReviewers = KmsReviewer::query()
            ->where('is_active', true)
            ->with('pengguna:pengguna_id,nama_lengkap,jabatan,unit_kerja')
            ->get();

        return response()->json([
            'message' => 'Detail pengajuan KMS berhasil diambil.',
            'data' => $submission,
            'active_reviewers' => $activeReviewers,
        ]);
    }

    public function assignReviewer(Request $request, string $id): JsonResponse
    {
        $submission = KmsSubmission::query()->find($id);
        if (!$submission) {
            return response()->json(['message' => 'Data pengajuan tidak ditemukan.'], 404);
        }

        $validated = $request->validate([
            'reviewer_id' => 'required|uuid|exists:pengguna,pengguna_id',
            'admin_notes' => 'nullable|string|max:2000',
        ]);

        $review = $this->workflow->assignReviewer(
            $submission,
            $request->user(),
            $validated['reviewer_id'],
            $validated['admin_notes'] ?? null
        );

        return response()->json([
            'message' => 'Reviewer SME berhasil ditugaskan.',
            'data' => $review,
        ]);
    }

    public function requestRevision(Request $request, string $id): JsonResponse
    {
        $submission = KmsSubmission::query()->find($id);
        if (!$submission) {
            return response()->json(['message' => 'Data pengajuan tidak ditemukan.'], 404);
        }

        $validated = $request->validate([
            'revision_note' => 'required|string|min:10|max:2000',
        ]);

        $knowledge = $this->workflow->requestRevisionByAdmin(
            $submission,
            $request->user(),
            $validated['revision_note']
        );

        return response()->json([
            'message' => 'Permintaan revisi berhasil dikirim ke kontributor.',
            'data' => $knowledge,
        ]);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $submission = KmsSubmission::query()->find($id);
        if (!$submission) {
            return response()->json(['message' => 'Data pengajuan tidak ditemukan.'], 404);
        }

        $validated = $request->validate([
            'admin_notes' => 'nullable|string|max:2000',
            'publish_now' => 'nullable|boolean',
        ]);

        $knowledge = $this->workflow->approveByAdmin(
            $submission,
            $request->user(),
            $validated['admin_notes'] ?? null,
            (bool) ($validated['publish_now'] ?? false)
        );

        return response()->json([
            'message' => $knowledge->status === KmsKnowledge::STATUS_PUBLISHED
                ? 'Pengajuan disetujui dan langsung dipublikasikan ke Repository KMS.'
                : 'Pengajuan pengetahuan berhasil disetujui.',
            'data' => $knowledge,
        ]);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $submission = KmsSubmission::query()->find($id);
        if (!$submission) {
            return response()->json(['message' => 'Data pengajuan tidak ditemukan.'], 404);
        }

        $validated = $request->validate([
            'rejection_reason' => 'required|string|min:10|max:2000',
        ]);

        $knowledge = $this->workflow->rejectByAdmin(
            $submission,
            $request->user(),
            $validated['rejection_reason']
        );

        return response()->json([
            'message' => 'Pengajuan pengetahuan ditolak.',
            'data' => $knowledge,
        ]);
    }

    public function publish(Request $request, string $knowledgeId): JsonResponse
    {
        $knowledge = KmsKnowledge::query()->find($knowledgeId);
        if (!$knowledge) {
            return response()->json(['message' => 'Pengetahuan tidak ditemukan.'], 404);
        }

        $published = $this->workflow->publish($knowledge, $request->user());

        return response()->json([
            'message' => 'Pengetahuan berhasil dipublikasikan ke Repository KMS.',
            'data' => $published,
        ]);
    }

    public function archive(Request $request, string $knowledgeId): JsonResponse
    {
        $knowledge = KmsKnowledge::query()->find($knowledgeId);
        if (!$knowledge) {
            return response()->json(['message' => 'Pengetahuan tidak ditemukan.'], 404);
        }

        $validated = $request->validate([
            'reason' => 'nullable|string|max:1000',
        ]);

        $archived = $this->workflow->archive($knowledge, $request->user(), $validated['reason'] ?? null);

        return response()->json([
            'message' => 'Pengetahuan berhasil diarsipkan.',
            'data' => $archived,
        ]);
    }

    public function restore(Request $request, string $knowledgeId): JsonResponse
    {
        $knowledge = KmsKnowledge::query()->find($knowledgeId);
        if (!$knowledge) {
            return response()->json(['message' => 'Pengetahuan tidak ditemukan.'], 404);
        }

        $restored = $this->workflow->restore($knowledge, $request->user());

        return response()->json([
            'message' => 'Pengetahuan berhasil dipulihkan ke status published.',
            'data' => $restored,
        ]);
    }
}
