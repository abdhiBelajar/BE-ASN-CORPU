<?php

namespace App\Http\Controllers\Api\Kms;

use App\Http\Controllers\Controller;
use App\Models\Kms\KmsActivityLog;
use App\Models\Kms\KmsCategory;
use App\Models\Kms\KmsKnowledge;
use App\Models\Kms\KmsReviewer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Dashboard statistik dan audit trail aktivitas KMS untuk Admin BKPSDM.
 */
class AdminDashboardController extends Controller
{
    public function dashboard(): JsonResponse
    {
        $statusCounts = KmsKnowledge::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $summary = [
            'total_all' => array_sum($statusCounts),
            'pending_triage' => ($statusCounts[KmsKnowledge::STATUS_SUBMITTED] ?? 0) + ($statusCounts[KmsKnowledge::STATUS_RESUBMITTED] ?? 0),
            'under_review' => $statusCounts[KmsKnowledge::STATUS_UNDER_REVIEW] ?? 0,
            'revision_requested' => $statusCounts[KmsKnowledge::STATUS_REVISION_REQUESTED] ?? 0,
            'approved_waiting_publish' => $statusCounts[KmsKnowledge::STATUS_APPROVED] ?? 0,
            'published' => $statusCounts[KmsKnowledge::STATUS_PUBLISHED] ?? 0,
            'rejected' => $statusCounts[KmsKnowledge::STATUS_REJECTED] ?? 0,
            'archived' => $statusCounts[KmsKnowledge::STATUS_ARCHIVED] ?? 0,
            'total_views' => (int) KmsKnowledge::query()->sum('views_count'),
            'total_downloads' => (int) KmsKnowledge::query()->sum('downloads_count'),
            'active_reviewers' => KmsReviewer::query()->where('is_active', true)->count(),
            'active_categories' => KmsCategory::query()->where('is_active', true)->count(),
        ];

        $topKnowledge = KmsKnowledge::query()
            ->where('status', KmsKnowledge::STATUS_PUBLISHED)
            ->with(['category:category_id,name', 'contributor:pengguna_id,nama_lengkap,unit_kerja'])
            ->orderByDesc('views_count')
            ->limit(5)
            ->get();

        $recentLogs = KmsActivityLog::query()
            ->with(['actor:pengguna_id,nama_lengkap', 'knowledge:knowledge_id,title,slug'])
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        return response()->json([
            'message' => 'Statistik dashboard KMS berhasil diambil.',
            'data' => [
                'summary' => $summary,
                'status_breakdown' => $statusCounts,
                'top_knowledge' => $topKnowledge,
                'recent_logs' => $recentLogs,
            ],
        ]);
    }

    public function activityLogs(Request $request): JsonResponse
    {
        $query = KmsActivityLog::query()
            ->with([
                'actor:pengguna_id,nip,nama_lengkap',
                'knowledge:knowledge_id,document_code,title,slug',
            ]);

        if ($knowledgeId = trim((string) $request->query('knowledge_id', ''))) {
            $query->where('knowledge_id', $knowledgeId);
        }

        if ($action = trim((string) $request->query('action', ''))) {
            $query->where('action', $action);
        }

        if ($actorId = trim((string) $request->query('actor_id', ''))) {
            $query->where('actor_id', $actorId);
        }

        if ($dateFrom = trim((string) $request->query('date_from', ''))) {
            $query->whereDate('created_at', '>=', $dateFrom);
        }

        if ($dateTo = trim((string) $request->query('date_to', ''))) {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        $perPage = max(5, min(50, (int) $request->query('per_page', 20)));
        $paginated = $query->orderByDesc('created_at')->orderByDesc('log_id')->paginate($perPage);

        return response()->json([
            'message' => 'Log aktivitas KMS berhasil diambil.',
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
}
