<?php

namespace App\Http\Controllers\Api\Kms;

use App\Http\Controllers\Controller;
use App\Models\Kms\KmsCategory;
use App\Models\Kms\KmsKnowledge;
use App\Models\Kms\KmsReviewer;
use App\Models\Kms\KmsTag;
use App\Models\Pengguna;
use App\Services\Kms\KmsWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Manajemen kategori, tag, dan roster Reviewer SME oleh Admin BKPSDM.
 */
class AdminTaxonomyController extends Controller
{
    public function __construct(
        protected KmsWorkflowService $workflow,
    ) {}

    public function categories(): JsonResponse
    {
        $categories = KmsCategory::query()
            ->withCount('knowledge')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return response()->json([
            'message' => 'Daftar kategori KMS berhasil diambil.',
            'data' => $categories,
        ]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|min:3|max:120',
            'description' => 'nullable|string|max:1000',
            'icon' => 'nullable|string|max:60',
            'sort_order' => 'nullable|integer|min:0|max:9999',
            'is_active' => 'nullable|boolean',
        ]);

        $slugBase = Str::slug($validated['name']) ?: 'kategori';
        $slug = $slugBase;
        $i = 2;
        while (KmsCategory::withTrashed()->where('slug', $slug)->exists()) {
            $slug = "{$slugBase}-{$i}";
            $i++;
        }

        $category = KmsCategory::create([
            'name' => trim($validated['name']),
            'slug' => $slug,
            'description' => $validated['description'] ?? null,
            'icon' => $validated['icon'] ?? null,
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        return response()->json([
            'message' => 'Kategori KMS berhasil ditambahkan.',
            'data' => $category,
        ], 201);
    }

    public function updateCategory(Request $request, int $id): JsonResponse
    {
        $category = KmsCategory::query()->find($id);
        if (!$category) {
            return response()->json(['message' => 'Kategori tidak ditemukan.'], 404);
        }

        $validated = $request->validate([
            'name' => 'sometimes|string|min:3|max:120',
            'description' => 'nullable|string|max:1000',
            'icon' => 'nullable|string|max:60',
            'sort_order' => 'nullable|integer|min:0|max:9999',
            'is_active' => 'nullable|boolean',
        ]);

        $category->update($validated);

        return response()->json([
            'message' => 'Kategori KMS berhasil diperbarui.',
            'data' => $category->fresh(),
        ]);
    }

    public function destroyCategory(int $id): JsonResponse
    {
        $category = KmsCategory::query()->find($id);
        if (!$category) {
            return response()->json(['message' => 'Kategori tidak ditemukan.'], 404);
        }

        if (KmsKnowledge::query()->where('category_id', $id)->exists()) {
            return response()->json([
                'message' => 'Kategori masih digunakan oleh aset pengetahuan. Nonaktifkan kategori alih-alih menghapusnya.',
            ], 409);
        }

        $category->delete();

        return response()->json(['message' => 'Kategori KMS berhasil dihapus.']);
    }

    public function tags(): JsonResponse
    {
        return response()->json([
            'message' => 'Daftar tag KMS berhasil diambil.',
            'data' => KmsTag::query()->withCount('knowledge')->orderBy('name')->get(),
        ]);
    }

    public function storeTag(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|min:2|max:80',
        ]);

        $slug = Str::slug($validated['name']);
        if ($slug === '') {
            return response()->json(['message' => 'Nama tag tidak valid.'], 422);
        }

        $tag = KmsTag::firstOrCreate(
            ['slug' => $slug],
            ['name' => trim($validated['name'])]
        );

