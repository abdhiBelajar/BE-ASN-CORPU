<?php

namespace App\Policies\Kms;

use App\Models\Kms\KmsSubmission;
use App\Models\Pengguna;

/**
 * Kebijakan otorisasi pemeriksaan dan keputusan pengajuan KMS.
 */
class KmsSubmissionPolicy
{
    public function view(Pengguna $user, KmsSubmission $submission): bool
    {
        if ($user->status !== 'aktif') {
            return false;
        }

        if (in_array('admin_bkpsdm', $user->roles_list, true)) {
            return true;
        }

        if ((string) $submission->submitted_by === (string) $user->pengguna_id) {
            return true;
        }

        return $submission->reviews()
            ->where('reviewer_id', $user->pengguna_id)
            ->exists();
    }

    public function manage(Pengguna $user): bool
    {
        return $user->status === 'aktif'
            && in_array('admin_bkpsdm', $user->roles_list, true);
    }
}
