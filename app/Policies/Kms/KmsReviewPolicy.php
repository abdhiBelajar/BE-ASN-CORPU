<?php

namespace App\Policies\Kms;

use App\Models\Kms\KmsReview;
use App\Models\Kms\KmsReviewer;
use App\Models\Pengguna;

/**
 * Kebijakan otorisasi penugasan dan evaluasi Reviewer / SME KMS.
 */
class KmsReviewPolicy
{
    public function view(Pengguna $user, KmsReview $review): bool
    {
        if ($user->status !== 'aktif') {
            return false;
        }

        if (in_array('admin_bkpsdm', $user->roles_list, true)) {
            return true;
        }

        return (string) $review->reviewer_id === (string) $user->pengguna_id;
    }

    public function evaluate(Pengguna $user, KmsReview $review): bool
    {
        if ($user->status !== 'aktif') {
            return false;
        }

        if ((string) $review->reviewer_id !== (string) $user->pengguna_id) {
            return false;
        }

        return KmsReviewer::query()
            ->where('pengguna_id', $user->pengguna_id)
            ->where('is_active', true)
            ->exists();
    }
}
