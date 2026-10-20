<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Pengguna;
use App\Models\PenggunaPeran;
use Illuminate\Support\Facades\Hash;

class AdminBkpsdmSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $email = env('SUPERADMIN_EMAIL');
        $initialPassword = env('SUPERADMIN_INITIAL_PASSWORD') ?: 'Ppir00tlm5123!';

        // Pastikan akun Super Admin BKPSDM (root) tersedia
        $rootUser = Pengguna::where('nip', 'root')->first();
        if (!$rootUser) {
            $rootUser = Pengguna::create([
                'nip' => 'root',
                'nama_lengkap' => 'Super Admin BKPSDM',
                'email' => $email ?: null,
                'kata_sandi_hash' => Hash::make($initialPassword),
                'kata_sandi_diatur_pada' => now(),
                'peran' => 'admin_bkpsdm',
                'jabatan' => 'Administrator Sistem',
                'unit_kerja' => 'BKPSDM Kabupaten Buleleng',
                'status' => 'aktif',
            ]);

            PenggunaPeran::firstOrCreate([
                'pengguna_id' => $rootUser->pengguna_id,
                'peran' => 'admin_bkpsdm',
            ]);

            if ($this->command) {
                $this->command->info("Akun Super Admin ({$rootUser->nip}) berhasil dibuat dengan kata sandi: {$initialPassword}");
            }
        } else {
            $rootUser->update([
                'nama_lengkap' => 'Super Admin BKPSDM',
                'email' => $email ?: $rootUser->email,
                'kata_sandi_hash' => Hash::make($initialPassword),
                'kata_sandi_diatur_pada' => now(),
                'status' => 'aktif',
            ]);

            PenggunaPeran::firstOrCreate([
                'pengguna_id' => $rootUser->pengguna_id,
                'peran' => 'admin_bkpsdm',
            ]);

            if ($this->command) {
                $this->command->info("Kata sandi akun Super Admin ({$rootUser->nip}) berhasil diperbarui menjadi: {$initialPassword}");
            }
        }
    }
}

