<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pembelajaran', function (Blueprint $table) {
            if (!Schema::hasColumn('pembelajaran', 'wajib_kode_akses')) {
                $table->boolean('wajib_kode_akses')->default(false)->after('butuh_persetujuan');
            }
            if (!Schema::hasColumn('pembelajaran', 'kode_akses')) {
                $table->string('kode_akses', 50)->nullable()->after('wajib_kode_akses');
            }
        });
    }

    public function down(): void
    {
        Schema::table('pembelajaran', function (Blueprint $table) {
            $cols = [];
            if (Schema::hasColumn('pembelajaran', 'kode_akses')) {
                $cols[] = 'kode_akses';
            }
            if (Schema::hasColumn('pembelajaran', 'wajib_kode_akses')) {
                $cols[] = 'wajib_kode_akses';
            }
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};

