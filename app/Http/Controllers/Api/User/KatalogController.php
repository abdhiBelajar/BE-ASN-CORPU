<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Komunitas;
use App\Models\Pembelajaran;
use App\Models\PendaftaranPembelajaran;

class KatalogController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        
        // Ambil daftar komunitas yang telah diikuti user
        $joinedKomunitas = $user->komunitas()
            ->select('komunitas.komunitas_id', 'komunitas.nama_komunitas', 'komunitas.rumpun_jabatan')
            ->get();

        // Tambahkan Komunitas Umum jika aktif
        $komunitasUmum = Komunitas::query()->umum()->where('status', 'aktif')
            ->select('komunitas.komunitas_id', 'komunitas.nama_komunitas', 'komunitas.rumpun_jabatan')
            ->first();

        if ($komunitasUmum && !$joinedKomunitas->contains('komunitas_id', $komunitasUmum->komunitas_id)) {
            $joinedKomunitas->push($komunitasUmum);
        }

        $joinedKomunitasIds = $joinedKomunitas->pluck('komunitas_id')->map(fn ($v) => (int) $v)->toArray();

        $isJptOrAdmin = ($user->rumpun_jabatan === 'JPT')
            || in_array($user->peran, ['root', 'admin_bkpsdm'])
            || in_array('root', (array) $user->roles_list, true)
            || in_array('admin_bkpsdm', (array) $user->roles_list, true);

        // Cek ketersediaan kursus umum atau KPK yang dapat diakses publik
        $hasPublicCourses = Pembelajaran::where(function($q) {
                $q->where('status', 'dipublikasikan')
                  ->orWhereNotNull('dipublikasikan_pada');
            })->where(function($q) use ($komunitasUmum) {
                if ($komunitasUmum) {
                    $q->where('komunitas_id', $komunitasUmum->komunitas_id);
                }
                $q->orWhere('judul_pembelajaran', 'like', '%KPK%')
                  ->orWhere('judul_pembelajaran', 'like', '%ACLC%')
                  ->orWhere('judul_pembelajaran', 'like', '%Korupsi%')
                  ->orWhere('kategori', 'like', '%KPK%')
                  ->orWhere('kategori', 'like', '%Korupsi%');
            })->exists();

        // Jika user belum bergabung ke komunitas mana pun, bukan JPT/Admin, dan tidak ada kursus umum/KPK
        if (empty($joinedKomunitasIds) && !$isJptOrAdmin && !$hasPublicCourses) {
            return response()->json([
                'message' => 'Anda belum bergabung dengan komunitas manapun. Silakan bergabung dengan komunitas terlebih dahulu.',
                'has_joined_community' => false,
                'joined_communities' => [],
                'data' => [
                    'current_page' => 1,
                    'data' => [],
                    'total' => 0,
                    'last_page' => 1
                ]
            ]);
        }

        $query = Pembelajaran::where(function($q) {
                $q->where('status', 'dipublikasikan')
                  ->orWhereNotNull('dipublikasikan_pada');
            })
            ->withCount('modul')
            ->with(['pembelajaranJp', 'komunitas:komunitas_id,nama_komunitas,rumpun_jabatan', 'kategoriKursus']);

        // Batasi tampilan komunitas hanya untuk yang di-join peserta biasa, namun kursus KPK selalu ditampilkan
        if (!$isJptOrAdmin) {
            $query->where(function($q) use ($joinedKomunitasIds) {
                if (!empty($joinedKomunitasIds)) {
                    $q->whereIn('komunitas_id', $joinedKomunitasIds);
                }
                $q->orWhere('judul_pembelajaran', 'like', '%KPK%')
                  ->orWhere('judul_pembelajaran', 'like', '%ACLC%')
                  ->orWhere('judul_pembelajaran', 'like', '%Korupsi%')
                  ->orWhere('kategori', 'like', '%KPK%')
                  ->orWhere('kategori', 'like', '%Korupsi%');
            });
        }

        // Filter komunitas spesifik (jika dipilih)
        if ($request->filled('komunitas_id') && $request->komunitas_id !== 'all') {
            $query->where('komunitas_id', $request->komunitas_id);
        }

        if ($request->has('kategori') && !in_array($request->kategori, ['Semua Kategori', 'Semua', 'all', ''])) {
            $cat = $request->kategori;
            $query->where(function($q) use ($cat) {
                $q->where('kategori', $cat);
                if (is_numeric($cat)) {
                    $q->orWhere('kategori_id', $cat);
                } else {
                    $q->orWhereHas('kategoriKursus', function($kq) use ($cat) {
                        $kq->where('nama_kategori', $cat);
                    });
                }
            });
        }

        if ($request->filled('kategori_id') && $request->kategori_id !== 'all') {
            $query->where('kategori_id', $request->kategori_id);
        }

        if ($request->has('search') && !empty($request->search)) {
            $query->where(function($q) use ($request) {
                $q->where('judul_pembelajaran', 'like', '%' . $request->search . '%')
                  ->orWhere('deskripsi', 'like', '%' . $request->search . '%');
            });
        }

        $sort = $request->input('sort', 'terbaru');
        if ($sort === 'terbaru') {
            $query->latest('dipublikasikan_pada');
        } else {
            $query->orderBy('judul_pembelajaran', 'asc');
        }

        $pembelajaran = $query->paginate(12);

        // Map to add enrolled status & request access status
        $userPendaftarans = PendaftaranPembelajaran::where('pengguna_id', $user->pengguna_id)
            ->get()
            ->keyBy('pembelajaran_id');

        $items = $pembelajaran->getCollection()->map(function ($item) use ($userPendaftarans) {
            $meta = $item->getPublishedMetadata();
            $isLockedReview = !$item->hasPublishedVersion();
            $lockReason = null;
            if ($isLockedReview) {
                $lockReason = 'Kursus ini sedang dalam peninjauan konten oleh Admin BKPSDM';
            }

            $pendaftaranUser = $userPendaftarans->get($item->pembelajaran_id);
            $statusPersetujuan = $pendaftaranUser ? ($pendaftaranUser->status_persetujuan ?? 'disetujui') : null;
            $isEnrolled = $pendaftaranUser && ($statusPersetujuan === 'disetujui' || is_null($pendaftaranUser->status_persetujuan));

            return [
                'id' => $item->pembelajaran_id,
                'komunitas_id' => $item->komunitas_id,
                'nama_komunitas' => $item->komunitas->nama_komunitas ?? '-',
                'image' => $meta['thumbnail_url'],
                'thumbnail_url' => $meta['thumbnail_url'],
                'kategori_id' => $meta['kategori_id'],
                'category' => $meta['kategori'],
                'title' => $meta['judul_pembelajaran'],
                'description' => $meta['deskripsi'],
                'jpl' => $meta['jpl'],
                'modules' => $meta['modul_count'],
                'butuh_persetujuan' => $meta['butuh_persetujuan'],
                'wajib_kode_akses' => $meta['wajib_kode_akses'],
                'isEnrolled' => $isEnrolled,
                'request_status' => $statusPersetujuan, // 'menunggu' | 'disetujui' | 'ditolak' | null
                'catatan_request' => $pendaftaranUser?->catatan_request,
                'catatan_persetujuan' => $pendaftaranUser?->catatan_persetujuan,
                'status' => $item->hasPublishedVersion() ? 'dipublikasikan' : $item->status,
                'is_locked_review' => $isLockedReview,
                'lock_reason' => $lockReason,
            ];
        });

        $pembelajaran->setCollection($items);

        return response()->json([
            'message' => 'Katalog berhasil diambil',
            'has_joined_community' => true,
            'joined_communities' => $joinedKomunitas,
            'data' => $pembelajaran
        ]);
    }

    public function enroll(Request $request, $id)
    {
        $user = $request->user();
        
        $pembelajaran = Pembelajaran::with('komunitas')->find($id);
        if (!$pembelajaran) {
            return response()->json(['message' => 'Pembelajaran tidak ditemukan'], 404);
        }

        if (!$pembelajaran->hasPublishedVersion()) {
            return response()->json([
                'message' => 'Pembelajaran ini sedang dalam peninjauan materi oleh Admin BKPSDM. Pendaftaran sementara terkunci.'
            ], 400);
        }

        $komunitas = $pembelajaran->komunitas;
        $isUmum = $komunitas && $komunitas->isUmum();
        $isKpk = $pembelajaran->isKpkCourse();
        $isJptOrAdmin = ($user->rumpun_jabatan === 'JPT')
            || in_array($user->peran, ['root', 'admin_bkpsdm'])
            || in_array('root', (array) $user->roles_list, true)
            || in_array('admin_bkpsdm', (array) $user->roles_list, true);

        // Validasi: Peserta HARUS sudah bergabung ke komunitas penyelenggara
        // Pengecualian hak akses terbuka:
        // 1. Komunitas Umum ($isUmum) - terbuka untuk seluruh ASN lintas rumpun
        // 2. Kursus KPK / Anti Korupsi ($isKpk) - terbuka untuk seluruh ASN tanpa batas komunitas
        // 3. Pejabat Pimpinan Tinggi (JPT) dan Admin BKPSDM/Root ($isJptOrAdmin)
        if (!$isUmum && !$isKpk && !$isJptOrAdmin) {
            $isMember = $user->komunitas()->where('komunitas_pengguna.komunitas_id', $pembelajaran->komunitas_id)->exists();
            if (!$isMember) {
                $namaKomunitas = $komunitas->nama_komunitas ?? 'komunitas terkait';
                return response()->json([
                    'message' => 'Anda harus bergabung dengan "' . $namaKomunitas . '" terlebih dahulu sebelum dapat mendaftar pelatihan ini.'
                ], 403);
            }
        }

        $existingPendaftaran = PendaftaranPembelajaran::where('pengguna_id', $user->pengguna_id)
            ->where('pembelajaran_id', $id)
            ->first();

        if ($existingPendaftaran) {
            if ($existingPendaftaran->status_persetujuan === 'menunggu') {
                return response()->json([
                    'message' => 'Permintaan akses Anda sedang menunggu persetujuan Admin Komunitas.'
                ], 400);
            }
            if ($existingPendaftaran->status_persetujuan === 'disetujui' || is_null($existingPendaftaran->status_persetujuan)) {
                return response()->json(['message' => 'Anda sudah terdaftar di pelatihan ini'], 400);
            }
            // Jika sebelumnya ditolak, izinkan mengajukan ulang (re-apply)
            if ($existingPendaftaran->status_persetujuan === 'ditolak') {
                if ($pembelajaran->wajib_kode_akses && !empty($pembelajaran->kode_akses)) {
                    $inputKode = trim((string) $request->input('kode_akses', ''));
                    if ($inputKode === '' || strtolower($inputKode) !== strtolower(trim((string) $pembelajaran->kode_akses))) {
                        return response()->json([
                            'message' => 'Kode akses kursus salah atau belum dimasukkan. Silakan tanyakan kode akses kepada Admin Komunitas terkait.',
                            'requires_access_code' => true,
                        ], 422);
                    }
                }
                $existingPendaftaran->update([
                    'status_persetujuan' => 'menunggu',
                    'catatan_request' => $request->input('catatan_request'),
                    'catatan_persetujuan' => null,
                    'terdaftar_pada' => now(),
                ]);
                return response()->json([
                    'message' => 'Permintaan akses berhasil diajukan ulang ke Admin Komunitas.',
                    'status_persetujuan' => 'menunggu'
                ]);
            }
        }

        // Validasi Kode Akses Kursus jika diaktifkan oleh Admin Komunitas
        if ($pembelajaran->wajib_kode_akses && !empty($pembelajaran->kode_akses)) {
            $inputKode = trim((string) $request->input('kode_akses', ''));
            if ($inputKode === '' || strtolower($inputKode) !== strtolower(trim((string) $pembelajaran->kode_akses))) {
                return response()->json([
                    'message' => 'Kode akses kursus salah atau belum dimasukkan. Silakan tanyakan kode akses kepada Admin Komunitas terkait.',
                    'requires_access_code' => true,
                ], 422);
            }
        }

        $butuhPersetujuan = (bool) $pembelajaran->butuh_persetujuan;
        $statusPersetujuan = $butuhPersetujuan ? 'menunggu' : 'disetujui';

        PendaftaranPembelajaran::create([
            'pengguna_id' => $user->pengguna_id,
            'pembelajaran_id' => $id,
            'status_pendaftaran' => 'terdaftar',
            'status_persetujuan' => $statusPersetujuan,
            'catatan_request' => $request->input('catatan_request'),
            'disetujui_pada' => $butuhPersetujuan ? null : now(),
            'persentase_progres' => 0,
            'terdaftar_pada' => now()
        ]);

        return response()->json([
            'message' => $butuhPersetujuan 
                ? 'Permintaan akses berhasil diajukan. Menunggu persetujuan Admin Komunitas.'
                : 'Berhasil mendaftar ke pelatihan',
            'status_persetujuan' => $statusPersetujuan,
            'butuh_persetujuan' => $butuhPersetujuan
        ]);
    }
}
