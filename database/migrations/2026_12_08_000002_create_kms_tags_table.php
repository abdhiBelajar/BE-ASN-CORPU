<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('kms_tags')) {
            return;
        }

        Schema::create('kms_tags', function (Blueprint $table) {
            $table->id('tag_id');
            $table->string('name', 80);
            $table->string('slug', 100)->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kms_tags');
    }
};
