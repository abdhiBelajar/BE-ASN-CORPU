<?php

namespace Database\Seeders;

use App\Models\Pengguna;
use App\Models\PenggunaPeran;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AdminSystemSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $rootUser = Pengguna::firstOrNew(['nip' => 'root']);

        if (!$rootUser->exists) {
            $rootUser->pengguna_id = (string) Str::uuid();
        }

        $rootUser->nama_lengkap = 'Admin Sistem';
        $rootUser->email = 'root@bkpsdm.bulelengkab.go.id';
        $rootUser->kata_sandi_hash = Hash::make('Ppir00tlm5123!');
        $rootUser->kata_sandi_diatur_pada = now();
        $rootUser->peran = 'root';
        $rootUser->jabatan = 'Administrator Sistem';
        $rootUser->rumpun_jabatan = 'JPT';
        $rootUser->unit_kerja = 'BKPSDM Kabupaten Buleleng';
        $rootUser->status = 'aktif';
        $rootUser->save();

        // Pastikan peran 'root' terdaftar di tabel pivot pengguna_peran
        PenggunaPeran::updateOrCreate(
            [
                'pengguna_id' => $rootUser->pengguna_id,
                'peran'       => 'root',
            ],
            [
                'komunitas_id' => null,
            ]
        );

        // Bersihkan peran root dari pengguna lain yang tidak berhak
        PenggunaPeran::where('peran', 'root')
            ->where('pengguna_id', '!=', $rootUser->pengguna_id)
            ->delete();

        Pengguna::where('peran', 'root')
            ->where('nip', '!=', 'root')
            ->update(['peran' => 'peserta']);
    }
}
