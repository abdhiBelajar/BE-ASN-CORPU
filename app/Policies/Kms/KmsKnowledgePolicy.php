<?php

namespace App\Policies\Kms;

use App\Models\Kms\KmsKnowledge;
use App\Models\Pengguna;

/**
 * Kebijakan otorisasi akses, ubah, hapus, dan pengajuan pengetahuan KMS.
 */
class KmsKnowledgePolicy
{
    public function view(?Pengguna $user, KmsKnowledge $knowledge): bool
    {
        if ($knowledge->status === KmsKnowledge::STATUS_PUBLISHED && $knowledge->visibility === KmsKnowledge::VISIBILITY_PUBLIC) {
            return true;
        }

        if (!$user || $user->status !== 'aktif') {
            return false;
        }

        if ($knowledge->status === KmsKnowledge::STATUS_PUBLISHED && $knowledge->visibility === KmsKnowledge::VISIBILITY_INTERNAL_ASN) {
            return true;
        }

        if ((string) $knowledge->contributor_id === (string) $user->pengguna_id) {
            return true;
        }

        if (in_array('admin_bkpsdm', $user->roles_list, true)) {
            return true;
        }

        return $knowledge->reviews()
            ->where('reviewer_id', $user->pengguna_id)
            ->exists();
    }

    public function create(Pengguna $user): bool
    {
        return $user->status === 'aktif' && $user->adalahAdminKomunitas();
    }

    public function update(Pengguna $user, KmsKnowledge $knowledge): bool
    {
        return $user->status === 'aktif'
            && $user->adalahAdminKomunitas()
            && (string) $knowledge->contributor_id === (string) $user->pengguna_id;
    }

    public function delete(Pengguna $user, KmsKnowledge $knowledge): bool
    {
        if ($user->status !== 'aktif') {
            return false;
        }

        if ($user->adalahAdminKomunitas() && (string) $knowledge->contributor_id === (string) $user->pengguna_id) {
            return $knowledge->status === KmsKnowledge::STATUS_DRAFT;
        }

        return in_array('admin_bkpsdm', $user->roles_list, true);
    }

    public function submit(Pengguna $user, KmsKnowledge $knowledge): bool
    {
        return $user->status === 'aktif'
            && $user->adalahAdminKomunitas()
            && (string) $knowledge->contributor_id === (string) $user->pengguna_id;
    }
}
