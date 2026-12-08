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

        return $this->knowledgePolicy->view($user, $knowledge);
    }
}
