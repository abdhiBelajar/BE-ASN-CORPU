<?php

namespace Tests\Feature\Kms;

use App\Models\Kms\KmsActivityLog;
use App\Models\Kms\KmsAttachment;
use App\Models\Kms\KmsCategory;
use App\Models\Kms\KmsGuideline;
use App\Models\Kms\KmsKnowledge;
use App\Models\Kms\KmsReview;
use App\Models\Kms\KmsReviewer;
use App\Models\Kms\KmsRevision;
use App\Models\Kms\KmsSetting;
use App\Models\Kms\KmsSubmission;
use App\Models\Kms\KmsTag;
use App\Models\Pengguna;
use App\Services\Kms\KmsGuidelineService;
use App\Services\StorageManagerService;
use Database\Seeders\KmsInitialSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class KmsWave1FoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_twelve_kms_tables_exist(): void
    {
        $expectedTables = [
            'kms_categories',
            'kms_tags',
            'kms_knowledge',
            'kms_knowledge_tags',
            'kms_attachments',
            'kms_submissions',
            'kms_reviewers',
            'kms_reviews',
            'kms_revisions',
            'kms_guidelines',
            'kms_settings',
            'kms_activity_logs',
        ];

        foreach ($expectedTables as $table) {
            $this->assertTrue(Schema::hasTable($table), "Tabel {$table} harus tersedia.");
        }
    }

    public function test_kms_initial_seeder_is_idempotent_and_parses_typed_settings(): void
    {
        $this->seed(KmsInitialSeeder::class);
        $this->seed(KmsInitialSeeder::class);

        $this->assertSame(4, KmsGuideline::count());
        $this->assertSame(9, KmsSetting::count());
        $this->assertSame(5, KmsCategory::count());

        $this->assertSame(10240, KmsSetting::getValue('pdf_max_size_kb'));
        $this->assertSame(['pdf'], KmsSetting::getValue('pdf_allowed_extensions'));
        $this->assertSame('16:9', KmsSetting::getValue('video_aspect_ratio'));
    }

    public function test_guideline_service_cache_works_with_serializable_classes_disabled(): void
    {
        $this->seed(KmsInitialSeeder::class);

        $originalStore = Config::get('cache.default');
        Config::set('cache.default', 'file');
        Cache::purge('file');

        try {
            $service = app(KmsGuidelineService::class);
            $service->clearCache();

            // Panggilan 1 menulis ke file cache, panggilan 2 melakukan unserialize(..., ['allowed_classes' => false])
            $firstGuidelines = $service->getActiveGuidelines();
            $secondGuidelines = $service->getActiveGuidelines();
            $firstSettings = $service->getAllTypedSettings();
            $secondSettings = $service->getAllTypedSettings();

            $this->assertCount(4, $firstGuidelines);
            $this->assertCount(4, $secondGuidelines);
            $this->assertIsArray($secondGuidelines->first());
            $this->assertSame('general', $secondGuidelines->first()['section_key']);
            $this->assertSame($firstSettings, $secondSettings);
            $this->assertSame(10240, $secondSettings['pdf_max_size_kb']);
        } finally {
            app(KmsGuidelineService::class)->clearCache();
            Config::set('cache.default', $originalStore);
        }
    }

    public function test_kms_models_link_cleanly_to_pengguna_uuid_and_storage_guard_protects_thumbnails(): void
    {
        $this->seed(KmsInitialSeeder::class);

        $admin = Pengguna::create([
            'nip' => '198001012010011001',
            'nama_lengkap' => 'Admin BKPSDM Uji',
            'email' => 'admin.kms@bulelengkab.go.id',
            'kata_sandi_hash' => Hash::make('Rahasia!123'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'admin_bkpsdm',
            'status' => 'aktif',
        ]);

        $contributor = Pengguna::create([
            'nip' => '199002022015011002',
            'nama_lengkap' => 'ASN Kontributor Uji',
            'email' => 'kontributor.kms@bulelengkab.go.id',
            'kata_sandi_hash' => Hash::make('Rahasia!123'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'peserta',
            'unit_kerja' => 'BKPSDM Kabupaten Buleleng',
            'status' => 'aktif',
        ]);

        $sme = Pengguna::create([
            'nip' => '198503032012011003',
            'nama_lengkap' => 'Reviewer SME Uji',
            'email' => 'sme.kms@bulelengkab.go.id',
            'kata_sandi_hash' => Hash::make('Rahasia!123'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'peserta',
            'status' => 'aktif',
        ]);

        $category = KmsCategory::firstOrFail();
        $tag = KmsTag::create(['name' => 'SPBE', 'slug' => 'spbe']);

        $thumbFile = 'kms_wave1_ref_' . Str::random(8) . '.webp';
        $orphanFile = 'kms_wave1_orphan_' . Str::random(8) . '.webp';
        $thumbDir = storage_path('app/public/kms_thumbnails');
        File::ensureDirectoryExists($thumbDir);
        File::put($thumbDir . DIRECTORY_SEPARATOR . $thumbFile, 'fake-webp-content');
        File::put($thumbDir . DIRECTORY_SEPARATOR . $orphanFile, 'orphan-webp-content');

        try {
            $knowledge = KmsKnowledge::create([
                'document_code' => 'KMS-2026-0001',
                'contributor_id' => $contributor->pengguna_id,
                'category_id' => $category->category_id,
                'title' => 'Panduan Integrasi Layanan Kepegawaian Daerah',
                'slug' => 'panduan-integrasi-layanan-kepegawaian',
                'summary' => 'Ringkasan prosedur teknis integrasi data kepegawaian antar perangkat daerah.',
                'content_type' => KmsKnowledge::TYPE_PDF,
                'thumbnail_path' => 'kms_thumbnails/' . $thumbFile,
                'contributor_unit_kerja' => $contributor->unit_kerja,
                'status' => KmsKnowledge::STATUS_DRAFT,
                'visibility' => KmsKnowledge::VISIBILITY_PUBLIC,
            ]);
            $knowledge->tags()->attach($tag->tag_id);

            $attachment = KmsAttachment::create([
                'knowledge_id' => $knowledge->knowledge_id,
                'uploaded_by' => $contributor->pengguna_id,
                'disk' => 'private',
                'file_path' => 'kms/attachments/2026/12/sample.pdf',
                'original_name' => 'sample.pdf',
                'mime_type' => 'application/pdf',
                'file_extension' => 'pdf',
                'file_size_bytes' => 2048,
                'sha256_checksum' => hash('sha256', 'sample'),
                'revision_number' => 1,
                'is_primary' => true,
            ]);

            $submission = KmsSubmission::create([
                'knowledge_id' => $knowledge->knowledge_id,
                'submitted_by' => $contributor->pengguna_id,
                'submission_cycle' => 1,
                'revision_number' => 1,
                'status' => KmsKnowledge::STATUS_SUBMITTED,
                'contributor_notes' => 'Pengajuan awal.',
            ]);

            $reviewer = KmsReviewer::create([
                'pengguna_id' => $sme->pengguna_id,
                'expertise_area' => 'Tata Kelola SPBE',
                'is_active' => true,
                'appointed_by' => $admin->pengguna_id,
            ]);

            $review = KmsReview::create([
                'submission_id' => $submission->submission_id,
                'knowledge_id' => $knowledge->knowledge_id,
                'reviewer_id' => $sme->pengguna_id,
                'assigned_by' => $admin->pengguna_id,
                'status' => KmsReview::STATUS_ASSIGNED,
                'assigned_at' => now(),
            ]);

            $revision = KmsRevision::create([
                'knowledge_id' => $knowledge->knowledge_id,
                'created_by' => $contributor->pengguna_id,
                'version_number' => 1,
                'title_snapshot' => $knowledge->title,
                'summary_snapshot' => $knowledge->summary,
                'metadata_snapshot' => ['category_id' => $category->category_id],
                'created_at' => now(),
            ]);

            $log = KmsActivityLog::create([
                'knowledge_id' => $knowledge->knowledge_id,
                'actor_id' => $contributor->pengguna_id,
                'actor_role' => 'contributor',
                'action' => 'CREATED_DRAFT',
                'to_status' => KmsKnowledge::STATUS_DRAFT,
                'description' => 'Membuat draft uji.',
                'created_at' => now(),
            ]);

            $this->assertSame($contributor->pengguna_id, $knowledge->contributor->pengguna_id);
            $this->assertCount(1, $knowledge->tags);
            $this->assertSame($attachment->attachment_id, $knowledge->attachments->first()->attachment_id);
            $this->assertSame($review->review_id, $submission->reviews->first()->review_id);
            $this->assertSame($sme->pengguna_id, $reviewer->pengguna->pengguna_id);
            $this->assertSame($revision->revision_id, $knowledge->revisions->first()->revision_id);
            $this->assertSame($log->log_id, $knowledge->activityLogs->first()->log_id);

            $orphanScan = StorageManagerService::scanOrphans();
            $orphanNames = collect($orphanScan['files'])->pluck('name')->all();

            $this->assertNotContains($thumbFile, $orphanNames);
            $this->assertContains($orphanFile, $orphanNames);
        } finally {
            File::delete($thumbDir . DIRECTORY_SEPARATOR . $thumbFile);
            File::delete($thumbDir . DIRECTORY_SEPARATOR . $orphanFile);
        }
    }
}
