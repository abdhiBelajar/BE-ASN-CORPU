<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Http\Request;
use App\Models\Kms\KmsAttachment;
use App\Models\Kms\KmsKnowledge;
use App\Models\Kms\KmsReview;
use App\Models\Kms\KmsSubmission;
use App\Policies\Kms\KmsAttachmentPolicy;
use App\Policies\Kms\KmsKnowledgePolicy;
use App\Policies\Kms\KmsReviewPolicy;
use App\Policies\Kms\KmsSubmissionPolicy;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(KmsKnowledge::class, KmsKnowledgePolicy::class);
        Gate::policy(KmsAttachment::class, KmsAttachmentPolicy::class);
        Gate::policy(KmsSubmission::class, KmsSubmissionPolicy::class);
        Gate::policy(KmsReview::class, KmsReviewPolicy::class);

        // 1. Rate Limiter Login: Pembatasan ketat per IP dan per NIP target (Anti-Bruteforce & Credential Stuffing)
        RateLimiter::for('login', function (Request $r) {
            if (app()->environment('testing')) {
                return Limit::none();
            }
            $nip = strtolower(trim((string) $r->input('nip')));
            return [
                Limit::perMinute(30)->by($r->ip()),
                Limit::perMinute(10)->by('login:nip:' . ($nip !== '' ? $nip : $r->ip())),
            ];
        });

        // 2. Rate Limiter Pengecekan NIP
        RateLimiter::for('check-nip', function (Request $r) {
            $nip = trim((string) $r->input('nip'));
            if ($nip !== '') {
                return Limit::perMinute(30)->by('check_nip:nip:' . strtolower($nip));
            }
            return Limit::perMinute(60)->by('check_nip:ip:' . $r->ip());
        });

        RateLimiter::for('lupa-sandi', function (Request $r) {
            $nip = trim((string) $r->input('nip'));
            if ($nip !== '') {
                return Limit::perMinute(30)->by('lupa_sandi:nip:' . strtolower($nip));
            }
            return Limit::perMinute(120)->by('lupa_sandi:ip:' . $r->ip());
        });

        RateLimiter::for('verify-otp', function (Request $r) {
            $nip = trim((string) $r->input('nip'));
            if ($nip !== '') {
                return Limit::perMinute(10)->by('verify_otp:nip:' . strtolower($nip));
            }
            return Limit::perMinute(10)->by('verify_otp:ip:' . $r->ip());
        });

        RateLimiter::for('resend-otp', function (Request $r) {
            $nip = trim((string) $r->input('nip'));
            if ($nip !== '') {
                return Limit::perMinute(5)->by('resend_otp:nip:' . strtolower($nip));
            }
            return Limit::perMinute(5)->by('resend_otp:ip:' . $r->ip());
        });

        RateLimiter::for('reset-sandi', function (Request $r) {
            $nip = trim((string) $r->input('nip'));
            if ($nip !== '') {
                return Limit::perMinute(5)->by('reset_sandi:nip:' . strtolower($nip));
            }
            return Limit::perMinute(5)->by('reset_sandi:ip:' . $r->ip());
        });

        // 3. Rate Limiter Validasi Sertifikat Publik (Berbasis Session + Cookie per perangkat)
        RateLimiter::for('certificate-verify', function (Request $r) {
            $rawSession = $r->cookie('device_session_id')
                ?: $r->cookie('cert_session_id')
                ?: $r->header('X-Device-Session')
                ?: ($r->hasSession() ? $r->session()->getId() : null);

            $cleanSession = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $rawSession);

            if (strlen($cleanSession) >= 12 && strlen($cleanSession) <= 64) {
                return Limit::perMinute(60)->by('cert_sess:' . $cleanSession);
            }

            return Limit::perMinute(60)->by('cert_ip:' . $r->ip());
        });
    }
}
