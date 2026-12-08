<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('kms_activity_logs')) {
            return;
        }

        Schema::create('kms_activity_logs', function (Blueprint $table) {
            $table->id('log_id');
            $table->foreignUuid('knowledge_id')->nullable()->constrained('kms_knowledge', 'knowledge_id')->nullOnDelete();
            $table->foreignUuid('actor_id')->nullable()->constrained('pengguna', 'pengguna_id')->nullOnDelete();
            $table->string('actor_role', 40);
            $table->string('action', 60)->index();
            $table->string('from_status', 40)->nullable();
            $table->string('to_status', 40)->nullable();
            $table->text('description');
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kms_activity_logs');
    }
};
