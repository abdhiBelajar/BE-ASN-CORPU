<?php

namespace App\Services\Kms;

use App\Models\Kms\KmsKnowledge;
use App\Models\Kms\KmsReview;
use App\Models\Kms\KmsSubmission;
use App\Models\Pengguna;
use App\Models\PenggunaPeran;
use App\Services\NotificationDispatcherService;

/**
 * Adapter notifikasi peristiwa alur kerja KMS ke NotificationDispatcherService existing.
 */
class KmsNotificationService
{
    public function notifyAdminsOnSubmission(KmsKnowledge $knowledge, KmsSubmission $submission): void
    {
        $adminIds = $this->activeAdminBkpsdmIds();
        if (empty($adminIds)) {
            return;
        }

        $isResubmit = $submission->submission_cycle > 1;
        $title = $isResubmit ? 'Pengajuan Revisi Pengetahuan KMS' : 'Pengajuan Pengetahuan KMS Baru';
        $body = sprintf(
            '%s mengajukan "%s" (siklus #%d) untuk ditinjau.',
            $knowledge->contributor?->nama_lengkap ?? 'ASN Kontributor',
            $knowledge->title,
            $submission->submission_cycle
        );

        NotificationDispatcherService::sendToUsers(
            $adminIds,
            'kms_submission_received',
            $title,
            $body,
            [
                'knowledge_id' => $knowledge->knowledge_id,
                'submission_id' => $submission->submission_id,
                'route' => "/kms/admin/submissions/{$submission->submission_id}",
                'url' => "/kms/admin/submissions/{$submission->submission_id}",
            ],
            "kms_sub_{$submission->submission_id}"
        );
    }

    public function notifyReviewerAssigned(KmsKnowledge $knowledge, KmsReview $review): void
    {
        NotificationDispatcherService::sendToUser(
            $review->reviewer_id,
            'kms_review_assigned',
            'Penugasan Review Pengetahuan KMS',
            "Anda ditugaskan Admin BKPSDM untuk mereview \"{$knowledge->title}\".",
            [
                'knowledge_id' => $knowledge->knowledge_id,
                'review_id' => $review->review_id,
                'route' => "/kms/review/{$review->review_id}",
                'url' => "/kms/review/{$review->review_id}",
            ],
            "kms_rev_assign_{$review->review_id}"
        );
    }

    public function notifyAdminReviewCompleted(KmsKnowledge $knowledge, KmsReview $review): void
    {
        NotificationDispatcherService::sendToUser(
            $review->assigned_by,
            'kms_review_completed',
            'Hasil Evaluasi Reviewer SME Tersedia',
            "Reviewer selesai mengevaluasi \"{$knowledge->title}\" dengan rekomendasi {$review->recommendation}.",
            [
                'knowledge_id' => $knowledge->knowledge_id,
                'submission_id' => $review->submission_id,
                'review_id' => $review->review_id,
                'route' => "/kms/admin/submissions/{$review->submission_id}",
                'url' => "/kms/admin/submissions/{$review->submission_id}",
            ],
            "kms_rev_done_{$review->review_id}"
        );
    }

    public function notifyContributorRevisionRequested(KmsKnowledge $knowledge, string $note): void
    {
        NotificationDispatcherService::sendToUser(
            $knowledge->contributor_id,
            'kms_revision_requested',
            'Permintaan Revisi Pengetahuan KMS',
            "Pengajuan \"{$knowledge->title}\" memerlukan perbaikan: {$note}",
            [
                'knowledge_id' => $knowledge->knowledge_id,
                'route' => "/kms/contributions/{$knowledge->knowledge_id}/edit",
                'url' => "/kms/contributions/{$knowledge->knowledge_id}/edit",
            ],
            "kms_rev_req_{$knowledge->knowledge_id}_{$knowledge->current_version}"
        );
    }

    public function notifyContributorApproved(KmsKnowledge $knowledge): void
    {
        NotificationDispatcherService::sendToUser(
            $knowledge->contributor_id,
            'kms_submission_approved',
            'Pengetahuan KMS Disetujui',
            "Selamat! Pengajuan \"{$knowledge->title}\" telah disetujui oleh Admin BKPSDM.",
            [
                'knowledge_id' => $knowledge->knowledge_id,
                'route' => '/kms/my-contributions',
                'url' => '/kms/my-contributions',
            ],
            "kms_approved_{$knowledge->knowledge_id}_{$knowledge->current_version}"
        );
    }

    public function notifyContributorRejected(KmsKnowledge $knowledge, string $reason): void
    {
        NotificationDispatcherService::sendToUser(
            $knowledge->contributor_id,
            'kms_submission_rejected',
            'Pengajuan Pengetahuan KMS Ditolak',
            "Pengajuan \"{$knowledge->title}\" ditolak dengan alasan: {$reason}",
            [
                'knowledge_id' => $knowledge->knowledge_id,
                'route' => '/kms/my-contributions',
                'url' => '/kms/my-contributions',
            ],
            "kms_rejected_{$knowledge->knowledge_id}_{$knowledge->current_version}"
        );
    }

    public function notifyContributorPublished(KmsKnowledge $knowledge): void
    {
        NotificationDispatcherService::sendToUser(
            $knowledge->contributor_id,
            'kms_knowledge_published',
            'Pengetahuan KMS Dipublikasikan',
            "Pengetahuan \"{$knowledge->title}\" kini aktif dan tersedia di Repository KMS.",
            [
                'knowledge_id' => $knowledge->knowledge_id,
                'slug' => $knowledge->slug,
                'route' => "/kms/knowledge/{$knowledge->slug}",
                'url' => "/kms/knowledge/{$knowledge->slug}",
            ],
            "kms_published_{$knowledge->knowledge_id}"
        );
    }

    /**
     * Mengambil daftar UUID pengguna aktif yang memiliki peran admin_bkpsdm.
     *
     * @return array<int, string>
     */
    protected function activeAdminBkpsdmIds(): array
    {
        $pivotIds = PenggunaPeran::query()
            ->where('peran', 'admin_bkpsdm')
            ->pluck('pengguna_id')
            ->all();

        $legacyIds = Pengguna::query()
            ->where('peran', 'admin_bkpsdm')
            ->where('status', 'aktif')
            ->pluck('pengguna_id')
            ->all();

        $all = array_values(array_unique(array_merge($pivotIds, $legacyIds)));
        if (empty($all)) {
            return [];
        }

        return Pengguna::query()
            ->whereIn('pengguna_id', $all)
            ->where('status', 'aktif')
            ->pluck('pengguna_id')
            ->all();
    }
}
