<?php

namespace App\Services;

use App\Models\Pembelajaran;
use App\Models\PendaftaranPembelajaran;
use App\Models\Sertifikat;
use Carbon\Carbon;

class KpkCertificateCooldown
{
    public const COOLDOWN_DAYS = 3;

    /**
     * Mengevaluasi status masa tunggu (cooldown) 3 hari untuk sertifikat kursus KPK.
     */
    public static function evaluate(?Pembelajaran $pembelajaran, ?PendaftaranPembelajaran $pendaftaran, ?Sertifikat $sertifikat = null): array
    {
        $isKpk = $pembelajaran ? $pembelajaran->isKpkCourse() : false;

        if (!$isKpk) {
            return [
                'is_kpk' => false,
                'cooldown' => false,
                'selesai_pada' => null,
                'tersedia_pada' => null,
                'tersedia_pada_formatted' => null,
                'sisa_jam' => 0,
                'sisa_detik' => 0,
                'message' => null,
            ];
        }

        $completedAt = null;
        if ($pendaftaran && $pendaftaran->diselesaikan_pada) {
            $completedAt = Carbon::parse($pendaftaran->diselesaikan_pada);
        } elseif ($sertifikat && $sertifikat->tanggal_terbit) {
            $completedAt = Carbon::parse($sertifikat->tanggal_terbit);
        } elseif ($pendaftaran && $pendaftaran->terdaftar_pada) {
            $completedAt = Carbon::parse($pendaftaran->terdaftar_pada);
        } else {
            $completedAt = now();
        }

        $availableAt = $completedAt->copy()->addDays(self::COOLDOWN_DAYS);
        $now = now();
        $isOnCooldown = $now->lessThan($availableAt);

        $diffSeconds = $isOnCooldown ? max(0, (int) $now->diffInSeconds($availableAt, false)) : 0;
        $diffHours = $isOnCooldown ? max(1, (int) ceil($diffSeconds / 3600)) : 0;

        return [
            'is_kpk' => true,
            'cooldown' => $isOnCooldown,
            'selesai_pada' => $completedAt->format('Y-m-d H:i:s'),
            'tersedia_pada' => $availableAt->format('Y-m-d H:i:s'),
            'tersedia_pada_iso' => $availableAt->toIso8601String(),
            'tersedia_pada_formatted' => $availableAt->translatedFormat('d F Y, H:i'),
            'sisa_jam' => $diffHours,
            'sisa_detik' => $diffSeconds,
            'message' => $isOnCooldown
                ? 'Sertifikat untuk Kursus Pendidikan Antikorupsi (KPK) baru dapat digenerate dan diunduh 3 hari setelah tanggal kelulusan.'
                : null,
        ];
    }
}

