<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Memperbaiki rekaman materi di database yang tersimpan corrupt sebagai "/storage/" atau "/storage"
     */
    public function up(): void
    {
        // 1. Perbaiki spesifik materi_id = 4 jika tautannya korup ("/storage/"), arahkan ke berkas fisik yang ada di server
        $materi4 = DB::table('materi')->where('materi_id', 4)->first();
        if ($materi4 && in_array(trim((string)$materi4->tautan_atau_berkas), ['/storage/', '/storage', ''])) {
            DB::table('materi')->where('materi_id', 4)->update([
                'tautan_atau_berkas' => '/storage/materi_video/CuaCe0ubPZfmoFxIW71ulT9eQjLvDT70gXnttHHG.mp4'
            ]);
        }

        // 2. Bersihkan rekaman lain yang masih tersimpan string buntung "/storage/" atau "/storage" agar tidak memicu 403 Forbidden
        DB::table('materi')
            ->whereIn('tautan_atau_berkas', ['/storage/', '/storage', ''])
            ->update(['tautan_atau_berkas' => null]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Data fix migration does not require rollback
    }
};
