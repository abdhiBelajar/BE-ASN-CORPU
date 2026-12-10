<?php

namespace App\Services\Kms;

use App\Exceptions\KmsWorkflowException;
use App\Models\Kms\KmsActivityLog;
use App\Models\Kms\KmsKnowledge;
use App\Models\Kms\KmsReview;
use App\Models\Kms\KmsReviewer;
use App\Models\Kms\KmsRevision;
use App\Models\Kms\KmsSubmission;
use App\Models\Kms\KmsTag;
use App\Models\Pengguna;
use App\Services\LogAktivitasService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Mesin status terpusat untuk seluruh siklus hidup 9 status konten KMS.
 */
class KmsWorkflowService
{
    /**
     * Peta transisi status yang diizinkan sesuai rancangan 02-business-process.md.
     *
     * @var array<string, array<int, string>>
     */
    public const ALLOWED_TRANSITIONS = [
        KmsKnowledge::STATUS_DRAFT => [
            KmsKnowledge::STATUS_SUBMITTED,
            KmsKnowledge::STATUS_RESUBMITTED,
        ],
        KmsKnowledge::STATUS_SUBMITTED => [
            KmsKnowledge::STATUS_UNDER_REVIEW,
            KmsKnowledge::STATUS_REVISION_REQUESTED,
            KmsKnowledge::STATUS_APPROVED,
            KmsKnowledge::STATUS_REJECTED,
            KmsKnowledge::STATUS_DRAFT,
        ],
        KmsKnowledge::STATUS_UNDER_REVIEW => [
            KmsKnowledge::STATUS_REVISION_REQUESTED,
            KmsKnowledge::STATUS_APPROVED,
            KmsKnowledge::STATUS_REJECTED,
            KmsKnowledge::STATUS_DRAFT,
        ],
        KmsKnowledge::STATUS_REVISION_REQUESTED => [
            KmsKnowledge::STATUS_RESUBMITTED,
        ],
        KmsKnowledge::STATUS_RESUBMITTED => [
            KmsKnowledge::STATUS_UNDER_REVIEW,
            KmsKnowledge::STATUS_REVISION_REQUESTED,
            KmsKnowledge::STATUS_APPROVED,
            KmsKnowledge::STATUS_REJECTED,
            KmsKnowledge::STATUS_DRAFT,
        ],
        KmsKnowledge::STATUS_APPROVED => [
            KmsKnowledge::STATUS_PUBLISHED,
            KmsKnowledge::STATUS_DRAFT,
        ],
        KmsKnowledge::STATUS_PUBLISHED => [
            KmsKnowledge::STATUS_ARCHIVED,
            KmsKnowledge::STATUS_DRAFT,
        ],
        KmsKnowledge::STATUS_ARCHIVED => [
            KmsKnowledge::STATUS_PUBLISHED,
            KmsKnowledge::STATUS_DRAFT,
        ],
        KmsKnowledge::STATUS_REJECTED => [
            KmsKnowledge::STATUS_DRAFT,
        ],
    ];

    public function __construct(
        protected KmsSanitizerService $sanitizer,
        protected KmsGuidelineService $guidelines,
        protected KmsNotificationService $notifications,
    ) {}

    public function createDraft(Pengguna $contributor, array $data): KmsKnowledge
    {
        return DB::transaction(function () use ($contributor, $data) {
            $sanitized = $this->prepareContentFields($data);

            $knowledge = KmsKnowledge::create([
                'document_code' => $this->generateDocumentCode(),
                'contributor_id' => $contributor->pengguna_id,
                'category_id' => (int) $data['category_id'],
                'title' => trim((string) $data['title']),
                'slug' => $this->generateUniqueSlug((string) $data['title']),
                'summary' => trim((string) $data['summary']),
                'content_body' => $sanitized['content_body'],
                'content_type' => $data['content_type'],
                'youtube_url' => $sanitized['youtube_url'],
                'youtube_video_id' => $sanitized['youtube_video_id'],
                'external_url' => $sanitized['external_url'],
                'source_reference' => isset($data['source_reference']) ? trim((string) $data['source_reference']) : null,
                'thumbnail_path' => $data['thumbnail_path'] ?? null,
                'contributor_unit_kerja' => $contributor->unit_kerja,
                'status' => KmsKnowledge::STATUS_DRAFT,
                'visibility' => $data['visibility'] ?? KmsKnowledge::VISIBILITY_PUBLIC,
                'current_version' => 1,
            ]);

            if (isset($data['tags']) && is_array($data['tags'])) {
                $this->syncTags($knowledge, $data['tags']);
            }

            $this->recordLog(
                knowledge: $knowledge,
                actor: $contributor,
                actorRole: 'contributor',
                action: 'CREATED_DRAFT',
                fromStatus: null,
                toStatus: KmsKnowledge::STATUS_DRAFT,
                description: "Membuat draft pengetahuan \"{$knowledge->title}\".",
                newValues: ['title' => $knowledge->title, 'content_type' => $knowledge->content_type]
            );

            return $knowledge->fresh(['category', 'tags', 'attachments', 'statementLetter', 'contributor']);
        });
    }

