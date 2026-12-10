<?php

namespace Tests\Feature\Kms;

use App\Models\Kms\KmsAttachment;
use App\Models\Kms\KmsCategory;
use App\Models\Kms\KmsReviewer;
use App\Models\Kms\KmsSetting;
use App\Models\Pengguna;
use App\Models\PenggunaPeran;
use App\Models\UserNotification;
use Database\Seeders\KmsInitialSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class KmsApiWorkflowAndSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected Pengguna $admin;
    protected Pengguna $contributorA;
    protected Pengguna $contributorB;
    protected Pengguna $regularPeserta;
    protected Pengguna $reviewerSme;
    protected KmsCategory $category;

    protected string $adminToken;
    protected string $contributorAToken;
    protected string $contributorBToken;
    protected string $regularPesertaToken;
    protected string $reviewerToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(KmsInitialSeeder::class);
        $this->category = KmsCategory::firstOrFail();

        $this->admin = Pengguna::create([
            'nip' => '197901012005011001',
            'nama_lengkap' => 'Admin BKPSDM',
            'email' => 'admin.bkpsdm@bulelengkab.go.id',
            'kata_sandi_hash' => Hash::make('Rahasia!123'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'admin_bkpsdm',
            'unit_kerja' => 'BKPSDM Kabupaten Buleleng',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create([
            'pengguna_id' => $this->admin->pengguna_id,
            'peran' => 'admin_bkpsdm',
        ]);

        $this->contributorA = Pengguna::create([
            'nip' => '199101012018011001',
            'nama_lengkap' => 'Kontributor Satu',
            'email' => 'kontributor.a@bulelengkab.go.id',
            'kata_sandi_hash' => Hash::make('Rahasia!123'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'peserta',
            'unit_kerja' => 'Dinas Kominfosanti',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create([
            'pengguna_id' => $this->contributorA->pengguna_id,
            'peran' => 'peserta',
        ]);
        PenggunaPeran::create([
            'pengguna_id' => $this->contributorA->pengguna_id,
            'peran' => 'admin_komunitas',
        ]);

        $this->contributorB = Pengguna::create([
            'nip' => '199202022019011002',
            'nama_lengkap' => 'Kontributor Dua',
            'email' => 'kontributor.b@bulelengkab.go.id',
            'kata_sandi_hash' => Hash::make('Rahasia!123'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'peserta',
            'unit_kerja' => 'Inspektorat Daerah',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create([
            'pengguna_id' => $this->contributorB->pengguna_id,
            'peran' => 'peserta',
        ]);
        PenggunaPeran::create([
            'pengguna_id' => $this->contributorB->pengguna_id,
            'peran' => 'admin_komunitas',
        ]);

        $this->regularPeserta = Pengguna::create([
            'nip' => '199505052020011005',
            'nama_lengkap' => 'Peserta Biasa',
            'email' => 'peserta.biasa@bulelengkab.go.id',
            'kata_sandi_hash' => Hash::make('Rahasia!123'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'peserta',
            'unit_kerja' => 'Dinas Pendidikan',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create([
            'pengguna_id' => $this->regularPeserta->pengguna_id,
            'peran' => 'peserta',
        ]);

        $this->reviewerSme = Pengguna::create([
            'nip' => '198303032008011003',
            'nama_lengkap' => 'Widyaiswara Ahli',
            'email' => 'sme@bulelengkab.go.id',
            'kata_sandi_hash' => Hash::make('Rahasia!123'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'peserta',
            'unit_kerja' => 'BKPSDM Kabupaten Buleleng',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create([
            'pengguna_id' => $this->reviewerSme->pengguna_id,
            'peran' => 'peserta',
        ]);

        KmsReviewer::create([
            'pengguna_id' => $this->reviewerSme->pengguna_id,
            'expertise_area' => 'Tata Kelola Pemerintahan & SPBE',
            'is_active' => true,
            'appointed_by' => $this->admin->pengguna_id,
        ]);

        $this->adminToken = $this->admin->createToken('test-admin')->plainTextToken;
        $this->contributorAToken = $this->contributorA->createToken('test-contrib-a')->plainTextToken;
        $this->contributorBToken = $this->contributorB->createToken('test-contrib-b')->plainTextToken;
        $this->regularPesertaToken = $this->regularPeserta->createToken('test-peserta')->plainTextToken;
        $this->reviewerToken = $this->reviewerSme->createToken('test-reviewer')->plainTextToken;
    }

    /**
     * Reset cached Sanctum RequestGuard user between stateless requests in the same test.
     *
     * @return array<string, string>
     */
    protected function bearerHeaders(?string $token): array
    {
        $this->app['auth']->forgetGuards();

        return $token ? ['Authorization' => 'Bearer ' . $token] : [];
    }

    public function test_full_nine_state_lifecycle_preserves_history_and_notifications(): void
    {
        Storage::fake('private');
        $pdf = UploadedFile::fake()->createWithContent('sop-spbe.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
        $statementPdf = UploadedFile::fake()->createWithContent('surat-pernyataan.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");

        // 1. Draft creation
        $createRes = $this->post('/api/kms/contributor/knowledge', [
            'title' => 'Panduan Standar Keamanan Informasi SPBE',
            'summary' => 'Dokumen ini menjelaskan standar keamanan sistem informasi perangkat daerah secara terstruktur.',
            'category_id' => $this->category->category_id,
            'content_type' => 'pdf',
            'visibility' => 'public',
            'source_reference' => 'Perpres 95 Tahun 2018',
            'tags' => ['SPBE', 'Keamanan'],
            'pdf_file' => $pdf,
            'statement_letter' => $statementPdf,
        ], array_merge($this->bearerHeaders($this->contributorAToken), ['Accept' => 'application/json']));
        $createRes->assertStatus(201);
        $knowledgeId = $createRes->json('data.knowledge_id');
        $slug = $createRes->json('data.slug');
        $attachmentId = $createRes->json('data.attachments.0.attachment_id');

        // Public tidak boleh akses draft
        $this->getJson("/api/kms/public/knowledge/{$slug}", $this->bearerHeaders(null))->assertStatus(404);
        $this->getJson("/api/kms/attachments/{$attachmentId}/download", $this->bearerHeaders(null))->assertStatus(401);

        // Kontributor lain tidak boleh unduh lampiran draft milik orang lain
        $this->getJson("/api/kms/attachments/{$attachmentId}/download", $this->bearerHeaders($this->contributorBToken))->assertStatus(403);

        // 2. Submit (draft -> submitted)
        $submitRes = $this->postJson("/api/kms/contributor/knowledge/{$knowledgeId}/submit", [
            'contributor_notes' => 'Mohon direview untuk publikasi.',
        ], $this->bearerHeaders($this->contributorAToken));
        $submitRes->assertOk()->assertJsonPath('data.status', 'submitted');
        $submission1Id = $submitRes->json('data.submission_id');

        // 3. Admin assigns Reviewer SME (submitted -> under_review)
        $assignRes = $this->postJson("/api/kms/admin/submissions/{$submission1Id}/assign-reviewer", [
            'reviewer_id' => $this->reviewerSme->pengguna_id,
            'admin_notes' => 'Mohon validasi substansi teknis.',
        ], $this->bearerHeaders($this->adminToken));
        $assignRes->assertOk();
        $reviewId = $assignRes->json('data.review_id');

        // 4. SME starts review and requests revision (under_review -> revision_requested)
        $this->postJson("/api/kms/reviewer/assignments/{$reviewId}/start", [], $this->bearerHeaders($this->reviewerToken))->assertOk();
        $this->postJson("/api/kms/reviewer/assignments/{$reviewId}/evaluate", [
            'recommendation' => 'request_revision',
            'evaluation_scores' => ['originalitas' => 5, 'validitas' => 3, 'relevansi' => 5, 'struktur' => 4],
            'notes' => 'Mohon lengkapi daftar pustaka dan nomor peraturan gubernur terbaru.',
        ], $this->bearerHeaders($this->reviewerToken))->assertOk();

        $this->assertDatabaseHas('kms_knowledge', [
            'knowledge_id' => $knowledgeId,
            'status' => 'revision_requested',
        ]);

        // 5. Contributor edits & resubmits (revision_requested -> resubmitted)
        $this->postJson("/api/kms/contributor/knowledge/{$knowledgeId}", [
            'source_reference' => 'Perpres 95 Tahun 2018 & Pergub Bali Terbaru',
        ], $this->bearerHeaders($this->contributorAToken))->assertOk();

        $resubmitRes = $this->postJson("/api/kms/contributor/knowledge/{$knowledgeId}/resubmit", [
            'revision_summary' => 'Menambahkan referensi Pergub Bali terbaru sesuai catatan SME.',
        ], $this->bearerHeaders($this->contributorAToken));
        $resubmitRes->assertOk()->assertJsonPath('data.status', 'resubmitted');
        $submission2Id = $resubmitRes->json('data.submission_id');
        $this->assertNotSame($submission1Id, $submission2Id);

        // Antrean Admin BKPSDM hanya menampilkan siklus terbaru per pengetahuan (tidak dobel), sedangkan detail memuat seluruh siklus
        $this->getJson('/api/kms/admin/submissions', $this->bearerHeaders($this->adminToken))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.submission_id', $submission2Id)
            ->assertJsonPath('data.0.submission_cycle', 2);

        $this->getJson("/api/kms/admin/submissions/{$submission2Id}", $this->bearerHeaders($this->adminToken))
            ->assertOk()
            ->assertJsonCount(2, 'data.knowledge.submissions');

        // 6. Admin approves (resubmitted -> approved) then publishes (approved -> published)
        $this->postJson("/api/kms/admin/submissions/{$submission2Id}/approve", [
            'admin_notes' => 'Revisi lengkap dan disetujui.',
        ], $this->bearerHeaders($this->adminToken))->assertOk()->assertJsonPath('data.status', 'approved');

        $this->postJson("/api/kms/admin/knowledge/{$knowledgeId}/publish", [], $this->bearerHeaders($this->adminToken))
            ->assertOk()
            ->assertJsonPath('data.status', 'published');

        // Public kini dapat melihat detail & mengunduh lampiran
        $this->getJson("/api/kms/public/knowledge/{$slug}", $this->bearerHeaders(null))
            ->assertOk()
            ->assertJsonPath('data.current_version', 2);

        $this->getJson('/api/kms/public/home', $this->bearerHeaders(null))
            ->assertOk()
            ->assertJsonPath('data.stats.total_published', 1);

        $this->getJson('/api/kms/public/knowledge?q=Keamanan&content_type=pdf&sort=popular', $this->bearerHeaders(null))
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        $this->getJson('/api/kms/public/guidelines', $this->bearerHeaders(null))
            ->assertOk()
            ->assertJsonCount(4, 'data.sections');

        $downloadRes = $this->get("/api/kms/attachments/{$attachmentId}/download", $this->bearerHeaders(null));
        $downloadRes->assertOk();
        $this->assertStringContainsString('nosniff', (string) $downloadRes->headers->get('X-Content-Type-Options'));

        // 7. Admin archives (published -> archived) -> hilang dari public, lalu restore -> kembali tampil
        $this->postJson("/api/kms/admin/knowledge/{$knowledgeId}/archive", [
            'reason' => 'Regulasi diganti versi baru.',
        ], $this->bearerHeaders($this->adminToken))->assertOk()->assertJsonPath('data.status', 'archived');

        $this->getJson("/api/kms/public/knowledge/{$slug}", $this->bearerHeaders(null))->assertStatus(404);
        $this->getJson('/api/kms/attachments/' . $attachmentId . '/download', $this->bearerHeaders(null))->assertStatus(401);

        $this->postJson("/api/kms/admin/knowledge/{$knowledgeId}/restore", [], $this->bearerHeaders($this->adminToken))
            ->assertOk()
            ->assertJsonPath('data.status', 'published');

        $this->getJson("/api/kms/public/knowledge/{$slug}", $this->bearerHeaders(null))->assertOk();

        // Verifikasi riwayat revisi, siklus pengajuan, audit log, dan notifikasi tetap utuh
        $historyRes = $this->getJson("/api/kms/contributor/knowledge/{$knowledgeId}/history", $this->bearerHeaders($this->contributorAToken));
        $historyRes->assertOk();
        $this->assertCount(2, $historyRes->json('data.submissions'));
        $this->assertCount(2, $historyRes->json('data.revisions'));
        $this->assertGreaterThanOrEqual(7, count($historyRes->json('data.activity_logs')));
        $this->assertGreaterThanOrEqual(4, UserNotification::count());
        $kmsNotifications = UserNotification::where('type', 'like', 'kms_%')->get();
        $this->assertNotEmpty($kmsNotifications);
        foreach ($kmsNotifications as $notif) {
            $payload = $notif->data ?? [];
            $this->assertStringStartsWith('/kms/', (string) ($payload['route'] ?? ''));
            $this->assertSame($payload['route'] ?? null, $payload['url'] ?? null);
        }
    }

    public function test_upload_security_rejects_spoofed_pdf_and_oversized_files(): void
    {
        Storage::fake('private');

        // Kecilkan batas ukuran PDF lewat endpoint setting admin untuk membuktikan konfigurasi dinamis bekerja
        $this->putJson('/api/kms/admin/settings', [
            'settings' => [
                'pdf_max_size_kb' => 512,
            ],
        ], $this->bearerHeaders($this->adminToken))->assertOk();

        $draftRes = $this->postJson('/api/kms/contributor/knowledge', [
            'title' => 'Dokumen Uji Keamanan Upload PDF',
            'summary' => 'Deskripsi singkat dokumen untuk uji validasi upload berkas PDF.',
            'category_id' => $this->category->category_id,
            'content_type' => 'pdf',
        ], $this->bearerHeaders($this->contributorAToken));
        $draftRes->assertStatus(201);
        $knowledgeId = $draftRes->json('data.knowledge_id');

        // 1. File palsu ber-ekstensi .pdf namun isinya teks PHP/HTML (tanpa magic bytes %PDF-)
        $spoofed = UploadedFile::fake()->createWithContent('malicious.pdf', '<?php echo "hacked"; ?>');
        $this->postJson("/api/kms/contributor/knowledge/{$knowledgeId}/attachments", [
            'file' => $spoofed,
        ], $this->bearerHeaders($this->contributorAToken))->assertStatus(422);

        // 2. File PDF asli tapi ukuran 600 KB (> batas dinamis 512 KB)
        $oversizedContent = "%PDF-1.4\n" . str_repeat('A', 600 * 1024);
        $oversized = UploadedFile::fake()->createWithContent('besar.pdf', $oversizedContent);
        $this->postJson("/api/kms/contributor/knowledge/{$knowledgeId}/attachments", [
            'file' => $oversized,
        ], $this->bearerHeaders($this->contributorAToken))->assertStatus(422);

        $this->assertSame(0, KmsAttachment::where('knowledge_id', $knowledgeId)->count());
        $this->assertSame(512, KmsSetting::getValue('pdf_max_size_kb'));
    }

    public function test_authorization_prevents_idor_self_review_and_public_leak_of_internal_asn(): void
    {
        Storage::fake('private');
        $statementPdf = UploadedFile::fake()->createWithContent('surat-internal.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");

        // Kontributor A membuat draft
        $draftRes = $this->post('/api/kms/contributor/knowledge', [
            'title' => 'Pedoman Internal Penilaian Kinerja ASN',
            'summary' => 'Pedoman internal khusus ASN mengenai evaluasi kinerja tahunan.',
            'category_id' => $this->category->category_id,
            'content_type' => 'article',
            'visibility' => 'internal_asn',
            'content_body' => '<p>Isi pedoman internal kinerja pegawai negeri sipil kabupaten buleleng.</p>',
            'statement_letter' => $statementPdf,
        ], array_merge($this->bearerHeaders($this->contributorAToken), ['Accept' => 'application/json']))->assertStatus(201);
        $knowledgeId = $draftRes->json('data.knowledge_id');
        $slug = $draftRes->json('data.slug');

        // IDOR: Kontributor B tidak boleh melihat, mengubah, atau mengajukan draft Kontributor A
        $this->getJson("/api/kms/contributor/knowledge/{$knowledgeId}", $this->bearerHeaders($this->contributorBToken))->assertStatus(403);
        $this->postJson("/api/kms/contributor/knowledge/{$knowledgeId}", ['title' => 'Hijack'], $this->bearerHeaders($this->contributorBToken))->assertStatus(403);
        $this->postJson("/api/kms/contributor/knowledge/{$knowledgeId}/submit", [], $this->bearerHeaders($this->contributorBToken))->assertStatus(403);

        // Non-admin tidak boleh mengakses endpoint admin BKPSDM
        $this->getJson('/api/kms/admin/dashboard', $this->bearerHeaders($this->contributorAToken))->assertStatus(403);
        $this->getJson('/api/kms/admin/submissions', $this->bearerHeaders($this->reviewerToken))->assertStatus(403);

        // Kontributor A submit, Admin mencoba menunjuk Kontributor A sebagai reviewer dirinya sendiri (ditolak 422)
        $sub = $this->postJson("/api/kms/contributor/knowledge/{$knowledgeId}/submit", [], $this->bearerHeaders($this->contributorAToken))->assertOk();
        $submissionId = $sub->json('data.submission_id');

        $this->postJson("/api/kms/admin/submissions/{$submissionId}/assign-reviewer", [
            'reviewer_id' => $this->contributorA->pengguna_id,
        ], $this->bearerHeaders($this->adminToken))->assertStatus(422);

        // Admin approve & publish internal_asn
        $this->postJson("/api/kms/admin/submissions/{$submissionId}/approve", [
            'publish_now' => true,
        ], $this->bearerHeaders($this->adminToken))->assertOk();

        // Guest tidak boleh akses internal_asn, ASN login boleh akses
        $this->getJson("/api/kms/public/knowledge/{$slug}", $this->bearerHeaders(null))->assertStatus(401);
        $this->getJson("/api/kms/public/knowledge/{$slug}", $this->bearerHeaders($this->contributorBToken))->assertOk();

        // Admin dashboard, taxonomy, dan audit logs
        $this->getJson('/api/kms/admin/dashboard', $this->bearerHeaders($this->adminToken))
            ->assertOk()
            ->assertJsonPath('data.summary.published', 1);
        $this->getJson('/api/kms/admin/activity-logs', $this->bearerHeaders($this->adminToken))->assertOk();
    }

    public function test_only_admin_komunitas_can_contribute_while_regular_peserta_can_still_read_internal_asn(): void
    {
        // Admin Komunitas tetap berhak berkontribusi meski header peran aktif LMS sedang 'peserta'
        $capAdminKomunitas = $this->getJson(
            '/api/kms/me/capabilities',
            array_merge($this->bearerHeaders($this->contributorAToken), ['X-Active-Role' => 'peserta'])
        );
        $capAdminKomunitas->assertOk()->assertJsonPath('data.can_contribute', true);

        // Peserta biasa & Admin BKPSDM tanpa peran admin_komunitas tidak boleh membuat/mengajukan pengetahuan
        $this->getJson('/api/kms/me/capabilities', $this->bearerHeaders($this->regularPesertaToken))
            ->assertOk()
            ->assertJsonPath('data.can_contribute', false);
        $this->getJson('/api/kms/me/capabilities', $this->bearerHeaders($this->adminToken))
            ->assertOk()
            ->assertJsonPath('data.can_contribute', false);

        $this->getJson('/api/kms/contributor/knowledge', $this->bearerHeaders($this->regularPesertaToken))->assertStatus(403);
        $this->getJson('/api/kms/contributor/knowledge', $this->bearerHeaders($this->adminToken))->assertStatus(403);

        $payload = [
            'title' => 'Upaya Pengajuan oleh Peserta Non Admin Komunitas',
            'summary' => 'Ringkasan pengajuan uji coba pembatasan hak kontributor KMS.',
            'category_id' => $this->category->category_id,
            'content_type' => 'article',
            'content_body' => '<p>Isi materi uji.</p>',
        ];
        $this->postJson('/api/kms/contributor/knowledge', $payload, $this->bearerHeaders($this->regularPesertaToken))->assertStatus(403);
        $this->postJson('/api/kms/contributor/knowledge', $payload, $this->bearerHeaders($this->adminToken))->assertStatus(403);

        // Admin Komunitas membuat dan Admin BKPSDM mempublikasikan materi internal_asn -> Peserta biasa tetap boleh membaca
        Storage::fake('private');
        $statementPdf = UploadedFile::fake()->createWithContent('surat-komunitas.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");

        $created = $this->post('/api/kms/contributor/knowledge', [
            'title' => 'Panduan Internal ASN oleh Admin Komunitas',
            'summary' => 'Materi internal ASN yang diajukan resmi oleh Admin Komunitas.',
            'category_id' => $this->category->category_id,
            'content_type' => 'article',
            'visibility' => 'internal_asn',
            'content_body' => '<p>Konten internal ASN terverifikasi.</p>',
            'statement_letter' => $statementPdf,
        ], array_merge($this->bearerHeaders($this->contributorAToken), ['Accept' => 'application/json']))->assertStatus(201);

        $knowledgeId = $created->json('data.knowledge_id');
        $slug = $created->json('data.slug');

        $sub = $this->postJson("/api/kms/contributor/knowledge/{$knowledgeId}/submit", [], $this->bearerHeaders($this->contributorAToken))->assertOk();
        $this->postJson("/api/kms/admin/submissions/{$sub->json('data.submission_id')}/approve", [
            'publish_now' => true,
        ], $this->bearerHeaders($this->adminToken))->assertOk();

        $this->getJson("/api/kms/public/knowledge/{$slug}", $this->bearerHeaders($this->regularPesertaToken))->assertOk();
    }

    public function test_mandatory_statement_letter_rule_and_admin_bkpsdm_preview_authorization(): void
    {
        Storage::fake('private');

        // 1. Draft boleh disimpan terlebih dahulu tanpa Surat Pernyataan
        $draftRes = $this->postJson('/api/kms/contributor/knowledge', [
            'title' => 'Panduan Tata Naskah Dinas Elektronik Buleleng',
            'summary' => 'Panduan penerapan tata naskah dinas elektronik untuk seluruh perangkat daerah.',
            'category_id' => $this->category->category_id,
            'content_type' => 'article',
            'visibility' => 'public',
            'content_body' => '<p>Materi lengkap tata naskah dinas elektronik sesuai standar kearsipan nasional.</p>',
        ], $this->bearerHeaders($this->contributorAToken))->assertStatus(201);

        $knowledgeId = $draftRes->json('data.knowledge_id');
        $slug = $draftRes->json('data.slug');

        // 2. Pengajuan tanpa Surat Pernyataan wajib ditolak (422)
        $this->postJson("/api/kms/contributor/knowledge/{$knowledgeId}/submit", [], $this->bearerHeaders($this->contributorAToken))
            ->assertStatus(422)
            ->assertJsonFragment([
                'message' => 'Surat Pernyataan keabsahan materi (PDF) wajib diunggah sebelum mengajukan materi ke Admin BKPSDM.',
            ]);

        // 3. Berkas palsu bukan PDF ditolak
        $spoofed = UploadedFile::fake()->createWithContent('surat-palsu.pdf', '<html>bukan pdf</html>');
        $this->post("/api/kms/contributor/knowledge/{$knowledgeId}/statement-letter", [
            'statement_letter' => $spoofed,
        ], array_merge($this->bearerHeaders($this->contributorAToken), ['Accept' => 'application/json']))
            ->assertStatus(422);

        // 4. Unggah Surat Pernyataan PDF yang sah -> lalu ganti dengan berkas baru pada versi sama
        $statement1 = UploadedFile::fake()->createWithContent('surat-pernyataan-v1.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
        $this->post("/api/kms/contributor/knowledge/{$knowledgeId}/statement-letter", [
            'statement_letter' => $statement1,
        ], array_merge($this->bearerHeaders($this->contributorAToken), ['Accept' => 'application/json']))
            ->assertStatus(201)
            ->assertJsonPath('data.attachment_type', KmsAttachment::TYPE_STATEMENT_LETTER);

        $statement2 = UploadedFile::fake()->createWithContent('surat-pernyataan-final.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
        $upload2Res = $this->post("/api/kms/contributor/knowledge/{$knowledgeId}/statement-letter", [
            'statement_letter' => $statement2,
        ], array_merge($this->bearerHeaders($this->contributorAToken), ['Accept' => 'application/json']))
            ->assertStatus(201);

        $statementLetterId = $upload2Res->json('data.attachment_id');
        $this->assertSame(
            1,
            KmsAttachment::where('knowledge_id', $knowledgeId)
                ->where('attachment_type', KmsAttachment::TYPE_STATEMENT_LETTER)
                ->count()
        );

        // 5. Submit sekarang berhasil
        $submitRes = $this->postJson("/api/kms/contributor/knowledge/{$knowledgeId}/submit", [
            'contributor_notes' => 'Surat pernyataan telah dilampirkan.',
        ], $this->bearerHeaders($this->contributorAToken))->assertOk();
        $submissionId = $submitRes->json('data.submission_id');

        // 6. Admin BKPSDM melihat Surat Pernyataan pada antrean & detail pengajuan
        $this->getJson('/api/kms/admin/submissions', $this->bearerHeaders($this->adminToken))
            ->assertOk()
            ->assertJsonPath('data.0.knowledge.statement_letter.attachment_id', $statementLetterId);

        $this->getJson("/api/kms/admin/submissions/{$submissionId}", $this->bearerHeaders($this->adminToken))
            ->assertOk()
            ->assertJsonPath('data.knowledge.statement_letter.attachment_id', $statementLetterId)
            ->assertJsonPath('data.knowledge.statement_letter.original_name', 'surat-pernyataan-final.pdf');

        // 7. Admin BKPSDM dapat mempratinjau Surat Pernyataan via header Bearer maupun query token iframe
        $previewRes = $this->get("/api/kms/attachments/{$statementLetterId}/preview", $this->bearerHeaders($this->adminToken));
        $previewRes->assertOk();
        $this->assertStringContainsString('inline;', (string) $previewRes->headers->get('Content-Disposition'));
        $this->assertStringContainsString('nosniff', (string) $previewRes->headers->get('X-Content-Type-Options'));

        $this->get("/api/kms/attachments/{$statementLetterId}/preview?token=" . urlencode($this->adminToken), $this->bearerHeaders(null))
            ->assertOk();

        // Kontributor pemilik juga dapat mempratinjau suratnya sendiri
        $this->get("/api/kms/attachments/{$statementLetterId}/preview", $this->bearerHeaders($this->contributorAToken))
            ->assertOk();

        // 8. Setelah dipublikasikan sebagai public, Surat Pernyataan tetap privat dan tidak bocor ke publik/peserta/kontributor lain
        $this->postJson("/api/kms/admin/submissions/{$submissionId}/approve", [
            'publish_now' => true,
        ], $this->bearerHeaders($this->adminToken))->assertOk();

        $publicDetail = $this->getJson("/api/kms/public/knowledge/{$slug}", $this->bearerHeaders(null))->assertOk();
        $this->assertCount(0, $publicDetail->json('data.attachments'));
        $this->assertArrayNotHasKey('statement_letter', $publicDetail->json('data'));

        $this->getJson("/api/kms/attachments/{$statementLetterId}/preview", $this->bearerHeaders(null))->assertStatus(401);
        $this->getJson("/api/kms/attachments/{$statementLetterId}/preview", $this->bearerHeaders($this->regularPesertaToken))->assertStatus(403);
        $this->getJson("/api/kms/attachments/{$statementLetterId}/preview", $this->bearerHeaders($this->contributorBToken))->assertStatus(403);

        // Unduhan Surat Pernyataan oleh Admin BKPSDM tidak menambah downloads_count materi publik
        $this->get("/api/kms/attachments/{$statementLetterId}/download", $this->bearerHeaders($this->adminToken))->assertOk();
        $this->assertDatabaseHas('kms_knowledge', [
            'knowledge_id' => $knowledgeId,
            'downloads_count' => 0,
        ]);
    }

    public function test_contributor_can_upload_and_remove_knowledge_thumbnail(): void
    {
        Storage::fake('public');

        $thumb = UploadedFile::fake()->image('cover.png', 800, 450);

        $createRes = $this->post('/api/kms/contributor/knowledge', [
            'title' => 'Panduan Pembuatan Thumbnail Pengetahuan',
            'summary' => 'Deskripsi lengkap mengenai upload thumbnail dan konversi WebP di KMS.',
            'category_id' => $this->category->category_id,
            'content_type' => 'article',
            'content_body' => '<p>Materi artikel dengan thumbnail kustom.</p>',
            'thumbnail' => $thumb,
        ], array_merge($this->bearerHeaders($this->contributorAToken), ['Accept' => 'application/json']));

        $createRes->assertStatus(201);
        $knowledgeId = $createRes->json('data.knowledge_id');
        $thumbPath = $createRes->json('data.thumbnail_path');
        $thumbUrl = $createRes->json('data.thumbnail_url');

        $this->assertNotEmpty($thumbPath);
        $this->assertStringStartsWith('kms_thumbnails/', (string) $thumbPath);
        $this->assertStringContainsString('/storage/kms_thumbnails/', (string) $thumbUrl);
        Storage::disk('public')->assertExists($thumbPath);

        $removeRes = $this->post('/api/kms/contributor/knowledge/' . $knowledgeId, [
            'remove_thumbnail' => '1',
        ], array_merge($this->bearerHeaders($this->contributorAToken), ['Accept' => 'application/json']));

        $removeRes->assertOk();
        $this->assertNull($removeRes->json('data.thumbnail_path'));
        $this->assertNull($removeRes->json('data.thumbnail_url'));
        Storage::disk('public')->assertMissing($thumbPath);
    }

    public function test_admin_komunitas_can_edit_and_delete_own_submitted_knowledge_while_blocking_other_contributors(): void
    {
        Storage::fake('private');
        $statementPdf = UploadedFile::fake()->createWithContent('surat-pernyataan.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");

        $createRes = $this->post('/api/kms/contributor/knowledge', [
            'title' => 'Pengetahuan Awal Admin Komunitas',
            'summary' => 'Ringkasan pengetahuan yang akan diajukan lalu diedit dan dihapus pemiliknya.',
            'category_id' => $this->category->category_id,
            'content_type' => 'article',
            'content_body' => '<p>Isi awal artikel pengetahuan resmi untuk Admin Komunitas Kabupaten Buleleng agar memenuhi panjang minimal.</p>',
            'statement_letter' => $statementPdf,
        ], array_merge($this->bearerHeaders($this->contributorAToken), ['Accept' => 'application/json']))
            ->assertStatus(201);

        $knowledgeId = $createRes->json('data.knowledge_id');

        $this->postJson("/api/kms/contributor/knowledge/{$knowledgeId}/submit", [], $this->bearerHeaders($this->contributorAToken))
            ->assertOk()
            ->assertJsonPath('data.status', 'submitted');

        // Pemilik edit saat submitted -> status kembali ke draft dan wajib diajukan ulang
        $editSubmittedRes = $this->postJson("/api/kms/contributor/knowledge/{$knowledgeId}", [
            'title' => 'Pengetahuan Sudah Diedit Saat Submitted',
        ], $this->bearerHeaders($this->contributorAToken))
            ->assertOk()
            ->assertJsonPath('data.title', 'Pengetahuan Sudah Diedit Saat Submitted')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('requires_resubmission', true);

        // Saat kembali ke draft, antrean Admin BKPSDM tidak menampilkan pengajuan yang belum diajukan ulang
        $this->getJson('/api/kms/admin/submissions', $this->bearerHeaders($this->adminToken))
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        // Pemilik mengajukan ulang -> masuk kembali ke antrean Admin BKPSDM sebagai resubmitted siklus #2
        $resubmit1 = $this->postJson("/api/kms/contributor/knowledge/{$knowledgeId}/resubmit", [
            'revision_summary' => 'Memperbarui judul pengetahuan sebelum divalidasi oleh Admin BKPSDM.',
        ], $this->bearerHeaders($this->contributorAToken))
            ->assertOk()
            ->assertJsonPath('data.status', 'resubmitted')
            ->assertJsonPath('data.submission_cycle', 2)
            ->assertJsonPath('data.revision_number', 2);

        $submission2Id = $resubmit1->json('data.submission_id');
        $this->getJson('/api/kms/admin/submissions', $this->bearerHeaders($this->adminToken))
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        // Admin BKPSDM menyetujui & mempublikasikan -> tampil di repository publik
        $this->postJson("/api/kms/admin/submissions/{$submission2Id}/approve", [
            'publish_now' => true,
        ], $this->bearerHeaders($this->adminToken))
            ->assertOk()
            ->assertJsonPath('data.status', 'published');

        $slugV2 = $editSubmittedRes->json('data.slug');
        $this->getJson("/api/kms/public/knowledge/{$slugV2}", $this->bearerHeaders(null))
            ->assertOk()
            ->assertJsonPath('data.current_version', 2);

        // Pemilik mengedit saat status published -> langsung turun ke draft dan tidak lagi tayang di publik
        $editPublishedRes = $this->postJson("/api/kms/contributor/knowledge/{$knowledgeId}", [
            'title' => 'Pengetahuan Sudah Diedit Saat Published',
        ], $this->bearerHeaders($this->contributorAToken))
            ->assertOk()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('requires_resubmission', true);

        $slugV3 = $editPublishedRes->json('data.slug');
        $this->getJson("/api/kms/public/knowledge/{$slugV2}", $this->bearerHeaders(null))->assertStatus(404);
        $this->getJson("/api/kms/public/knowledge/{$slugV3}", $this->bearerHeaders(null))->assertStatus(404);

        // Pemilik wajib mengajukan ulang dan Admin BKPSDM memvalidasi kembali sebelum tayang lagi
        $resubmit2 = $this->postJson("/api/kms/contributor/knowledge/{$knowledgeId}/resubmit", [
            'revision_summary' => 'Pembaruan judul dan isi artikel pasca publikasi untuk validasi ulang.',
        ], $this->bearerHeaders($this->contributorAToken))
            ->assertOk()
            ->assertJsonPath('data.status', 'resubmitted')
            ->assertJsonPath('data.submission_cycle', 3)
            ->assertJsonPath('data.revision_number', 3);

        $this->postJson('/api/kms/admin/submissions/' . $resubmit2->json('data.submission_id') . '/approve', [
            'publish_now' => true,
        ], $this->bearerHeaders($this->adminToken))
            ->assertOk()
            ->assertJsonPath('data.status', 'published');

        $this->getJson("/api/kms/public/knowledge/{$slugV3}", $this->bearerHeaders(null))
            ->assertOk()
            ->assertJsonPath('data.title', 'Pengetahuan Sudah Diedit Saat Published')
            ->assertJsonPath('data.current_version', 3);

        // Admin Komunitas lain tetap ditolak (403)
        $this->postJson("/api/kms/contributor/knowledge/{$knowledgeId}", [
            'title' => 'Upaya Edit Kontributor Lain',
        ], $this->bearerHeaders($this->contributorBToken))->assertStatus(403);
        $this->deleteJson("/api/kms/contributor/knowledge/{$knowledgeId}", [], $this->bearerHeaders($this->contributorBToken))
            ->assertStatus(403);

        // Pemilik boleh menghapus pengetahuan yang sudah diajukan
        $this->deleteJson("/api/kms/contributor/knowledge/{$knowledgeId}", [], $this->bearerHeaders($this->contributorAToken))
            ->assertOk();

        $this->assertSoftDeleted('kms_knowledge', ['knowledge_id' => $knowledgeId]);
        $this->assertDatabaseHas('kms_activity_logs', [
            'knowledge_id' => $knowledgeId,
            'action' => 'DELETED_BY_CONTRIBUTOR',
        ]);

        // Tidak lagi tampil di antrean Admin BKPSDM
        $this->getJson('/api/kms/admin/submissions', $this->bearerHeaders($this->adminToken))
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }
}
