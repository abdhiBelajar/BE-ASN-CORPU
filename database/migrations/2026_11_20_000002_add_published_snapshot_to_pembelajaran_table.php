<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pembelajaran', function (Blueprint $table) {
            $table->longText('published_snapshot')->nullable()->after('dipublikasikan_pada');
        });
    }

    public function down(): void
    {
        Schema::table('pembelajaran', function (Blueprint $table) {
            $table->dropColumn('published_snapshot');
        });
    }
};