    public function resetToDraftIfPostSubmission(KmsKnowledge $knowledge, Pengguna $contributor, string $reason): KmsKnowledge
    {
        return DB::transaction(function () use ($knowledge, $contributor, $reason) {
            $locked = KmsKnowledge::query()->where('knowledge_id', $knowledge->knowledge_id)->lockForUpdate()->firstOrFail();

            if (in_array($locked->status, [KmsKnowledge::STATUS_DRAFT, KmsKnowledge::STATUS_REVISION_REQUESTED], true)) {
                return $locked;
            }

            $fromStatus = $locked->status;
            $this->assertTransitionAllowed($fromStatus, KmsKnowledge::STATUS_DRAFT);

            $locked->update($this->postSubmissionResetAttributes());
            $this->cancelOpenReviews($locked);

            $this->recordLog(
                knowledge: $locked,
                actor: $contributor,
                actorRole: 'contributor',
                action: 'REOPENED_FOR_REVALIDATION',
                fromStatus: $fromStatus,
                toStatus: KmsKnowledge::STATUS_DRAFT,
                description: $reason
            );

            return $locked->fresh(['category', 'tags', 'attachments', 'statementLetter', 'contributor']);
        });
    }

    public function updateEditable(KmsKnowledge $knowledge, Pengguna $contributor, array $data): KmsKnowledge
    {
        return DB::transaction(function () use ($knowledge, $contributor, $data) {
            $locked = KmsKnowledge::query()->where('knowledge_id', $knowledge->knowledge_id)->lockForUpdate()->firstOrFail();

            $fromStatus = $locked->status;
            $requiresRevalidation = !in_array($fromStatus, [KmsKnowledge::STATUS_DRAFT, KmsKnowledge::STATUS_REVISION_REQUESTED], true);
            if ($requiresRevalidation) {
                $this->assertTransitionAllowed($fromStatus, KmsKnowledge::STATUS_DRAFT);
            }

            $oldSnapshot = $locked->only(['title', 'summary', 'category_id', 'content_type', 'visibility']);
            $sanitized = $this->prepareContentFields($data, $locked);

            $title = array_key_exists('title', $data) ? trim((string) $data['title']) : $locked->title;
            $slug = $title !== $locked->title
                ? $this->generateUniqueSlug($title, $locked->knowledge_id)
                : $locked->slug;

            $attributes = [
                'category_id' => $data['category_id'] ?? $locked->category_id,
                'title' => $title,
                'slug' => $slug,
                'summary' => array_key_exists('summary', $data) ? trim((string) $data['summary']) : $locked->summary,
                'content_body' => $sanitized['content_body'],
                'content_type' => $data['content_type'] ?? $locked->content_type,
                'youtube_url' => $sanitized['youtube_url'],
                'youtube_video_id' => $sanitized['youtube_video_id'],
                'external_url' => $sanitized['external_url'],
                'source_reference' => array_key_exists('source_reference', $data)
                    ? (is_null($data['source_reference']) ? null : trim((string) $data['source_reference']))
                    : $locked->source_reference,
                'thumbnail_path' => array_key_exists('thumbnail_path', $data) ? $data['thumbnail_path'] : $locked->thumbnail_path,
                'visibility' => $data['visibility'] ?? $locked->visibility,
            ];

            if ($requiresRevalidation) {
                $attributes = array_merge($attributes, $this->postSubmissionResetAttributes());
            }

            $locked->update($attributes);

            if ($requiresRevalidation) {
                $this->cancelOpenReviews($locked);
            }

            if (array_key_exists('tags', $data) && is_array($data['tags'])) {
                $this->syncTags($locked, $data['tags']);
            }

            $description = $requiresRevalidation
                ? "Memperbarui konten \"{$locked->title}\" (dari {$fromStatus} ke draft) sehingga memerlukan pengajuan ulang dan validasi kembali oleh Admin BKPSDM."
                : "Memperbarui konten \"{$locked->title}\" pada status {$locked->status}.";

            $this->recordLog(
                knowledge: $locked,
                actor: $contributor,
                actorRole: 'contributor',
                action: 'UPDATED_CONTENT',
                fromStatus: $fromStatus,
                toStatus: $locked->status,
                description: $description,
                oldValues: $oldSnapshot,
                newValues: $locked->only(['title', 'summary', 'category_id', 'content_type', 'visibility'])
            );

            return $locked->fresh(['category', 'tags', 'attachments', 'statementLetter', 'contributor']);
        });
    }

    public function submit(KmsKnowledge $knowledge, Pengguna $contributor, ?string $notes = null): KmsSubmission
    {
        return DB::transaction(function () use ($knowledge, $contributor, $notes) {
            $locked = KmsKnowledge::query()->where('knowledge_id', $knowledge->knowledge_id)->lockForUpdate()->firstOrFail();

            $fromStatus = $locked->status;
            $nextCycle = ((int) KmsSubmission::where('knowledge_id', $locked->knowledge_id)->max('submission_cycle')) + 1;
            $isSubsequentCycle = $nextCycle > 1;
            $targetStatus = $isSubsequentCycle ? KmsKnowledge::STATUS_RESUBMITTED : KmsKnowledge::STATUS_SUBMITTED;

            $this->assertTransitionAllowed($fromStatus, $targetStatus);
            $this->assertReadyForSubmission($locked);

            $nextVersion = $isSubsequentCycle ? $locked->current_version + 1 : $locked->current_version;

            $locked->update([
                'status' => $targetStatus,
                'current_version' => $nextVersion,
                'rejection_reason' => null,
            ]);

            $this->createRevisionSnapshot(
                $locked,
                $contributor,
                $isSubsequentCycle ? 'Pengajuan ulang setelah perubahan konten' : 'Pengajuan awal'
            );

            $submission = KmsSubmission::create([
                'knowledge_id' => $locked->knowledge_id,
                'submitted_by' => $contributor->pengguna_id,
                'submission_cycle' => $nextCycle,
                'revision_number' => $nextVersion,
                'status' => $targetStatus,
                'contributor_notes' => $notes ? trim($notes) : null,
            ]);

            $this->recordLog(
                knowledge: $locked,
                actor: $contributor,
                actorRole: 'contributor',
                action: $isSubsequentCycle ? 'RESUBMITTED' : 'SUBMITTED',
                fromStatus: $fromStatus,
                toStatus: $targetStatus,
                description: $isSubsequentCycle
                    ? "Mengirim ulang \"{$locked->title}\" (versi {$nextVersion}, siklus #{$nextCycle}) ke Admin BKPSDM."
                    : "Mengajukan \"{$locked->title}\" (siklus #{$nextCycle}) ke Admin BKPSDM."
            );

            $this->notifications->notifyAdminsOnSubmission($locked->loadMissing('contributor'), $submission);

            return $submission->fresh(['knowledge', 'submitter']);
        });
    }

