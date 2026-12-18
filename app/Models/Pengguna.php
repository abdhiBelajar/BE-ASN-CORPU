<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class Pengguna extends Authenticatable
{
    use HasApiTokens, Notifiable, SoftDeletes, HasUuids;

    protected $table = 'pengguna';
    protected $primaryKey = 'pengguna_id';

    const CREATED_AT = 'dibuat_pada';
    const UPDATED_AT = 'diperbarui_pada';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::saving(function ($pengguna) {
            // Pengguna non-root tidak boleh diubah/dibuat memiliki peran root
            if ($pengguna->peran === 'root' && strtolower(trim((string) $pengguna->nip)) !== 'root') {
                throw new \DomainException("Pelanggaran Keamanan: Peran 'root' dilindungi dan hanya dapat dialokasikan untuk akun sistem dengan NIP root.");
            }

            // NIP dari akun root dilindungi dan tidak boleh diubah
            if ($pengguna->exists && strtolower(trim((string) $pengguna->getOriginal('nip'))) === 'root' && strtolower(trim((string) $pengguna->nip)) !== 'root') {
                throw new \DomainException("Pelanggaran Keamanan: NIP akun 'root' dilindungi dan tidak dapat diubah.");
            }
        });
    }

    protected $casts = [
        'kata_sandi_diatur_pada' => 'datetime',
    ];

    protected $appends = [
        'sudah_aktivasi',
    ];

    public function getSudahAktivasiAttribute(): bool
    {
        return !is_null($this->kata_sandi_diatur_pada);
    }

    /** Scope pengguna berstatus aktif saja. */
    public function scopeAktif($query)
    {
        return $query->where($this->qualifyColumn('status'), 'aktif');
    }

    /** Scope seluruh akun ASN aktif (status aktif, bukan akun sistem root). */
    public function scopeAsnAktif($query)
    {
        return $query->aktif()
            ->whereRaw('LOWER(TRIM(COALESCE(' . $this->qualifyColumn('nip') . ", ''))) != ?", ['root'])
            ->where(function ($q) {
                $q->whereNull($this->qualifyColumn('peran'))
                  ->orWhere($this->qualifyColumn('peran'), '!=', 'root');
            })
            ->whereDoesntHave('daftarPeran', function ($q) {
                $q->where('peran', 'root');
            });
    }

    /**
     * Hitung persentase progres pembelajaran:
     * jumlah ASN aktif unik yang lulus/selesai atau memiliki sertifikat dibagi total ASN aktif (non-root).
     */
    public static function hitungPersentaseProgresAsn(int $jumlahAsnLulusAtauSertifikat, ?int $totalAsnAktif = null): float
    {
        $denominator = $totalAsnAktif ?? static::asnAktif()->count();
        if ($denominator <= 0 || $jumlahAsnLulusAtauSertifikat <= 0) {
            return 0.0;
        }

        return round(min(100, ($jumlahAsnLulusAtauSertifikat / $denominator) * 100), 1);
    }

    /** Set sandi acak yang tidak diketahui siapa pun + tandai belum aktivasi. Belum di-save. */
    public function acakKataSandi(?string $precomputedHash = null): static
    {
        $this->kata_sandi_hash = $precomputedHash ?: Hash::make(Str::random(48));
        $this->kata_sandi_diatur_pada = null;
        return $this;
    }

    /** Sandi buatan pengguna sendiri (dipanggil setelah OTP valid). Belum di-save. */
    public function setKataSandiPengguna(string $plain): static
    {
        $this->kata_sandi_hash = Hash::make($plain);
        $this->kata_sandi_diatur_pada = now();
        return $this;
    }

    /** Aturan kata sandi baru: satu-satunya tempat kebijakan didefinisikan. */
    public static function aturanKataSandi(?string $nip = null): array
    {
        return [
            'required', 'string', 'confirmed',
            Password::min(8)
                ->letters()
                ->mixedCase()
                ->numbers()
                ->symbols(),
            function ($attr, $value, $fail) use ($nip) {
                if ($nip && (str_contains($value, $nip) || str_contains($value, substr($nip, -8)))) {
                    $fail('Kata sandi tidak boleh mengandung NIP Anda.');
                }
            },
        ];
    }

    protected $hidden = [
        'kata_sandi_hash',
        'remember_token',
    ];

    /**
     * Get the password for the user.
     *
     * @return string
     */
    public function getAuthIdentifierName()
    {
        return 'nip';
    }

    /**
     * Get the password for the user.
     *
     * @return string
     */
    public function getAuthPasswordName()
    {
        return 'kata_sandi_hash';
    }

    public function getAuthPassword()
    {
        return $this->kata_sandi_hash;
    }

    public function komunitas()
    {
        return $this->belongsToMany(Komunitas::class, 'komunitas_pengguna', 'pengguna_id', 'komunitas_id')
            ->withPivot('bergabung_pada');
    }

    public function daftarPeran()
    {
        return $this->hasMany(\App\Models\PenggunaPeran::class, 'pengguna_id', 'pengguna_id');
    }

    public function adminKomunitas()
    {
        return $this->hasOne(\App\Models\AdminKomunitas::class, 'pengguna_id', 'pengguna_id');
    }

    public function getRolesListAttribute(): array
    {
        $roles = $this->relationLoaded('daftarPeran')
            ? $this->daftarPeran->pluck('peran')->toArray()
            : $this->daftarPeran()->pluck('peran')->toArray();

        if (empty($roles) && !empty($this->peran)) {
            $roles = [$this->peran];
        }
        if (empty($roles)) {
            $roles = ['peserta'];
        }

        // Pengguna non-root tidak boleh memiliki peran root
        if (strtolower((string) $this->nip) !== 'root') {
            $roles = array_diff($roles, ['root']);
            if (empty($roles)) {
                $roles = ['peserta'];
            }
        }

        return array_values(array_unique($roles));
    }

    public function verifications()
    {
        return $this->hasMany(\App\Models\Verification::class, 'user_id', 'pengguna_id');
    }

    public function fcmTokens()
    {
        return $this->hasMany(\App\Models\FcmToken::class, 'user_id', 'pengguna_id');
    }

    public function appNotifications()
    {
        return $this->hasMany(\App\Models\UserNotification::class, 'notifiable_id', 'pengguna_id')
            ->orderBy('created_at', 'desc');
    }

    /** Apakah pengguna ini punya peran root (Admin System). */
    public function adalahRoot(): bool
    {
        return strtolower((string) $this->nip) === 'root' && in_array('root', $this->roles_list, true);
    }

    /** Apakah pengguna ini punya peran admin_komunitas (pada tabel pivot ATAU kolom lama). */
    public function adalahAdminKomunitas(): bool
    {
        return in_array('admin_komunitas', $this->roles_list, true);
    }

    /**
     * ID semua komunitas yang boleh DIKELOLA admin ini.
     * Hanya komunitas yang secara eksplisit ditetapkan pada admin_komunitas atau pengguna_peran.
     */
    public function komunitasKelolaIds(): array
    {
        if (!$this->adalahAdminKomunitas()) {
            return [];
        }

        $ids = \App\Models\AdminKomunitas::where('pengguna_id', $this->pengguna_id)
            ->pluck('komunitas_id')
            ->map(fn ($v) => (int) $v)
            ->all();

        $peranIds = \App\Models\PenggunaPeran::where('pengguna_id', $this->pengguna_id)
            ->where('peran', 'admin_komunitas')
            ->whereNotNull('komunitas_id')
            ->pluck('komunitas_id')
            ->map(fn ($v) => (int) $v)
            ->all();

        $mergedIds = array_values(array_unique(array_filter(array_merge($ids, $peranIds), fn ($v) => $v > 0)));
        if (empty($mergedIds)) {
            return [];
        }

        return \App\Models\Komunitas::whereIn('komunitas_id', $mergedIds)
            ->pluck('komunitas_id')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /** Boleh mengelola komunitas ini? */
    public function bisaMengelolaKomunitas(int|string $komunitasId): bool
    {
        return in_array((int) $komunitasId, $this->komunitasKelolaIds(), true);
    }

    /**
     * Boleh mengelola pembelajaran ini?
     * Hanya admin komunitas yang ditetapkan sesuai komunitas pembelajaran yang dapat mengelola.
     * Bila config('komunitas.umum_hanya_pembuat') = true, dibatasi hanya perancang kursus.
     */
    public function bisaMengelolaPembelajaran(\App\Models\Pembelajaran $pembelajaran): bool
    {
        if (!$this->bisaMengelolaKomunitas($pembelajaran->komunitas_id)) {
            return false;
        }

        $komunitas = $pembelajaran->komunitas ?? \App\Models\Komunitas::find($pembelajaran->komunitas_id);

        if ($komunitas && $komunitas->isUmum() && config('komunitas.umum_hanya_pembuat', false)) {
            return (string) $pembelajaran->dirancang_oleh_pengguna_id === (string) $this->pengguna_id;
        }

        return true;
    }

    /**
     * ID komunitas yang boleh DIAKSES peserta (katalog, enroll):
     * komunitas yang di-join (rumpun sama) + Komunitas Umum (selalu, jika aktif).
     */
    public function komunitasAksesIds(): array
    {
        $ids = $this->komunitas()->pluck('komunitas.komunitas_id')->map(fn ($v) => (int) $v)->all();

        $umumIds = \App\Models\Komunitas::query()->umum()->where('status', 'aktif')->pluck('komunitas_id')->map(fn ($v) => (int) $v)->all();
        $ids = array_merge($ids, $umumIds);

        return array_values(array_unique($ids));
    }
}
