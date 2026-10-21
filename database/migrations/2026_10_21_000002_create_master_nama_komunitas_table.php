<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('master_nama_komunitas')) {
            Schema::create('master_nama_komunitas', function (Blueprint $table) {
                $table->id();
                $table->string('nama_komunitas', 255)->unique();
                $table->string('rumpun_jabatan', 50)->default('JF');
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        // Seed 91 nama komunitas JF dari JSON data
        $jsonPath = database_path('data_nama_komunitas_jf.json');
        if (file_exists($jsonPath)) {
            $names = json_decode(file_get_contents($jsonPath), true);
            if (is_array($names)) {
                $now = now();
                $records = [];
                foreach ($names as $name) {
                    $trimmed = trim($name);
                    if (!empty($trimmed)) {
                        $records[] = [
                            'nama_komunitas' => $trimmed,
                            'rumpun_jabatan' => 'JF',
                            'is_active' => true,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                }

                foreach (array_chunk($records, 50) as $chunk) {
                    DB::table('master_nama_komunitas')->insertOrIgnore($chunk);
                }
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('master_nama_komunitas');
    }
};