    public function resubmit(KmsKnowledge $knowledge, Pengguna $contributor, string $revisionSummary, ?string $notes = null): KmsSubmission
    {
        return DB::transaction(function () use ($knowledge, $contributor, $revisionSummary, $notes) {
            $locked = KmsKnowledge::query()->where('knowledge_id', $knowledge->knowledge_id)->lockForUpdate()->firstOrFail();

            $this->assertTransitionAllowed($locked->status, KmsKnowledge::STATUS_RESUBMITTED);
            if (
                $locked->status === KmsKnowledge::STATUS_DRAFT
                && KmsSubmission::where('knowledge_id', $locked->knowledge_id)->doesntExist()
            ) {
                throw new KmsWorkflowException('Draft awal harus diajukan melalui submit pertama kali.', 422);
            }
            $this->assertReadyForSubmission($locked);

            $fromStatus = $locked->status;
            $nextVersion = $locked->current_version + 1;
            $nextCycle = ((int) KmsSubmission::where('knowledge_id', $locked->knowledge_id)->max('submission_cycle')) + 1;

            $locked->update([
                'status' => KmsKnowledge::STATUS_RESUBMITTED,
                'current_version' => $nextVersion,
                'rejection_reason' => null,
            ]);

            $this->createRevisionSnapshot($locked, $contributor, trim($revisionSummary));

            $submission = KmsSubmission::create([
                'knowledge_id' => $locked->knowledge_id,
                'submitted_by' => $contributor->pengguna_id,
                'submission_cycle' => $nextCycle,
                'revision_number' => $nextVersion,
                'status' => KmsKnowledge::STATUS_RESUBMITTED,
                'contributor_notes' => $notes ? trim($notes) : trim($revisionSummary),
            ]);

            $this->recordLog(
                knowledge: $locked,
                actor: $contributor,
                actorRole: 'contributor',
                action: 'RESUBMITTED',
                fromStatus: $fromStatus,
                toStatus: KmsKnowledge::STATUS_RESUBMITTED,
                description: "Mengirim ulang perbaikan \"{$locked->title}\" (versi {$nextVersion}, siklus #{$nextCycle}).",
                newValues: ['revision_summary' => trim($revisionSummary), 'version' => $nextVersion]
            );

            $this->notifications->notifyAdminsOnSubmission($locked->loadMissing('contributor'), $submission);

            return $submission->fresh(['knowledge', 'submitter']);
        });
    }

    public function assignReviewer(KmsSubmission $submission, Pengguna $admin, string $reviewerId, ?string $adminNotes = null): KmsReview
    {
        return DB::transaction(function () use ($submission, $admin, $reviewerId, $adminNotes) {
            $lockedKnowledge = KmsKnowledge::query()->where('knowledge_id', $submission->knowledge_id)->lockForUpdate()->firstOrFail();
            $this->assertTransitionAllowed($lockedKnowledge->status, KmsKnowledge::STATUS_UNDER_REVIEW);

            if ((string) $lockedKnowledge->contributor_id === (string) $reviewerId) {
                throw new KmsWorkflowException('Kontributor tidak boleh ditugaskan sebagai reviewer atas pengetahuannya sendiri.', 422);
            }

            $reviewerProfile = KmsReviewer::query()
                ->where('pengguna_id', $reviewerId)
                ->where('is_active', true)
                ->first();

            if (!$reviewerProfile) {
                throw new KmsWorkflowException('Pengguna yang dipilih bukan Reviewer SME aktif pada daftar reviewer KMS.', 422);
            }

            $reviewerUser = Pengguna::query()->where('pengguna_id', $reviewerId)->where('status', 'aktif')->first();
            if (!$reviewerUser) {
                throw new KmsWorkflowException('Akun reviewer sedang tidak aktif.', 422);
            }

            // Batalkan penugasan aktif sebelumnya pada submission yang sama bila ada pergantian reviewer.
            KmsReview::query()
                ->where('submission_id', $submission->submission_id)
                ->whereIn('status', [KmsReview::STATUS_ASSIGNED, KmsReview::STATUS_IN_PROGRESS])
                ->update(['status' => KmsReview::STATUS_CANCELLED]);

            $fromStatus = $lockedKnowledge->status;
            $lockedKnowledge->update(['status' => KmsKnowledge::STATUS_UNDER_REVIEW]);

            $submission->update([
                'status' => KmsKnowledge::STATUS_UNDER_REVIEW,
                'admin_notes' => $adminNotes ? trim($adminNotes) : $submission->admin_notes,
                'triaged_by' => $admin->pengguna_id,
                'triaged_at' => now(),
            ]);

            $review = KmsReview::create([
                'submission_id' => $submission->submission_id,
                'knowledge_id' => $lockedKnowledge->knowledge_id,
                'reviewer_id' => $reviewerId,
                'assigned_by' => $admin->pengguna_id,
                'status' => KmsReview::STATUS_ASSIGNED,
                'assigned_at' => now(),
            ]);

            $this->recordLog(
                knowledge: $lockedKnowledge,
                actor: $admin,
                actorRole: 'admin_bkpsdm',
                action: 'ASSIGNED_REVIEWER',
                fromStatus: $fromStatus,
                toStatus: KmsKnowledge::STATUS_UNDER_REVIEW,
                description: "Menugaskan Reviewer SME ({$reviewerUser->nama_lengkap}) untuk \"{$lockedKnowledge->title}\".",
                newValues: ['reviewer_id' => $reviewerId, 'submission_id' => $submission->submission_id],
                forwardToSystemAudit: true
            );

            $this->notifications->notifyReviewerAssigned($lockedKnowledge, $review);

            return $review->fresh(['reviewer', 'submission', 'knowledge']);
        });
    }

