<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kuesioner_pembelajaran', function (Blueprint $table) {
            $table->id('kuesioner_id');
            $table->unsignedBigInteger('pembelajaran_id');
            $table->text('pertanyaan');
            $table->string('tipe_skala', 50)->default('kepuasan'); // 'kepuasan', 'pemahaman', 'kustom'
            $table->json('opsi_jawaban');
            $table->unsignedInteger('urutan')->default(1);
            $table->boolean('apakah_wajib')->default(true);
            $table->timestamps();

            $table->foreign('pembelajaran_id')
                ->references('pembelajaran_id')
                ->on('pembelajaran')
                ->onDelete('cascade');
        });

        Schema::create('jawaban_kuesioner_pembelajaran', function (Blueprint $table) {
            $table->id('jawaban_id');
            $table->unsignedBigInteger('pendaftaran_id');
            $table->unsignedBigInteger('kuesioner_id');
            $table->string('jawaban_terpilih', 255);
            $table->timestamps();

            $table->foreign('pendaftaran_id')
                ->references('pendaftaran_id')
                ->on('pendaftaran_pembelajaran')
                ->onDelete('cascade');

            $table->foreign('kuesioner_id')
                ->references('kuesioner_id')
                ->on('kuesioner_pembelajaran')
                ->onDelete('cascade');

            $table->unique(['pendaftaran_id', 'kuesioner_id'], 'uniq_pendaftaran_kuesioner');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jawaban_kuesioner_pembelajaran');
        Schema::dropIfExists('kuesioner_pembelajaran');
    }
};

