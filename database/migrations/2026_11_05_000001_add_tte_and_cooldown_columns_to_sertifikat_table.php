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
        Schema::table('sertifikat', function (Blueprint $table) {
            $table->decimal('jp_snapshot', 5, 2)->default(0)->after('unit_kerja_snapshot');
            $table->enum('status_tte', ['generating_draft', 'draft_ready', 'exported_for_tte', 'signed'])
                ->default('draft_ready')
                ->after('jp_snapshot');
            $table->string('draft_file_path', 500)->nullable()->after('status_tte');
            $table->string('signed_file_path', 500)->nullable()->after('draft_file_path');
            $table->string('signed_file_hash', 64)->nullable()->after('signed_file_path');
            $table->timestamp('tersedia_untuk_peserta_pada')->nullable()->after('signed_file_hash');
            $table->timestamp('diekspor_tte_pada')->nullable()->after('tersedia_untuk_peserta_pada');
            $table->timestamp('ditandatangani_pada')->nullable()->after('diekspor_tte_pada');
            $table->uuid('diimport_oleh')->nullable()->after('ditandatangani_pada');

            $table->index(['nip_snapshot', 'status_tte']);
            $table->foreign('diimport_oleh')->references('pengguna_id')->on('pengguna')->onDelete('set null');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sertifikat', function (Blueprint $table) {
            $table->dropForeign(['diimport_oleh']);
            $table->dropIndex(['nip_snapshot', 'status_tte']);
            $table->dropColumn([
                'jp_snapshot',
                'status_tte',
                'draft_file_path',
                'signed_file_path',
                'signed_file_hash',
                'tersedia_untuk_peserta_pada',
                'diekspor_tte_pada',
                'ditandatangani_pada',
                'diimport_oleh',
            ]);
        });
    }
};