    public function startReview(KmsReview $review, Pengguna $reviewer): KmsReview
    {
        if ($review->status === KmsReview::STATUS_IN_PROGRESS) {
            return $review;
        }

        if ($review->status !== KmsReview::STATUS_ASSIGNED) {
            throw new KmsWorkflowException('Penugasan review ini tidak berada pada status assigned.', 409);
        }

        $review->update([
            'status' => KmsReview::STATUS_IN_PROGRESS,
            'started_at' => now(),
        ]);

        $this->recordLog(
            knowledge: $review->knowledge,
            actor: $reviewer,
            actorRole: 'reviewer',
            action: 'REVIEW_STARTED',
            fromStatus: $review->knowledge?->status,
            toStatus: $review->knowledge?->status,
            description: "Reviewer {$reviewer->nama_lengkap} mulai memeriksa materi."
        );

        return $review->fresh();
    }

    public function evaluateReview(
        KmsReview $review,
        Pengguna $reviewer,
        string $recommendation,
        string $notes,
        ?array $evaluationScores = null
    ): KmsReview {
        return DB::transaction(function () use ($review, $reviewer, $recommendation, $notes, $evaluationScores) {
            $lockedReview = KmsReview::query()->where('review_id', $review->review_id)->lockForUpdate()->firstOrFail();

            if (!in_array($lockedReview->status, [KmsReview::STATUS_ASSIGNED, KmsReview::STATUS_IN_PROGRESS], true)) {
                throw new KmsWorkflowException('Evaluasi review sudah selesai atau dibatalkan.', 409);
            }

            $lockedKnowledge = KmsKnowledge::query()->where('knowledge_id', $lockedReview->knowledge_id)->lockForUpdate()->firstOrFail();
            if ($lockedKnowledge->status !== KmsKnowledge::STATUS_UNDER_REVIEW) {
                throw new KmsWorkflowException("Pengetahuan saat ini berstatus '{$lockedKnowledge->status}', bukan under_review.", 409);
            }

            $cleanNotes = trim($notes);
            if (mb_strlen($cleanNotes) < 10) {
                throw new KmsWorkflowException('Catatan evaluasi reviewer minimal 10 karakter.', 422);
            }

            $lockedReview->update([
                'status' => KmsReview::STATUS_COMPLETED,
                'recommendation' => $recommendation,
                'evaluation_scores' => $evaluationScores,
                'notes' => $cleanNotes,
                'started_at' => $lockedReview->started_at ?? now(),
                'reviewed_at' => now(),
            ]);

            if ($recommendation === KmsReview::RECOMMENDATION_REQUEST_REVISION) {
                $this->assertTransitionAllowed($lockedKnowledge->status, KmsKnowledge::STATUS_REVISION_REQUESTED);

                $lockedKnowledge->update([
                    'status' => KmsKnowledge::STATUS_REVISION_REQUESTED,
                ]);
                $lockedReview->submission?->update([
                    'status' => KmsKnowledge::STATUS_REVISION_REQUESTED,
                    'admin_notes' => $cleanNotes,
                ]);

                $this->recordLog(
                    knowledge: $lockedKnowledge,
                    actor: $reviewer,
                    actorRole: 'reviewer',
                    action: 'REVISION_REQUESTED',
                    fromStatus: KmsKnowledge::STATUS_UNDER_REVIEW,
                    toStatus: KmsKnowledge::STATUS_REVISION_REQUESTED,
                    description: "Reviewer SME meminta revisi: {$cleanNotes}",
                    newValues: ['recommendation' => $recommendation, 'scores' => $evaluationScores]
                );

                $this->notifications->notifyContributorRevisionRequested($lockedKnowledge, $cleanNotes);
            } else {
                $this->recordLog(
                    knowledge: $lockedKnowledge,
                    actor: $reviewer,
                    actorRole: 'reviewer',
                    action: 'REVIEW_SUBMITTED',
                    fromStatus: KmsKnowledge::STATUS_UNDER_REVIEW,
                    toStatus: KmsKnowledge::STATUS_UNDER_REVIEW,
                    description: "Reviewer SME mengirim rekomendasi '{$recommendation}' kepada Admin BKPSDM.",
                    newValues: ['recommendation' => $recommendation, 'scores' => $evaluationScores]
                );

                $this->notifications->notifyAdminReviewCompleted($lockedKnowledge, $lockedReview);
            }

            return $lockedReview->fresh(['knowledge', 'submission', 'reviewer']);
        });
    }

