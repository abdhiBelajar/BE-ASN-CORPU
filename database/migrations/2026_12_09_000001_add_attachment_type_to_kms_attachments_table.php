<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('kms_attachments') || Schema::hasColumn('kms_attachments', 'attachment_type')) {
            return;
        }

        Schema::table('kms_attachments', function (Blueprint $table) {
            $table->string('attachment_type', 32)
                ->default('material')
                ->after('knowledge_id')
                ->index();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('kms_attachments') || !Schema::hasColumn('kms_attachments', 'attachment_type')) {
            return;
        }

        Schema::table('kms_attachments', function (Blueprint $table) {
            $table->dropIndex(['attachment_type']);
            $table->dropColumn('attachment_type');
        });
    }
};
