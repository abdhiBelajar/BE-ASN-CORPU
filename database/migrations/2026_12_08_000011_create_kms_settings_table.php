<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('kms_settings')) {
            return;
        }

        Schema::create('kms_settings', function (Blueprint $table) {
            $table->id('setting_id');
            $table->string('setting_key', 100)->unique();
            $table->text('setting_value');
            $table->enum('value_type', ['integer', 'string', 'boolean', 'json']);
            $table->string('description', 255);
            $table->foreignUuid('updated_by')->nullable()->constrained('pengguna', 'pengguna_id')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kms_settings');
    }
};