        return response()->json([
            'message' => 'Tag berhasil disimpan.',
            'data' => $tag,
        ], 201);
    }

    public function destroyTag(int $id): JsonResponse
    {
        $tag = KmsTag::query()->find($id);
        if (!$tag) {
            return response()->json(['message' => 'Tag tidak ditemukan.'], 404);
        }

        $tag->delete();

        return response()->json(['message' => 'Tag berhasil dihapus.']);
    }

    public function reviewers(): JsonResponse
    {
        $reviewers = KmsReviewer::query()
            ->with([
                'pengguna:pengguna_id,nip,nama_lengkap,jabatan,unit_kerja,status',
                'appointer:pengguna_id,nama_lengkap',
            ])
            ->orderByDesc('is_active')
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'message' => 'Daftar Reviewer SME berhasil diambil.',
            'data' => $reviewers,
        ]);
    }

    public function reviewerCandidates(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $existingIds = KmsReviewer::query()->pluck('pengguna_id')->all();

        $candidates = Pengguna::query()
            ->where('status', 'aktif')
            ->where('nip', '!=', 'root')
            ->whereNotIn('pengguna_id', $existingIds)
            ->when($q !== '', function ($query) use ($q) {
                $like = '%' . $q . '%';
                $query->where(function ($sub) use ($like) {
                    $sub->where('nama_lengkap', 'like', $like)
                        ->orWhere('nip', 'like', $like)
                        ->orWhere('unit_kerja', 'like', $like);
                });
            })
            ->select(['pengguna_id', 'nip', 'nama_lengkap', 'jabatan', 'unit_kerja'])
            ->orderBy('nama_lengkap')
            ->limit(25)
            ->get();

        return response()->json([
            'message' => 'Kandidat Reviewer SME berhasil diambil.',
            'data' => $candidates,
        ]);
    }

    public function storeReviewer(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'pengguna_id' => 'required|uuid|exists:pengguna,pengguna_id',
            'expertise_area' => 'nullable|string|max:200',
        ]);

        $target = Pengguna::query()->where('pengguna_id', $validated['pengguna_id'])->where('status', 'aktif')->first();
        if (!$target || strtolower((string) $target->nip) === 'root') {
            return response()->json(['message' => 'Pengguna tidak aktif atau tidak dapat diangkat menjadi reviewer.'], 422);
        }

        $reviewer = KmsReviewer::updateOrCreate(
            ['pengguna_id' => $target->pengguna_id],
            [
                'expertise_area' => $validated['expertise_area'] ?? null,
                'is_active' => true,
                'appointed_by' => $request->user()->pengguna_id,
            ]
        );

        $this->workflow->recordLog(
            knowledge: null,
            actor: $request->user(),
            actorRole: 'admin_bkpsdm',
            action: 'REVIEWER_APPOINTED',
            fromStatus: null,
            toStatus: null,
            description: "Mengangkat {$target->nama_lengkap} sebagai Reviewer SME KMS.",
            newValues: ['pengguna_id' => $target->pengguna_id, 'expertise_area' => $reviewer->expertise_area],
            forwardToSystemAudit: true
        );

        return response()->json([
            'message' => 'Reviewer SME berhasil ditambahkan.',
            'data' => $reviewer->load('pengguna:pengguna_id,nip,nama_lengkap,jabatan,unit_kerja'),
        ], 201);
    }

    public function updateReviewer(Request $request, int $id): JsonResponse
    {
        $reviewer = KmsReviewer::query()->find($id);
        if (!$reviewer) {
            return response()->json(['message' => 'Reviewer tidak ditemukan.'], 404);
        }

        $validated = $request->validate([
            'expertise_area' => 'nullable|string|max:200',
            'is_active' => 'nullable|boolean',
        ]);

        $reviewer->update($validated);

        return response()->json([
            'message' => 'Data Reviewer SME berhasil diperbarui.',
            'data' => $reviewer->fresh('pengguna:pengguna_id,nip,nama_lengkap,jabatan,unit_kerja'),
        ]);
    }

    public function destroyReviewer(int $id): JsonResponse
    {
        $reviewer = KmsReviewer::query()->find($id);
        if (!$reviewer) {
            return response()->json(['message' => 'Reviewer tidak ditemukan.'], 404);
        }

        $reviewer->update(['is_active' => false]);

        return response()->json(['message' => 'Status Reviewer SME dinonaktifkan.']);
    }
}
