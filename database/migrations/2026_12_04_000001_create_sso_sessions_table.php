<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('sso_sessions', function (Blueprint $table) {
            $table->id();
            $table->uuid('pengguna_id')->index();
            $table->unsignedBigInteger('token_id')->unique();
            $table->string('sso_sub', 100)->index();
            $table->string('sso_sid', 128)->nullable()->index();
            $table->text('id_token');
            $table->timestamps();

            $table->foreign('pengguna_id')
                ->references('pengguna_id')
                ->on('pengguna')
                ->onDelete('cascade');

            $table->foreign('token_id')
                ->references('id')
                ->on('personal_access_tokens')
                ->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sso_sessions');
    }
};