    public function requestRevisionByAdmin(KmsSubmission $submission, Pengguna $admin, string $revisionNote): KmsKnowledge
    {
        return DB::transaction(function () use ($submission, $admin, $revisionNote) {
            $locked = KmsKnowledge::query()->where('knowledge_id', $submission->knowledge_id)->lockForUpdate()->firstOrFail();
            $this->assertTransitionAllowed($locked->status, KmsKnowledge::STATUS_REVISION_REQUESTED);

            $cleanNote = trim($revisionNote);
            if (mb_strlen($cleanNote) < 10) {
                throw new KmsWorkflowException('Catatan permintaan revisi minimal 10 karakter.', 422);
            }

            $fromStatus = $locked->status;
            $locked->update(['status' => KmsKnowledge::STATUS_REVISION_REQUESTED]);

            $submission->update([
                'status' => KmsKnowledge::STATUS_REVISION_REQUESTED,
                'admin_notes' => $cleanNote,
                'triaged_by' => $submission->triaged_by ?? $admin->pengguna_id,
                'triaged_at' => $submission->triaged_at ?? now(),
            ]);

            KmsReview::query()
                ->where('submission_id', $submission->submission_id)
                ->whereIn('status', [KmsReview::STATUS_ASSIGNED, KmsReview::STATUS_IN_PROGRESS])
                ->update(['status' => KmsReview::STATUS_CANCELLED]);

            $this->recordLog(
                knowledge: $locked,
                actor: $admin,
                actorRole: 'admin_bkpsdm',
                action: 'REVISION_REQUESTED',
                fromStatus: $fromStatus,
                toStatus: KmsKnowledge::STATUS_REVISION_REQUESTED,
                description: "Admin BKPSDM meminta revisi: {$cleanNote}",
                forwardToSystemAudit: true
            );

            $this->notifications->notifyContributorRevisionRequested($locked, $cleanNote);

            return $locked->fresh(['category', 'tags', 'attachments', 'submissions']);
        });
    }

    public function approveByAdmin(KmsSubmission $submission, Pengguna $admin, ?string $adminNotes = null, bool $publishNow = false): KmsKnowledge
    {
        return DB::transaction(function () use ($submission, $admin, $adminNotes, $publishNow) {
            $locked = KmsKnowledge::query()->where('knowledge_id', $submission->knowledge_id)->lockForUpdate()->firstOrFail();
            $this->assertTransitionAllowed($locked->status, KmsKnowledge::STATUS_APPROVED);

            $fromStatus = $locked->status;
            $now = now();

            $locked->update([
                'status' => KmsKnowledge::STATUS_APPROVED,
                'approved_by' => $admin->pengguna_id,
                'approved_at' => $now,
                'rejection_reason' => null,
            ]);

            $submission->update([
                'status' => KmsKnowledge::STATUS_APPROVED,
                'admin_notes' => $adminNotes ? trim($adminNotes) : $submission->admin_notes,
                'decided_by' => $admin->pengguna_id,
                'decided_at' => $now,
            ]);

            KmsReview::query()
                ->where('submission_id', $submission->submission_id)
                ->whereIn('status', [KmsReview::STATUS_ASSIGNED, KmsReview::STATUS_IN_PROGRESS])
                ->update(['status' => KmsReview::STATUS_CANCELLED]);

            $this->recordLog(
                knowledge: $locked,
                actor: $admin,
                actorRole: 'admin_bkpsdm',
                action: 'APPROVED',
                fromStatus: $fromStatus,
                toStatus: KmsKnowledge::STATUS_APPROVED,
                description: "Admin BKPSDM menyetujui \"{$locked->title}\".",
                forwardToSystemAudit: true
            );

            $this->notifications->notifyContributorApproved($locked);

            if ($publishNow) {
                return $this->publish($locked, $admin);
            }

            return $locked->fresh(['category', 'tags', 'attachments', 'submissions']);
        });
    }

