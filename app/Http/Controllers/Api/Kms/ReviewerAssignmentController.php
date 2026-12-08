<?php

namespace App\Http\Controllers\Api\Kms;

use App\Http\Controllers\Controller;
use App\Models\Kms\KmsReview;
use App\Services\Kms\KmsWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Endpoint penugasan dan evaluasi konten oleh Reviewer / Subject Matter Expert (SME).
 */
class ReviewerAssignmentController extends Controller
{
    public function __construct(
        protected KmsWorkflowService $workflow,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = KmsReview::query()
            ->where('reviewer_id', $user->pengguna_id)
            ->with([
                'knowledge.category:category_id,name,slug',
                'knowledge.contributor:pengguna_id,nama_lengkap,unit_kerja',
                'submission',
                'assigner:pengguna_id,nama_lengkap',
            ]);

        if ($status = trim((string) $request->query('status', ''))) {
            if (in_array($status, [
                KmsReview::STATUS_ASSIGNED,
                KmsReview::STATUS_IN_PROGRESS,
                KmsReview::STATUS_COMPLETED,
                KmsReview::STATUS_CANCELLED,
            ], true)) {
                $query->where('status', $status);
            }
        }

        $perPage = max(5, min(50, (int) $request->query('per_page', 12)));
        $paginated = $query->orderByDesc('assigned_at')->paginate($perPage);

        return response()->json([
            'message' => 'Daftar penugasan review berhasil diambil.',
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

    public function show(Request $request, string $reviewId): JsonResponse
    {
        $review = KmsReview::query()
            ->with([
                'knowledge.category',
                'knowledge.tags',
                'knowledge.attachments',
                'knowledge.contributor:pengguna_id,nama_lengkap,jabatan,unit_kerja',
                'knowledge.revisions' => fn ($q) => $q->orderByDesc('version_number'),
                'submission.reviews.reviewer:pengguna_id,nama_lengkap',
                'assigner:pengguna_id,nama_lengkap',
            ])
            ->find($reviewId);

        if (!$review) {
            return response()->json(['message' => 'Penugasan review tidak ditemukan.'], 404);
        }

        if (!Gate::forUser($request->user())->allows('view', $review)) {
            return response()->json(['message' => 'Anda tidak berhak melihat penugasan review ini.'], 403);
        }

        return response()->json([
            'message' => 'Detail penugasan review berhasil diambil.',
            'data' => $review,
        ]);
    }

    public function start(Request $request, string $reviewId): JsonResponse
    {
        $review = KmsReview::query()->with('knowledge')->find($reviewId);
        if (!$review) {
            return response()->json(['message' => 'Penugasan review tidak ditemukan.'], 404);
        }

        if (!Gate::forUser($request->user())->allows('evaluate', $review)) {
            return response()->json(['message' => 'Anda tidak berhak memulai penugasan review ini.'], 403);
        }

        $started = $this->workflow->startReview($review, $request->user());

        return response()->json([
            'message' => 'Penugasan review dimulai.',
            'data' => $started,
        ]);
    }

    public function evaluate(Request $request, string $reviewId): JsonResponse
    {
        $review = KmsReview::query()->find($reviewId);
        if (!$review) {
            return response()->json(['message' => 'Penugasan review tidak ditemukan.'], 404);
        }

        if (!Gate::forUser($request->user())->allows('evaluate', $review)) {
            return response()->json(['message' => 'Anda tidak berhak mengirim evaluasi untuk penugasan ini.'], 403);
        }

        $validated = $request->validate([
            'recommendation' => 'required|in:approve,request_revision,reject',
            'notes' => 'required|string|min:10|max:4000',
            'evaluation_scores' => 'nullable|array',
            'evaluation_scores.*' => 'integer|min:1|max:5',
        ], [
            'recommendation.required' => 'Rekomendasi evaluasi wajib dipilih.',
            'notes.required' => 'Catatan evaluasi wajib diisi.',
            'notes.min' => 'Catatan evaluasi minimal 10 karakter.',
        ]);

        $evaluated = $this->workflow->evaluateReview(
            $review,
            $request->user(),
            $validated['recommendation'],
            $validated['notes'],
            $validated['evaluation_scores'] ?? null
        );

        return response()->json([
            'message' => 'Evaluasi review berhasil dikirim.',
            'data' => $evaluated,
        ]);
    }
}
