<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE pengguna MODIFY COLUMN peran ENUM('root', 'admin_bkpsdm', 'admin_komunitas', 'peserta') NOT NULL DEFAULT 'peserta'");
        DB::statement("ALTER TABLE pengguna_peran MODIFY COLUMN peran ENUM('root', 'admin_bkpsdm', 'admin_komunitas', 'peserta') NOT NULL");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement("ALTER TABLE pengguna MODIFY COLUMN peran ENUM('admin_bkpsdm', 'admin_komunitas', 'peserta') NOT NULL DEFAULT 'peserta'");
        DB::statement("ALTER TABLE pengguna_peran MODIFY COLUMN peran ENUM('admin_bkpsdm', 'admin_komunitas', 'peserta') NOT NULL");
    }
};
