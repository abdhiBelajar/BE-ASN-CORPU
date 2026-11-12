<?php

namespace Tests\Feature;

use App\Models\Pengguna;
use App\Models\PenggunaPeran;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PenggunaFilterTest extends TestCase
{
    use RefreshDatabase;

    protected Pengguna $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->operator = Pengguna::create([
            'nip' => '198001012005011099',
            'nama_lengkap' => 'Operator BKPSDM',
            'email' => 'operator@bkpsdm.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'admin_bkpsdm',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create([
            'pengguna_id' => $this->operator->pengguna_id,
            'peran' => 'admin_bkpsdm',
        ]);
    }

    private function createUserWithRoles(string $nip, string $nama, array $roles, bool $activated = true, ?string $legacyColumnRole = null): Pengguna
    {
        $user = Pengguna::create([
            'nip' => $nip,
            'nama_lengkap' => $nama,
            'email' => $nip . '@instansi.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => $activated ? now() : null,
            'peran' => $legacyColumnRole ?? ($roles[0] ?? 'peserta'),
            'status' => 'aktif',
        ]);

        foreach ($roles as $role) {
            PenggunaPeran::create([
                'pengguna_id' => $user->pengguna_id,
                'peran' => $role,
            ]);
        }

        return $user;
    }

    public function test_filters_by_single_and_multiple_admin_roles(): void
    {
        $komunitas = $this->createUserWithRoles('199101012020011001', 'User Komunitas', ['peserta', 'admin_komunitas']);
        $sistem = $this->createUserWithRoles('199101012020011002', 'User Sistem', ['root']);
        $peserta = $this->createUserWithRoles('199101012020011003', 'User Peserta', ['peserta']);

        $resKomunitas = $this->actingAs($this->operator)
            ->withHeader('X-Active-Role', 'admin_bkpsdm')
            ->getJson('/api/admin-bkpsdm/pengguna?peran=admin_komunitas');

        $resKomunitas->assertOk();
        $idsKomunitas = collect($resKomunitas->json('data'))->pluck('pengguna_id')->all();
        $this->assertEquals([$komunitas->pengguna_id], $idsKomunitas);

        $resSistem = $this->actingAs($this->operator)
            ->withHeader('X-Active-Role', 'admin_bkpsdm')
            ->getJson('/api/admin-bkpsdm/pengguna?peran=root');

        $resSistem->assertOk();
        $idsSistem = collect($resSistem->json('data'))->pluck('pengguna_id')->all();
        $this->assertEquals([$sistem->pengguna_id], $idsSistem);

        $resMulti = $this->actingAs($this->operator)
            ->withHeader('X-Active-Role', 'admin_bkpsdm')
            ->getJson('/api/admin-bkpsdm/pengguna?peran=admin_komunitas,root');

        $resMulti->assertOk();
        $idsMulti = collect($resMulti->json('data'))->pluck('pengguna_id')->all();
        $this->assertContains($komunitas->pengguna_id, $idsMulti);
        $this->assertContains($sistem->pengguna_id, $idsMulti);
        $this->assertNotContains($peserta->pengguna_id, $idsMulti);
        $this->assertNotContains($this->operator->pengguna_id, $idsMulti);
    }

    public function test_combines_role_filter_with_belum_aktivasi_and_search(): void
    {
        $komunitasAktif = $this->createUserWithRoles('199201012020011001', 'Andi Aktif', ['admin_komunitas'], true);
        $komunitasBelum = $this->createUserWithRoles('199201012020011002', 'Budi Belum', ['admin_komunitas'], false);
        $sistemBelum = $this->createUserWithRoles('199201012020011003', 'Citra Belum', ['root'], false);

        $res = $this->actingAs($this->operator)
            ->withHeader('X-Active-Role', 'admin_bkpsdm')
            ->getJson('/api/admin-bkpsdm/pengguna?peran=admin_komunitas&belum_aktivasi=1');

        $res->assertOk();
        $ids = collect($res->json('data'))->pluck('pengguna_id')->all();
        $this->assertEquals([$komunitasBelum->pengguna_id], $ids);
        $this->assertNotContains($komunitasAktif->pengguna_id, $ids);
        $this->assertNotContains($sistemBelum->pengguna_id, $ids);
    }

    public function test_stale_legacy_peran_column_does_not_leak_and_soft_deleted_excluded(): void
    {
        // Punya pengguna_peran = peserta saja, tapi kolom legacy pengguna.peran usang = admin_komunitas
        $staleUser = $this->createUserWithRoles('199301012020011001', 'Stale Role User', ['peserta'], true, 'admin_komunitas');

        // User legacy tanpa baris di pengguna_peran
        $legacyOnly = Pengguna::create([
            'nip' => '199301012020011002',
            'nama_lengkap' => 'Legacy Admin Komunitas',
            'email' => 'legacy@instansi.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'admin_komunitas',
            'status' => 'aktif',
        ]);

        // Soft-deleted admin komunitas tidak boleh terhitung di stats maupun tampil
        $deletedAdmin = $this->createUserWithRoles('199301012020011003', 'Deleted Komunitas', ['admin_komunitas']);
        $deletedAdmin->delete();

        $res = $this->actingAs($this->operator)
            ->withHeader('X-Active-Role', 'admin_bkpsdm')
            ->getJson('/api/admin-bkpsdm/pengguna?peran=admin_komunitas');

        $res->assertOk();
        $ids = collect($res->json('data'))->pluck('pengguna_id')->all();
        $this->assertEquals([$legacyOnly->pengguna_id], $ids);
        $this->assertNotContains($staleUser->pengguna_id, $ids);
        $this->assertEquals(1, $res->json('stats.admin_komunitas'));
    }

    public function test_rejects_invalid_peran_parameter(): void
    {
        $res = $this->actingAs($this->operator)
            ->withHeader('X-Active-Role', 'admin_bkpsdm')
            ->getJson('/api/admin-bkpsdm/pengguna?peran=invalid_role');

        $res->assertStatus(422);
    }
}

