<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('kms_knowledge_tags')) {
            return;
        }

        Schema::create('kms_knowledge_tags', function (Blueprint $table) {
            $table->foreignUuid('knowledge_id')->constrained('kms_knowledge', 'knowledge_id')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('kms_tags', 'tag_id')->cascadeOnDelete();

            $table->primary(['knowledge_id', 'tag_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kms_knowledge_tags');
    }
};
