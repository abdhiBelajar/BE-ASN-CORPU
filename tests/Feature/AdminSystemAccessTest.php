<?php

namespace Tests\Feature;

use App\Models\Pengguna;
use App\Models\PenggunaPeran;
use Database\Seeders\AdminSystemSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class AdminSystemAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('login_failed:root|127.0.0.1');
        RateLimiter::clear('login_blocked_device:dev_test_device_root');
    }

    public function test_admin_system_seeder_credentials_can_login(): void
    {
        $this->seed(AdminSystemSeeder::class);

        $root = Pengguna::where('nip', 'root')->first();
        $this->assertNotNull($root);
        $this->assertTrue($root->adalahRoot());
        $this->assertContains('root', $root->roles_list);

        $response = $this->postJson('/api/login', [
            'nip' => 'root',
            'password' => 'Ppir00tlm5123!',
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'access_token',
                'user' => [
                    'nip',
                    'roles',
                    'active_role',
                ],
            ]);

        $this->assertEquals('root', $response->json('user.nip'));
        $this->assertEquals('root', $response->json('user.active_role'));
        $this->assertContains('root', $response->json('user.roles'));
    }

    public function test_non_root_user_cannot_switch_to_root_role(): void
    {
        $user = Pengguna::updateOrCreate(
            ['nip' => '198701012010011001'],
            [
                'nama_lengkap' => 'Admin BKPSDM Test',
                'email' => 'admin.bkpsdm.test@bulelengkab.go.id',
                'kata_sandi_hash' => Hash::make('PasswordValid123!'),
                'kata_sandi_diatur_pada' => now(),
                'peran' => 'admin_bkpsdm',
                'status' => 'aktif',
            ]
        );

        PenggunaPeran::updateOrCreate(
            ['pengguna_id' => $user->pengguna_id, 'peran' => 'admin_bkpsdm'],
            ['komunitas_id' => null]
        );

        $token = $user->createToken('test_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/switch-role', [
                'target_role' => 'root',
            ]);

        $response->assertStatus(403)
            ->assertJson([
                'status' => 'error',
            ]);
    }

    public function test_cannot_assign_root_role_to_non_root_user_in_pengguna_model(): void
    {
        $user = Pengguna::updateOrCreate(
            ['nip' => '198701012010011099'],
            [
                'nama_lengkap' => 'Non Root User Test',
                'email' => 'nonroot.test@bulelengkab.go.id',
                'kata_sandi_hash' => Hash::make('PasswordValid123!'),
                'kata_sandi_diatur_pada' => now(),
                'peran' => 'peserta',
                'status' => 'aktif',
            ]
        );

        $this->expectException(\DomainException::class);
        $user->peran = 'root';
        $user->save();
    }

    public function test_cannot_assign_root_role_to_non_root_user_in_pengguna_peran_pivot(): void
    {
        $user = Pengguna::updateOrCreate(
            ['nip' => '198701012010011098'],
            [
                'nama_lengkap' => 'Non Root User Pivot Test',
                'email' => 'nonroot.pivot.test@bulelengkab.go.id',
                'kata_sandi_hash' => Hash::make('PasswordValid123!'),
                'kata_sandi_diatur_pada' => now(),
                'peran' => 'peserta',
                'status' => 'aktif',
            ]
        );

        $this->expectException(\DomainException::class);
        PenggunaPeran::create([
            'pengguna_id' => $user->pengguna_id,
            'peran' => 'root',
        ]);
    }

    public function test_root_user_can_switch_to_root_role(): void
    {
        $this->seed(AdminSystemSeeder::class);
        $root = Pengguna::where('nip', 'root')->first();
        $token = $root->createToken('test_root_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/switch-role', [
                'target_role' => 'root',
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'active_role' => 'root',
                'redirect_url' => '/admin-system',
            ]);
    }

    public function test_admin_bkpsdm_cannot_create_user_with_root_role(): void
    {
        $admin = Pengguna::updateOrCreate(
            ['nip' => '198701012010011002'],
            [
                'nama_lengkap' => 'Admin BKPSDM Creator',
                'email' => 'admin.bkpsdm.creator@bulelengkab.go.id',
                'kata_sandi_hash' => Hash::make('PasswordValid123!'),
                'kata_sandi_diatur_pada' => now(),
                'peran' => 'admin_bkpsdm',
                'status' => 'aktif',
            ]
        );

        PenggunaPeran::updateOrCreate(
            ['pengguna_id' => $admin->pengguna_id, 'peran' => 'admin_bkpsdm'],
            ['komunitas_id' => null]
        );

        $token = $admin->createToken('admin_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/admin-bkpsdm/pengguna', [
                'nip' => '199912312022011009',
                'nama_lengkap' => 'Percobaan Root Baru',
                'email' => 'percobaan.root@bulelengkab.go.id',
                'roles' => ['root'],
            ]);

        $this->assertTrue(in_array($response->status(), [403, 422], true));
    }

    public function test_admin_bkpsdm_cannot_update_user_to_root_role(): void
    {
        $admin = Pengguna::updateOrCreate(
            ['nip' => '198701012010011003'],
            [
                'nama_lengkap' => 'Admin BKPSDM Updater',
                'email' => 'admin.bkpsdm.updater@bulelengkab.go.id',
                'kata_sandi_hash' => Hash::make('PasswordValid123!'),
                'kata_sandi_diatur_pada' => now(),
                'peran' => 'admin_bkpsdm',
                'status' => 'aktif',
            ]
        );

        PenggunaPeran::updateOrCreate(
            ['pengguna_id' => $admin->pengguna_id, 'peran' => 'admin_bkpsdm'],
            ['komunitas_id' => null]
        );

        $targetUser = Pengguna::updateOrCreate(
            ['nip' => '199001012015011005'],
            [
                'nama_lengkap' => 'Target Peserta',
                'email' => 'target.peserta@bulelengkab.go.id',
                'kata_sandi_hash' => Hash::make('PasswordValid123!'),
                'kata_sandi_diatur_pada' => now(),
                'peran' => 'peserta',
                'status' => 'aktif',
            ]
        );

        $token = $admin->createToken('admin_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/admin-bkpsdm/pengguna/' . $targetUser->pengguna_id, [
                'roles' => ['root'],
            ]);

        $this->assertTrue(in_array($response->status(), [403, 422], true));
    }

    public function test_admin_bkpsdm_cannot_modify_or_reset_password_of_root_user(): void
    {
        $this->seed(AdminSystemSeeder::class);
        $root = Pengguna::where('nip', 'root')->first();

        $admin = Pengguna::updateOrCreate(
            ['nip' => '198701012010011004'],
            [
                'nama_lengkap' => 'Admin BKPSDM Attacker',
                'email' => 'admin.bkpsdm.attacker@bulelengkab.go.id',
                'kata_sandi_hash' => Hash::make('PasswordValid123!'),
                'kata_sandi_diatur_pada' => now(),
                'peran' => 'admin_bkpsdm',
                'status' => 'aktif',
            ]
        );

        PenggunaPeran::updateOrCreate(
            ['pengguna_id' => $admin->pengguna_id, 'peran' => 'admin_bkpsdm'],
            ['komunitas_id' => null]
        );

        $token = $admin->createToken('admin_token')->plainTextToken;

        // Coba ubah data root
        $updateResponse = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/admin-bkpsdm/pengguna/' . $root->pengguna_id, [
                'nama_lengkap' => 'Root Diubah',
            ]);
        $updateResponse->assertStatus(403);

        // Coba reset kata sandi root
        $resetResponse = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/admin-bkpsdm/pengguna/' . $root->pengguna_id . '/reset-password');
        $resetResponse->assertStatus(403);
    }

    public function test_public_forgot_password_cannot_be_used_on_root_account(): void
    {
        $this->seed(AdminSystemSeeder::class);

        $checkNipResponse = $this->postJson('/api/forgot-password/check-nip', [
            'nip' => 'root',
        ]);
        $checkNipResponse->assertStatus(403);

        $forgotPasswordResponse = $this->postJson('/api/forgot-password', [
            'nip' => 'root',
            'email' => 'root@asn.bulelengkab.go.id',
        ]);
        $forgotPasswordResponse->assertStatus(403);
    }
}
