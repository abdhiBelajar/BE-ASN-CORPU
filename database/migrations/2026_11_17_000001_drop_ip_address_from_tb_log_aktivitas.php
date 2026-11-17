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
        if (Schema::hasColumn('tb_log_aktivitas', 'ip_address')) {
            Schema::table('tb_log_aktivitas', function (Blueprint $table) {
                $table->dropColumn('ip_address');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasColumn('tb_log_aktivitas', 'ip_address')) {
            Schema::table('tb_log_aktivitas', function (Blueprint $table) {
                $table->ipAddress('ip_address')->nullable()->after('url');
            });
        }
    }
};
