<?php

namespace Tests\Unit;

use App\Models\LogAktivitas;
use App\Services\LogAktivitasService;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class PruneLogAktivitasTest extends TestCase
{
    protected function tearDown(): void
    {
        // Bersihkan data log uji coba
        LogAktivitas::where('module', 'TEST_PRUNE_UNIT')->delete();
        parent::tearDown();
    }

    public function test_prune_command_rejects_negative_or_zero_days(): void
    {
        $this->artisan('log:prune', ['--days' => '0'])
            ->expectsOutput('Nilai opsi --days harus berupa angka bulat positif lebih besar dari 0.')
            ->assertExitCode(1);

        $this->artisan('log:prune', ['--days' => '-10'])
            ->expectsOutput('Nilai opsi --days harus berupa angka bulat positif lebih besar dari 0.')
            ->assertExitCode(1);

        $this->artisan('log:prune', ['--days' => 'invalid'])
            ->expectsOutput('Nilai opsi --days harus berupa angka bulat positif lebih besar dari 0.')
            ->assertExitCode(1);
    }

    public function test_prune_command_rejects_negative_or_zero_months(): void
    {
        $this->artisan('log:prune', ['--months' => '0'])
            ->expectsOutput('Nilai opsi --months harus berupa angka bulat positif lebih besar dari 0.')
            ->assertExitCode(1);

        $this->artisan('log:prune', ['--months' => '-3'])
            ->expectsOutput('Nilai opsi --months harus berupa angka bulat positif lebih besar dari 0.')
            ->assertExitCode(1);

        $this->artisan('log:prune', ['--months' => 'abc'])
            ->expectsOutput('Nilai opsi --months harus berupa angka bulat positif lebih besar dari 0.')
            ->assertExitCode(1);
    }

    public function test_scheduler_registers_log_prune_monthly_with_30_days_retention(): void
    {
        $schedule = app(Schedule::class);
        $events = collect($schedule->events());

        $pruneEvent = $events->first(function ($event) {
            return str_contains($event->command, 'log:prune');
        });

        $this->assertNotNull($pruneEvent, 'Jadwal log:prune harus terdaftar di scheduler.');
        $this->assertStringContainsString('--days=30', $pruneEvent->command);
        $this->assertEquals('0 2 1 * *', $pruneEvent->expression);
        $this->assertTrue($pruneEvent->withoutOverlapping);
        $this->assertTrue($pruneEvent->runInBackground);
        $this->assertTrue($pruneEvent->onOneServer);
    }

    public function test_dry_run_option_does_not_delete_logs(): void
    {
        LogAktivitas::where('module', 'TEST_PRUNE_UNIT')->delete();

        $logLama = LogAktivitas::create([
            'module'      => 'TEST_PRUNE_UNIT',
            'action'      => 'SIMULASI',
            'status'      => 'sukses',
            'description' => 'Log uji coba simulasi',
            'dibuat_pada' => now()->subDays(45),
        ]);

        $this->artisan('log:prune', ['--months' => '1', '--dry-run' => true])
            ->assertExitCode(0);

        $this->assertDatabaseHas('tb_log_aktivitas', [
            'log_id' => $logLama->log_id,
        ]);
    }

    public function test_prune_command_deletes_only_logs_older_than_one_month(): void
    {
        LogAktivitas::where('module', 'TEST_PRUNE_UNIT')->delete();

        // 1 log berusia 45 hari (lebih tua dari 1 bulan)
        $logLama = LogAktivitas::create([
            'module'      => 'TEST_PRUNE_UNIT',
            'action'      => 'OLD',
            'status'      => 'sukses',
            'description' => 'Log berusia 45 hari',
            'dibuat_pada' => now()->subDays(45),
        ]);

        // 1 log baru berusia 10 hari (masih di dalam batas 1 bulan)
        $logBaru = LogAktivitas::create([
            'module'      => 'TEST_PRUNE_UNIT',
            'action'      => 'NEW',
            'status'      => 'sukses',
            'description' => 'Log berusia 10 hari',
            'dibuat_pada' => now()->subDays(10),
        ]);

        // Eksekusi pembersihan dengan opsi 1 bulan (--months=1)
        $this->artisan('log:prune', ['--months' => '1'])
            ->expectsOutputToContain('Berhasil membersihkan')
            ->assertExitCode(0);

        // Verifikasi log lama terhapus, log baru tetap aman
        $this->assertDatabaseMissing('tb_log_aktivitas', [
            'log_id' => $logLama->log_id,
        ]);

        $this->assertDatabaseHas('tb_log_aktivitas', [
            'log_id' => $logBaru->log_id,
        ]);
    }

    public function test_prune_command_with_days_option(): void
    {
        LogAktivitas::where('module', 'TEST_PRUNE_UNIT')->delete();

        $logLama = LogAktivitas::create([
            'module'      => 'TEST_PRUNE_UNIT',
            'action'      => 'OLD_DAYS',
            'status'      => 'sukses',
            'description' => 'Log berusia 35 hari',
            'dibuat_pada' => now()->subDays(35),
        ]);

        $this->artisan('log:prune', ['--days' => '30'])
            ->expectsOutputToContain('30 hari')
            ->assertExitCode(0);

        $this->assertDatabaseMissing('tb_log_aktivitas', [
            'log_id' => $logLama->log_id,
        ]);
    }

    public function test_log_aktivitas_service_prune_logs_batch_handling(): void
    {
        LogAktivitas::where('module', 'TEST_PRUNE_UNIT')->delete();

        // Buat 5 catatan log lama
        for ($i = 0; $i < 5; $i++) {
            LogAktivitas::create([
                'module'      => 'TEST_PRUNE_UNIT',
                'action'      => "BATCH_{$i}",
                'status'      => 'sukses',
                'description' => "Log batch test {$i}",
                'dibuat_pada' => now()->subDays(40),
            ]);
        }

        // Jalankan pruneLogs dengan batch kecil (ukuran 2) untuk menguji perulangan batch
        $cutoffDate = now()->subDays(30);
        $totalDeleted = LogAktivitasService::pruneLogs($cutoffDate, 2);

        $this->assertEquals(5, $totalDeleted);
        $remaining = LogAktivitas::where('module', 'TEST_PRUNE_UNIT')->count();
        $this->assertEquals(0, $remaining);
    }
}
