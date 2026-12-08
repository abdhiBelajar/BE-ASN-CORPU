<?php

namespace App\Policies\Kms;

use App\Models\Kms\KmsAttachment;
use App\Models\Pengguna;

/**
 * Kebijakan otorisasi pratinjau dan unduhan berkas lampiran PDF privat KMS.
 */
class KmsAttachmentPolicy
{
    public function __construct(
        protected KmsKnowledgePolicy $knowledgePolicy,
    ) {}

    public function access(?Pengguna $user, KmsAttachment $attachment): bool
    {
        $knowledge = $attachment->knowledge;
        if (!$knowledge) {
            return false;
        }

        if ($attachment->attachment_type === KmsAttachment::TYPE_STATEMENT_LETTER) {
            if (!$user || $user->status !== 'aktif') {
                return false;
            }

            if (in_array('admin_bkpsdm', $user->roles_list, true)) {
                return true;
            }

            return (string) $knowledge->contributor_id === (string) $user->pengguna_id;
        }

        return $this->knowledgePolicy->view($user, $knowledge);
    }
}