    public function rejectByAdmin(KmsSubmission $submission, Pengguna $admin, string $rejectionReason): KmsKnowledge
    {
        return DB::transaction(function () use ($submission, $admin, $rejectionReason) {
            $locked = KmsKnowledge::query()->where('knowledge_id', $submission->knowledge_id)->lockForUpdate()->firstOrFail();
            $this->assertTransitionAllowed($locked->status, KmsKnowledge::STATUS_REJECTED);

            $cleanReason = trim($rejectionReason);
            if (mb_strlen($cleanReason) < 10) {
                throw new KmsWorkflowException('Alasan penolakan wajib diisi minimal 10 karakter.', 422);
            }

            $fromStatus = $locked->status;
            $now = now();

            $locked->update([
                'status' => KmsKnowledge::STATUS_REJECTED,
                'rejection_reason' => $cleanReason,
                'rejected_by' => $admin->pengguna_id,
                'rejected_at' => $now,
            ]);

            $submission->update([
                'status' => KmsKnowledge::STATUS_REJECTED,
                'admin_notes' => $cleanReason,
                'decided_by' => $admin->pengguna_id,
                'decided_at' => $now,
            ]);

            KmsReview::query()
                ->where('submission_id', $submission->submission_id)
                ->whereIn('status', [KmsReview::STATUS_ASSIGNED, KmsReview::STATUS_IN_PROGRESS])
                ->update(['status' => KmsReview::STATUS_CANCELLED]);

            $this->recordLog(
                knowledge: $locked,
                actor: $admin,
                actorRole: 'admin_bkpsdm',
                action: 'REJECTED',
                fromStatus: $fromStatus,
                toStatus: KmsKnowledge::STATUS_REJECTED,
                description: "Admin BKPSDM menolak \"{$locked->title}\": {$cleanReason}",
                forwardToSystemAudit: true
            );

            $this->notifications->notifyContributorRejected($locked, $cleanReason);

            return $locked->fresh(['category', 'tags', 'attachments', 'submissions']);
        });
    }

    public function publish(KmsKnowledge $knowledge, Pengguna $admin): KmsKnowledge
    {
        return DB::transaction(function () use ($knowledge, $admin) {
            $locked = KmsKnowledge::query()->where('knowledge_id', $knowledge->knowledge_id)->lockForUpdate()->firstOrFail();
            $this->assertTransitionAllowed($locked->status, KmsKnowledge::STATUS_PUBLISHED);

            $fromStatus = $locked->status;
            $locked->update([
                'status' => KmsKnowledge::STATUS_PUBLISHED,
                'published_by' => $admin->pengguna_id,
                'published_at' => $locked->published_at ?? now(),
                'archived_by' => null,
                'archived_at' => null,
            ]);

            $this->recordLog(
                knowledge: $locked,
                actor: $admin,
                actorRole: 'admin_bkpsdm',
                action: 'PUBLISHED',
                fromStatus: $fromStatus,
                toStatus: KmsKnowledge::STATUS_PUBLISHED,
                description: "Mempublikasikan \"{$locked->title}\" ke Repository KMS.",
                forwardToSystemAudit: true
            );

            $this->notifications->notifyContributorPublished($locked);

            return $locked->fresh(['category', 'tags', 'attachments', 'submissions']);
        });
    }

    public function archive(KmsKnowledge $knowledge, Pengguna $admin, ?string $reason = null): KmsKnowledge
    {
        return DB::transaction(function () use ($knowledge, $admin, $reason) {
            $locked = KmsKnowledge::query()->where('knowledge_id', $knowledge->knowledge_id)->lockForUpdate()->firstOrFail();
            $this->assertTransitionAllowed($locked->status, KmsKnowledge::STATUS_ARCHIVED);

            $fromStatus = $locked->status;
            $locked->update([
                'status' => KmsKnowledge::STATUS_ARCHIVED,
                'archived_by' => $admin->pengguna_id,
                'archived_at' => now(),
            ]);

            $desc = $reason ? "Mengarsipkan \"{$locked->title}\": {$reason}" : "Mengarsipkan \"{$locked->title}\".";

            $this->recordLog(
                knowledge: $locked,
                actor: $admin,
                actorRole: 'admin_bkpsdm',
                action: 'ARCHIVED',
                fromStatus: $fromStatus,
                toStatus: KmsKnowledge::STATUS_ARCHIVED,
                description: $desc,
                forwardToSystemAudit: true
            );

            return $locked->fresh(['category', 'tags', 'attachments', 'submissions']);
        });
    }

    public function restore(KmsKnowledge $knowledge, Pengguna $admin): KmsKnowledge
    {
        return DB::transaction(function () use ($knowledge, $admin) {
            $locked = KmsKnowledge::query()->where('knowledge_id', $knowledge->knowledge_id)->lockForUpdate()->firstOrFail();
            $this->assertTransitionAllowed($locked->status, KmsKnowledge::STATUS_PUBLISHED);

            $fromStatus = $locked->status;
            $locked->update([
                'status' => KmsKnowledge::STATUS_PUBLISHED,
                'archived_by' => null,
                'archived_at' => null,
                'published_by' => $locked->published_by ?? $admin->pengguna_id,
                'published_at' => $locked->published_at ?? now(),
            ]);

            $this->recordLog(
                knowledge: $locked,
                actor: $admin,
                actorRole: 'admin_bkpsdm',
                action: 'RESTORED',
                fromStatus: $fromStatus,
                toStatus: KmsKnowledge::STATUS_PUBLISHED,
                description: "Memulihkan \"{$locked->title}\" kembali ke status published.",
                forwardToSystemAudit: true
            );

            return $locked->fresh(['category', 'tags', 'attachments', 'submissions']);
        });
    }

    public function reopenRejectedAsDraft(KmsKnowledge $knowledge, Pengguna $contributor): KmsKnowledge
    {
        return DB::transaction(function () use ($knowledge, $contributor) {
            $locked = KmsKnowledge::query()->where('knowledge_id', $knowledge->knowledge_id)->lockForUpdate()->firstOrFail();
            $this->assertTransitionAllowed($locked->status, KmsKnowledge::STATUS_DRAFT);

            $nextVersion = $locked->current_version + 1;
            $locked->update([
                'status' => KmsKnowledge::STATUS_DRAFT,
                'current_version' => $nextVersion,
                'rejection_reason' => null,
            ]);

            $this->recordLog(
                knowledge: $locked,
                actor: $contributor,
                actorRole: 'contributor',
                action: 'REOPENED_AS_DRAFT',
                fromStatus: KmsKnowledge::STATUS_REJECTED,
                toStatus: KmsKnowledge::STATUS_DRAFT,
                description: "Membuka ulang pengajuan ditolak \"{$locked->title}\" sebagai draft versi {$nextVersion}."
            );

            return $locked->fresh(['category', 'tags', 'attachments', 'submissions']);
        });
    }

