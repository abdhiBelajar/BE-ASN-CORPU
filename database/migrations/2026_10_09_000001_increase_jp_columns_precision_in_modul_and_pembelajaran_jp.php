<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('modul', function (Blueprint $table) {
            $table->decimal('jp_modul', 8, 2)->default(0)->change();
        });

        Schema::table('pembelajaran_jp', function (Blueprint $table) {
            $table->decimal('jp_dihitung_sistem', 8, 2)->default(0)->change();
            $table->decimal('jp_final', 8, 2)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('modul', function (Blueprint $table) {
            $table->decimal('jp_modul', 3, 2)->change();
        });

        Schema::table('pembelajaran_jp', function (Blueprint $table) {
            $table->decimal('jp_dihitung_sistem', 4, 2)->change();
            $table->decimal('jp_final', 4, 2)->nullable()->change();
        });
    }
};
