<?php

namespace App\Http\Controllers\Api\Kms;

use App\Http\Controllers\Controller;
use App\Models\Kms\KmsCategory;
use App\Models\Kms\KmsKnowledge;
use App\Models\Kms\KmsTag;
use App\Models\Pengguna;
use App\Services\Kms\KmsGuidelineService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Endpoint publik dan discovery Repository KMS (tanpa login wajib untuk konten publik).
 */
class PublicKnowledgeController extends Controller
{
    public function __construct(
        protected KmsGuidelineService $guidelines,
    ) {}

    public function home(Request $request): JsonResponse
    {
        $viewer = $this->resolveOptionalActiveUser($request);
        $baseQuery = $this->visiblePublishedQuery($viewer);

        $stats = [
            'total_published' => (clone $baseQuery)->count(),
            'total_categories' => KmsCategory::query()->where('is_active', true)->count(),
            'total_contributors' => (clone $baseQuery)->distinct('contributor_id')->count('contributor_id'),
        ];

        $categories = KmsCategory::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->withCount(['knowledge as published_count' => function (Builder $q) use ($viewer) {
                $q->where('status', KmsKnowledge::STATUS_PUBLISHED);
                if (!$viewer) {
                    $q->where('visibility', KmsKnowledge::VISIBILITY_PUBLIC);
                }
            }])
            ->get();

        $latest = (clone $baseQuery)
            ->with(['category:category_id,name,slug', 'contributor:pengguna_id,nama_lengkap,unit_kerja', 'tags:tag_id,name,slug'])
            ->orderByDesc('published_at')
            ->orderByDesc('created_at')
            ->limit(6)
            ->get();

        $popular = (clone $baseQuery)
            ->with(['category:category_id,name,slug', 'contributor:pengguna_id,nama_lengkap,unit_kerja', 'tags:tag_id,name,slug'])
            ->orderByDesc('views_count')
            ->orderByDesc('downloads_count')
            ->orderByDesc('published_at')
            ->limit(6)
            ->get();

        return response()->json([
            'message' => 'Beranda KMS berhasil dimuat.',
            'data' => [
                'stats' => $stats,
                'categories' => $categories,
                'latest' => $latest,
                'popular' => $popular,
                'guidelines_preview' => $this->guidelines->getActiveGuidelines()->map(fn (array $g) => [
                    'section_key' => $g['section_key'],
                    'title' => $g['title'],
                    'subtitle' => $g['subtitle'],
                    'checklist_items' => $g['checklist_items'] ?? [],
                ])->values(),
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $viewer = $this->resolveOptionalActiveUser($request);
        $query = $this->visiblePublishedQuery($viewer)
            ->with(['category:category_id,name,slug', 'contributor:pengguna_id,nama_lengkap,unit_kerja', 'tags:tag_id,name,slug']);

        if ($search = trim((string) $request->query('q', ''))) {
            $like = '%' . $search . '%';
            $query->where(function (Builder $q) use ($like) {
                $q->where('title', 'like', $like)
                    ->orWhere('summary', 'like', $like)
                    ->orWhere('document_code', 'like', $like)
                    ->orWhere('contributor_unit_kerja', 'like', $like);
            });
        }

        if ($categoryParam = trim((string) $request->query('category', ''))) {
            $query->whereHas('category', function (Builder $q) use ($categoryParam) {
                if (ctype_digit($categoryParam)) {
                    $q->where('category_id', (int) $categoryParam);
                } else {
                    $q->where('slug', $categoryParam);
                }
            });
        }

        if ($contentType = trim((string) $request->query('content_type', ''))) {
            if (in_array($contentType, KmsKnowledge::CONTENT_TYPES, true)) {
                $query->where('content_type', $contentType);
            }
        }

        if ($year = trim((string) $request->query('year', ''))) {
            if (ctype_digit($year)) {
                $query->whereYear('published_at', (int) $year);
            }
        }

        if ($unitKerja = trim((string) $request->query('unit_kerja', ''))) {
            $query->where('contributor_unit_kerja', 'like', '%' . $unitKerja . '%');
        }

        if ($tagSlug = trim((string) $request->query('tag', ''))) {
            $query->whereHas('tags', fn (Builder $q) => $q->where('slug', $tagSlug));
        }

        $sort = $request->query('sort', 'latest');
        if ($sort === 'popular') {
            $query->orderByDesc('views_count')->orderByDesc('downloads_count')->orderByDesc('published_at');
        } else {
            $query->orderByDesc('published_at')->orderByDesc('created_at');
        }

        $perPage = max(5, min(50, (int) $request->query('per_page', 12)));
        $paginated = $query->paginate($perPage);

        // Daftar filter opsi tahun & unit kerja yang tersedia di katalog aktif
        $years = $this->visiblePublishedQuery($viewer)
            ->whereNotNull('published_at')
            ->selectRaw('DISTINCT YEAR(published_at) as year')
            ->orderByDesc('year')
            ->pluck('year')
            ->filter()
            ->values();

        $unitKerjas = $this->visiblePublishedQuery($viewer)
            ->whereNotNull('contributor_unit_kerja')
            ->where('contributor_unit_kerja', '!=', '')
            ->distinct()
            ->orderBy('contributor_unit_kerja')
            ->pluck('contributor_unit_kerja')
            ->values();

        return response()->json([
            'message' => 'Daftar pengetahuan berhasil diambil.',
            'data' => $paginated->items(),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'from' => $paginated->firstItem(),
                'to' => $paginated->lastItem(),
                'available_years' => $years,
                'available_unit_kerjas' => $unitKerjas,
            ],
        ]);
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $viewer = $this->resolveOptionalActiveUser($request);

        $knowledge = KmsKnowledge::query()
            ->with([
                'category:category_id,name,slug',
                'contributor:pengguna_id,nama_lengkap,jabatan,unit_kerja',
                'tags:tag_id,name,slug',
                'attachments' => fn ($q) => $q->orderByDesc('is_primary')->orderBy('created_at'),
            ])
            ->where('slug', $slug)
            ->first();

        if (!$knowledge) {
            return response()->json(['message' => 'Pengetahuan tidak ditemukan.'], 404);
        }

        if ($knowledge->status !== KmsKnowledge::STATUS_PUBLISHED) {
            return response()->json(['message' => 'Pengetahuan belum dipublikasikan atau sudah diarsipkan.'], 404);
        }

        if (!Gate::forUser($viewer)->allows('view', $knowledge)) {
            $status = $viewer ? 403 : 401;

            return response()->json([
                'message' => $viewer
                    ? 'Anda tidak memiliki akses untuk melihat pengetahuan ini.'
                    : 'Pengetahuan ini bersifat internal ASN. Silakan login terlebih dahulu.',
            ], $status);
        }

        // Deduplikasi views_count per IP/pengguna selama 15 menit.
        $viewerKey = $viewer ? $viewer->pengguna_id : ($request->ip() ?: 'guest');
        $dedupKey = 'kms_view_' . md5($knowledge->knowledge_id . '|' . $viewerKey);
        if (Cache::add($dedupKey, true, now()->addMinutes(15))) {
            DB::table('kms_knowledge')
                ->where('knowledge_id', $knowledge->knowledge_id)
                ->increment('views_count');
            $knowledge->views_count++;
        }

        $related = $this->visiblePublishedQuery($viewer)
            ->where('knowledge_id', '!=', $knowledge->knowledge_id)
            ->where('category_id', $knowledge->category_id)
            ->with(['category:category_id,name,slug', 'contributor:pengguna_id,nama_lengkap,unit_kerja'])
            ->orderByDesc('views_count')
            ->limit(4)
            ->get();

        return response()->json([
            'message' => 'Detail pengetahuan berhasil diambil.',
            'data' => $knowledge,
            'related' => $related,
        ]);
    }

    public function categories(Request $request): JsonResponse
    {
        $viewer = $this->resolveOptionalActiveUser($request);

        $categories = KmsCategory::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->withCount(['knowledge as published_count' => function (Builder $q) use ($viewer) {
                $q->where('status', KmsKnowledge::STATUS_PUBLISHED);
                if (!$viewer) {
                    $q->where('visibility', KmsKnowledge::VISIBILITY_PUBLIC);
                }
            }])
            ->get();

        return response()->json([
            'message' => 'Daftar kategori KMS berhasil diambil.',
            'data' => $categories,
        ]);
    }

    public function tags(Request $request): JsonResponse
    {
        $query = KmsTag::query()->orderBy('name');
        if ($search = trim((string) $request->query('q', ''))) {
            $query->where('name', 'like', '%' . $search . '%');
        }

        return response()->json([
            'message' => 'Daftar tag KMS berhasil diambil.',
            'data' => $query->limit(50)->get(),
        ]);
    }

    public function guidelines(): JsonResponse
    {
        return response()->json([
            'message' => 'Panduan konten KMS berhasil diambil.',
            'data' => [
                'sections' => $this->guidelines->getActiveGuidelines(),
                'technical_standards' => $this->guidelines->getAllTypedSettings(),
            ],
        ]);
    }

    protected function resolveOptionalActiveUser(Request $request): ?Pengguna
    {
        $user = $request->user('sanctum');
        if ($user instanceof Pengguna && $user->status === 'aktif') {
            return $user;
        }

        return null;
    }

    protected function visiblePublishedQuery(?Pengguna $viewer): Builder
    {
        return KmsKnowledge::query()
            ->where('status', KmsKnowledge::STATUS_PUBLISHED)
            ->when(!$viewer, fn (Builder $q) => $q->where('visibility', KmsKnowledge::VISIBILITY_PUBLIC));
    }
}