    public function recordLog(
        ?KmsKnowledge $knowledge,
        ?Pengguna $actor,
        string $actorRole,
        string $action,
        ?string $fromStatus,
        ?string $toStatus,
        string $description,
        ?array $oldValues = null,
        ?array $newValues = null,
        bool $forwardToSystemAudit = false
    ): KmsActivityLog {
        $request = request();

        $log = KmsActivityLog::create([
            'knowledge_id' => $knowledge?->knowledge_id,
            'actor_id' => $actor?->pengguna_id,
            'actor_role' => $actorRole,
            'action' => $action,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'description' => $description,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? Str::limit((string) $request->userAgent(), 500, '') : null,
            'created_at' => now(),
        ]);

        if ($forwardToSystemAudit) {
            LogAktivitasService::log([
                'user' => $actor,
                'module' => 'KMS',
                'action' => $action,
                'status' => 'sukses',
                'severity' => 'info',
                'description' => $description,
                'subject_type' => KmsKnowledge::class,
                'subject_id' => $knowledge?->knowledge_id,
                'old_data' => $oldValues,
                'new_data' => $newValues,
            ]);
        }

        return $log;
    }

    protected function postSubmissionResetAttributes(): array
    {
        return [
            'status' => KmsKnowledge::STATUS_DRAFT,
            'approved_by' => null,
            'approved_at' => null,
            'published_by' => null,
            'published_at' => null,
            'archived_by' => null,
            'archived_at' => null,
            'rejection_reason' => null,
        ];
    }

    protected function cancelOpenReviews(KmsKnowledge $locked): void
    {
        KmsReview::query()
            ->where('knowledge_id', $locked->knowledge_id)
            ->whereIn('status', [KmsReview::STATUS_ASSIGNED, KmsReview::STATUS_IN_PROGRESS])
            ->update(['status' => KmsReview::STATUS_CANCELLED]);
    }

    protected function assertTransitionAllowed(string $fromStatus, string $toStatus): void
    {
        $allowed = self::ALLOWED_TRANSITIONS[$fromStatus] ?? [];
        if (!in_array($toStatus, $allowed, true)) {
            throw new KmsWorkflowException(
                "Transisi status dari '{$fromStatus}' ke '{$toStatus}' tidak diizinkan.",
                409
            );
        }
    }

    protected function assertReadyForSubmission(KmsKnowledge $knowledge): void
    {
        if (trim((string) $knowledge->title) === '' || trim((string) $knowledge->summary) === '') {
            throw new KmsWorkflowException('Judul dan deskripsi pengetahuan wajib dilengkapi sebelum diajukan.', 422);
        }

        if (!$knowledge->statementLetters()->exists()) {
            throw new KmsWorkflowException(
                'Surat Pernyataan keabsahan materi (PDF) wajib diunggah sebelum mengajukan materi ke Admin BKPSDM.',
                422
            );
        }

        if ($knowledge->content_type === KmsKnowledge::TYPE_PDF) {
            if ($knowledge->attachments()->count() === 0) {
                throw new KmsWorkflowException('Konten bertipe PDF wajib memiliki minimal satu lampiran berkas PDF.', 422);
            }
        } elseif ($knowledge->content_type === KmsKnowledge::TYPE_VIDEO) {
            if (empty($knowledge->youtube_video_id)) {
                throw new KmsWorkflowException('Konten bertipe Video wajib memiliki URL YouTube yang valid.', 422);
            }
        } elseif ($knowledge->content_type === KmsKnowledge::TYPE_ARTICLE) {
            if (mb_strlen(strip_tags((string) $knowledge->content_body)) < 20) {
                throw new KmsWorkflowException('Konten bertipe Artikel wajib memiliki isi teks yang memadai.', 422);
            }
        } elseif ($knowledge->content_type === KmsKnowledge::TYPE_EXTERNAL_LINK) {
            if (!$this->sanitizer->isSafeExternalUrl($knowledge->external_url)) {
                throw new KmsWorkflowException('Konten bertipe Tautan Eksternal wajib memiliki URL tujuan yang valid.', 422);
            }
        }
    }

    protected function createRevisionSnapshot(KmsKnowledge $knowledge, Pengguna $actor, ?string $summary): KmsRevision
    {
        $knowledge->loadMissing(['tags', 'attachments', 'statementLetter']);

        return KmsRevision::updateOrCreate(
            [
                'knowledge_id' => $knowledge->knowledge_id,
                'version_number' => $knowledge->current_version,
            ],
            [
                'created_by' => $actor->pengguna_id,
                'title_snapshot' => $knowledge->title,
                'summary_snapshot' => $knowledge->summary,
                'content_body_snapshot' => $knowledge->content_body,
                'metadata_snapshot' => [
                    'category_id' => $knowledge->category_id,
                    'content_type' => $knowledge->content_type,
                    'visibility' => $knowledge->visibility,
                    'youtube_url' => $knowledge->youtube_url,
                    'youtube_video_id' => $knowledge->youtube_video_id,
                    'external_url' => $knowledge->external_url,
                    'source_reference' => $knowledge->source_reference,
                    'tags' => $knowledge->tags->pluck('name')->all(),
                    'attachment_ids' => $knowledge->attachments->pluck('attachment_id')->all(),
                    'statement_letter_id' => $knowledge->statementLetter?->attachment_id,
                ],
                'revision_summary' => $summary,
                'created_at' => now(),
            ]
        );
    }

