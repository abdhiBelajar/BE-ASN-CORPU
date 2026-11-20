<?php

namespace Tests\Feature;

use App\Models\Pengguna;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FaqManagementTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $nip, string $peran): Pengguna
    {
        return Pengguna::create([
            'nip' => $nip,
            'nama_lengkap' => 'User ' . $peran,
            'email' => $nip . '@test.local',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'peran' => $peran,
            'status' => 'aktif',
        ]);
    }

    public function test_admin_bkpsdm_crud_faq_reflects_in_peserta_and_admin_komunitas_help_center(): void
    {
        $admin = $this->createUser('199001012020011001', 'admin_bkpsdm');
        $adminKomunitas = $this->createUser('199001012020011002', 'admin_komunitas');
        $peserta = $this->createUser('199001012020011003', 'peserta');

        // 1. Create FAQ
        $createRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin-bkpsdm/faq', [
                'pertanyaan' => 'Bagaimana cara mengunduh sertifikat?',
                'jawaban' => 'Buka menu Sertifikat Saya lalu klik Unduh PDF.',
                'kategori' => 'Sertifikat',
                'urutan' => 1,
            ]);

        $createRes->assertCreated()
            ->assertJsonPath('data.pertanyaan', 'Bagaimana cara mengunduh sertifikat?');

        $faqId = $createRes->json('data.faq_id');

        // Verify visible in Peserta & Admin Komunitas Help Center
        $this->actingAs($peserta, 'sanctum')
            ->getJson('/api/user/bantuan/faq')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.pertanyaan', 'Bagaimana cara mengunduh sertifikat?');

        $this->actingAs($adminKomunitas, 'sanctum')
            ->getJson('/api/admin-komunitas/faq')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.pertanyaan', 'Bagaimana cara mengunduh sertifikat?');

        // 2. Update FAQ
        $updateRes = $this->actingAs($admin, 'sanctum')
            ->putJson("/api/admin-bkpsdm/faq/{$faqId}", [
                'pertanyaan' => 'Bagaimana cara mencetak sertifikat resmi?',
                'jawaban' => 'Sertifikat dapat diunduh setelah lulus Post Test dan TTE terbit.',
                'kategori' => 'Sertifikat',
                'urutan' => 2,
            ]);

        $updateRes->assertOk()
            ->assertJsonPath('data.pertanyaan', 'Bagaimana cara mencetak sertifikat resmi?')
            ->assertJsonPath('data.urutan', 2);

        $this->actingAs($peserta, 'sanctum')
            ->getJson('/api/user/bantuan/faq')
            ->assertOk()
            ->assertJsonPath('data.0.pertanyaan', 'Bagaimana cara mencetak sertifikat resmi?');

        $this->actingAs($adminKomunitas, 'sanctum')
            ->getJson('/api/admin-komunitas/faq')
            ->assertOk()
            ->assertJsonPath('data.0.pertanyaan', 'Bagaimana cara mencetak sertifikat resmi?');

        // 3. Delete FAQ
        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/admin-bkpsdm/faq/{$faqId}")
            ->assertOk();

        $this->actingAs($peserta, 'sanctum')
            ->getJson('/api/user/bantuan/faq')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($adminKomunitas, 'sanctum')
            ->getJson('/api/admin-komunitas/faq')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }
}