    /**
     * Memvalidasi dan membersihkan field konten berdasarkan content_type.
     *
     * @return array{content_body: ?string, youtube_url: ?string, youtube_video_id: ?string, external_url: ?string}
     */
    protected function prepareContentFields(array $data, ?KmsKnowledge $existing = null): array
    {
        $type = $data['content_type'] ?? $existing?->content_type ?? KmsKnowledge::TYPE_ARTICLE;

        $contentBody = array_key_exists('content_body', $data)
            ? $this->sanitizer->sanitizeHtml($data['content_body'])
            : $existing?->content_body;

        $youtubeUrl = array_key_exists('youtube_url', $data)
            ? ($data['youtube_url'] ? trim((string) $data['youtube_url']) : null)
            : $existing?->youtube_url;
        $youtubeId = $existing?->youtube_video_id;

        if ($type === KmsKnowledge::TYPE_VIDEO && $youtubeUrl) {
            $allowedHosts = $this->guidelines->getSetting(
                'video_allowed_hosts',
                ['youtube.com', 'www.youtube.com', 'youtu.be', 'm.youtube.com']
            );
            $youtubeId = $this->sanitizer->extractYoutubeVideoId($youtubeUrl, $allowedHosts);
            if (!$youtubeId) {
                throw new KmsWorkflowException('URL YouTube tidak valid atau domain tidak diizinkan dalam panduan video.', 422);
            }
        } elseif ($type !== KmsKnowledge::TYPE_VIDEO) {
            $youtubeUrl = null;
            $youtubeId = null;
        }

        $externalUrl = array_key_exists('external_url', $data)
            ? ($data['external_url'] ? trim((string) $data['external_url']) : null)
            : $existing?->external_url;

        if ($type === KmsKnowledge::TYPE_EXTERNAL_LINK && $externalUrl) {
            if (!$this->sanitizer->isSafeExternalUrl($externalUrl)) {
                throw new KmsWorkflowException('URL eksternal harus memakai skema http/https yang aman dan tidak mengarah ke alamat lokal.', 422);
            }
        } elseif ($type !== KmsKnowledge::TYPE_EXTERNAL_LINK) {
            $externalUrl = null;
        }

        return [
            'content_body' => $contentBody,
            'youtube_url' => $youtubeUrl,
            'youtube_video_id' => $youtubeId,
            'external_url' => $externalUrl,
        ];
    }

    public function deleteByContributor(KmsKnowledge $knowledge, Pengguna $contributor, KmsAttachmentService $attachmentService): void
    {
        DB::transaction(function () use ($knowledge, $contributor, $attachmentService) {
            $locked = KmsKnowledge::query()
                ->with('allAttachments')
                ->where('knowledge_id', $knowledge->knowledge_id)
                ->lockForUpdate()
                ->firstOrFail();

            $fromStatus = $locked->status;

            foreach ($locked->allAttachments as $att) {
                $attachmentService->deleteAttachment($att);
            }

            if ($locked->thumbnail_path && \Illuminate\Support\Facades\Storage::disk('public')->exists($locked->thumbnail_path)) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($locked->thumbnail_path);
            }

            $this->recordLog(
                knowledge: $locked,
                actor: $contributor,
                actorRole: 'contributor',
                action: 'DELETED_BY_CONTRIBUTOR',
                fromStatus: $fromStatus,
                toStatus: null,
                description: "Menghapus pengetahuan \"{$locked->title}\" (status {$fromStatus}) oleh kontributor."
            );

            $locked->delete();
        });
    }

    protected function syncTags(KmsKnowledge $knowledge, array $tagNames): void
    {
        $tagIds = [];
        foreach (array_slice($tagNames, 0, 10) as $rawName) {
            $clean = trim((string) $rawName);
            if ($clean === '') {
                continue;
            }
            $slug = Str::slug($clean);
            if ($slug === '') {
                continue;
            }
            $tag = KmsTag::firstOrCreate(
                ['slug' => $slug],
                ['name' => Str::limit($clean, 80, '')]
            );
            $tagIds[] = $tag->tag_id;
        }

        $knowledge->tags()->sync(array_values(array_unique($tagIds)));
    }

    protected function generateDocumentCode(): string
    {
        return 'KMS-' . now()->format('Y') . '-' . strtoupper(Str::random(6));
    }

    protected function generateUniqueSlug(string $title, ?string $ignoreKnowledgeId = null): string
    {
        $base = Str::slug(Str::limit($title, 200, '')) ?: 'pengetahuan-kms';
        $candidate = $base;
        $suffix = 2;

        while (
            KmsKnowledge::withTrashed()
                ->where('slug', $candidate)
                ->when($ignoreKnowledgeId, fn ($q) => $q->where('knowledge_id', '!=', $ignoreKnowledgeId))
                ->exists()
        ) {
            $candidate = "{$base}-{$suffix}";
            $suffix++;
        }

        return $candidate;
    }
}
