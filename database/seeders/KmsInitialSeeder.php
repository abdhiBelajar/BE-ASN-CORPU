<?php

namespace Database\Seeders;

use App\Models\Kms\KmsCategory;
use App\Models\Kms\KmsGuideline;
use App\Models\Kms\KmsSetting;
use Illuminate\Database\Seeder;

/**
 * Seeder awal idempoten untuk panduan konten, pengaturan teknis, dan kategori KMS.
 */
class KmsInitialSeeder extends Seeder
{
    public function run(): void
    {
        $this->seedGuidelines();
        $this->seedSettings();
        $this->seedCategories();
    }

    protected function seedGuidelines(): void
    {
        $guidelines = [
            [
                'section_key' => KmsGuideline::SECTION_GENERAL,
                'title' => 'Panduan Umum dan Pedoman Pengelolaan KMS',
                'subtitle' => 'Tujuan, alur kontribusi, peninjauan, dan standar publikasi aset pengetahuan ASN CORPU.',
                'sort_order' => 1,
                'checklist_items' => [
                    'Tujuan utama KMS adalah mendokumentasikan, memvalidasi, dan membagikan pengetahuan kerja ASN lintas perangkat daerah.',
                    'Admin Komunitas masuk menggunakan akun LMS ASN CORPU, menyusun draft, melengkapi metadata, dan wajib melampirkan Surat Pernyataan keabsahan materi (PDF) sebelum mengajukan ke Admin BKPSDM.',
                    'Admin BKPSDM melakukan pemeriksaan administratif termasuk pratinjau Surat Pernyataan dan dapat menunjuk Reviewer / Subject Matter Expert (SME).',
                    'Kontributor memperbaiki materi bila ada catatan revisi sebelum persetujuan final dan publikasi oleh Admin BKPSDM.',
                ],
                'content_body' => <<<'MD'
### 1. Tujuan Pengelolaan Pengetahuan
Knowledge Management System (KMS) ASN CORPU Kabupaten Buleleng mengumpulkan praktik baik, standar operasional, kajian teknis, serta materi pembelajaran agar dapat dimanfaatkan kembali oleh seluruh ASN dan masyarakat sesuai tingkat visibilitasnya.

### 2. Alur Kontribusi dan Pengajuan
1. Masuk ke portal menggunakan akun LMS ASN CORPU yang memiliki peran Admin Komunitas.
2. Buat pengetahuan baru dalam status draft melalui menu Kontribusi Pengetahuan.
3. Lengkapi judul, deskripsi, kategori, tag, sumber referensi, serta materi utama (dokumen PDF, video YouTube, artikel, atau tautan eksternal).
4. Wajib unggah Surat Pernyataan keabsahan materi dalam format PDF (.pdf) sebelum mengirimkan pengajuan.
5. Periksa pratinjau sebelum mengajukan pengajuan ke Admin BKPSDM.

### 3. Mekanisme Review dan Approval
Admin BKPSDM memeriksa kelengkapan administratif termasuk Surat Pernyataan yang dilampirkan, dan dapat menugaskan Reviewer / Subject Matter Expert (SME) untuk menilai validitas substansi. Setiap revisi, persetujuan, penolakan, dan publikasi tercatat dalam riwayat versi dan log audit.

### 4. Standar Publikasi
Konten yang disetujui Admin BKPSDM dipublikasikan ke Repository KMS dengan pilihan visibilitas Publik (terbuka bagi umum) atau Internal ASN (khusus pengguna LMS yang login).
MD,
            ],
            [
                'section_key' => KmsGuideline::SECTION_CONTENT_QUALITY,
                'title' => 'Standar Kualitas Konten',
                'subtitle' => 'Kriteria substansi agar aset pengetahuan akurat, relevan, dan mudah dipahami.',
                'sort_order' => 2,
                'checklist_items' => [
                    'Originalitas: karya asli kontributor atau kompilasi resmi dengan atribusi sumber yang sah.',
                    'Validitas informasi: selaras dengan peraturan perundang-undangan dan kebijakan instansi terbaru.',
                    'Relevansi: bermanfaat langsung bagi peningkatan kompetensi ASN atau layanan publik.',
                    'Kejelasan sumber: mencantumkan rujukan regulasi, buku, atau dokumen resmi.',
                    'Struktur informasi: disusun sistematis dari tujuan, langkah/isi inti, hingga kesimpulan.',
                ],
                'content_body' => <<<'MD'
### Kriteria Penilaian Kualitas Konten
Setiap pengajuan pengetahuan akan dinilai berdasarkan enam aspek utama:
1. **Originalitas**: Materi bukan hasil plagiarisme dan menghormati hak cipta.
2. **Validitas Informasi**: Data, angka, serta rujukan regulasi harus akurat dan dapat diverifikasi.
3. **Relevansi**: Topik mendukung tugas jabatan ASN, tata kelola pemerintahan, atau layanan masyarakat.
4. **Kejelasan Sumber**: Cantumkan nama regulasi, instansi penerbit, atau referensi penulis pada kolom sumber.
5. **Struktur Informasi**: Gunakan judul yang deskriptif, ringkasan padat, dan pembagian subtopik yang runtut.
6. **Manfaat Pengetahuan**: Materi memberikan panduan praktis atau wawasan yang dapat diterapkan kembali oleh pembaca.
MD,
            ],
            [
                'section_key' => KmsGuideline::SECTION_VIDEO_GUIDE,
                'title' => 'Panduan Materi Video',
                'subtitle' => 'Ketentuan teknis tautan YouTube, rasio layar, resolusi, durasi, dan kualitas audio visual.',
                'sort_order' => 3,
                'checklist_items' => [
                    'Gunakan tautan resmi YouTube yang dapat diputar secara publik atau unlisted.',
                    'Rasio aspek video yang disarankan mengikuti standar layar lebar (16:9).',
                    'Pastikan audio suara narator terdengar jernih tanpa kebisingan latar berlebih.',
                    'Cantumkan sumber materi bila mengutip rekaman resmi instansi lain.',
                ],
                'content_body' => <<<'MD'
### Ketentuan Teknis Materi Video
1. **Sumber Video**: Masukkan URL YouTube yang valid (youtube.com atau youtu.be) dan bukan video berstatus private.
2. **Kualitas Audio dan Visual**: Narasi terdengar jelas, tampilan teks/slide pada layar tajam, serta pencahayaan memadai.
3. **Standar Rasio, Resolusi, dan Durasi**: Mengikuti parameter teknis aktif yang dikonfigurasi oleh Admin BKPSDM pada sistem pengaturan KMS.
4. **Kepatuhan Sumber**: Pastikan video tidak melanggar hak cipta musik atau rekaman pihak ketiga.
MD,
            ],
            [
                'section_key' => KmsGuideline::SECTION_PDF_GUIDE,
                'title' => 'Panduan Materi PDF',
                'subtitle' => 'Standar format berkas, batas ukuran, keterbacaan teks, dan kelengkapan referensi.',
                'sort_order' => 4,
                'checklist_items' => [
                    'Berkas wajib berformat PDF (.pdf) asli, bukan gambar buram tanpa teks.',
                    'Ukuran berkas tidak melebihi batas maksimal yang ditetapkan Admin BKPSDM.',
                    'Memiliki struktur jelas meliputi sampul/judul, daftar isi (untuk dokumen panjang), isi, dan daftar pustaka.',
                    'Pastikan grafik, tabel, dan tangkapan layar terbaca jelas saat diperbesar.',
                ],
                'content_body' => <<<'MD'
### Ketentuan Teknis Dokumen PDF
1. **Format Berkas**: Hanya menerima berkas PDF standar (.pdf) yang lolos verifikasi tipe berkas di server.
2. **Batas Ukuran Berkas**: Ukuran maksimal mengikuti konfigurasi dinamis yang ditetapkan oleh Admin BKPSDM.
3. **Keterbacaan dan Struktur**: Gunakan ukuran huruf yang nyaman dibaca, tata letak rapi, serta tabel/diagram beresolusi baik.
4. **Kejelasan Referensi**: Sertakan halaman sumber atau rujukan regulasi pada bagian akhir dokumen.
MD,
            ],
        ];

        foreach ($guidelines as $item) {
            KmsGuideline::updateOrCreate(
                ['section_key' => $item['section_key']],
                [
                    'title' => $item['title'],
                    'subtitle' => $item['subtitle'],
                    'content_body' => $item['content_body'],
                    'checklist_items' => $item['checklist_items'],
                    'sort_order' => $item['sort_order'],
                    'is_active' => true,
                ]
            );
        }
    }

    protected function seedSettings(): void
    {
        $settings = [
            [
                'setting_key' => 'pdf_max_size_kb',
                'setting_value' => '10240',
                'value_type' => 'integer',
                'description' => 'Ukuran maksimal berkas PDF lampiran KMS dalam kilobyte (default 10240 KB = 10 MB).',
            ],
            [
                'setting_key' => 'pdf_allowed_extensions',
                'setting_value' => json_encode(['pdf']),
                'value_type' => 'json',
                'description' => 'Daftar ekstensi dokumen lampiran yang diizinkan.',
            ],
            [
                'setting_key' => 'video_min_duration_minutes',
                'setting_value' => '2',
                'value_type' => 'integer',
                'description' => 'Durasi minimal materi video pembelajaran dalam menit.',
            ],
            [
                'setting_key' => 'video_max_duration_minutes',
                'setting_value' => '60',
                'value_type' => 'integer',
                'description' => 'Durasi maksimal materi video pembelajaran dalam menit.',
            ],
            [
                'setting_key' => 'video_min_resolution',
                'setting_value' => '720p (1280x720)',
                'value_type' => 'string',
                'description' => 'Resolusi minimal yang disarankan untuk materi video.',
            ],
            [
                'setting_key' => 'video_aspect_ratio',
                'setting_value' => '16:9',
                'value_type' => 'string',
                'description' => 'Rasio aspek standar pemutar video.',
            ],
            [
                'setting_key' => 'video_allowed_hosts',
                'setting_value' => json_encode(['youtube.com', 'www.youtube.com', 'youtu.be', 'm.youtube.com']),
                'value_type' => 'json',
                'description' => 'Daftar domain YouTube yang diizinkan pada input URL video.',
            ],
            [
                'setting_key' => 'max_attachments_per_knowledge',
                'setting_value' => '5',
                'value_type' => 'integer',
                'description' => 'Jumlah maksimal lampiran PDF pada satu item pengetahuan.',
            ],
            [
                'setting_key' => 'thumbnail_max_size_kb',
                'setting_value' => '2048',
                'value_type' => 'integer',
                'description' => 'Ukuran maksimal gambar thumbnail pengetahuan dalam kilobyte (2048 KB = 2 MB).',
            ],
        ];

        foreach ($settings as $item) {
            KmsSetting::updateOrCreate(
                ['setting_key' => $item['setting_key']],
                [
                    'setting_value' => $item['setting_value'],
                    'value_type' => $item['value_type'],
                    'description' => $item['description'],
                ]
            );
        }
    }

    protected function seedCategories(): void
    {
        $categories = [
            [
                'name' => 'Tata Kelola Pemerintahan dan SPBE',
                'slug' => 'tata-kelola-pemerintahan-spbe',
                'description' => 'Arsitektur pemerintahan digital, keamanan informasi, dan integrasi layanan elektronik.',
                'icon' => 'ShieldCheck',
                'sort_order' => 1,
            ],
            [
                'name' => 'Manajemen Kepegawaian ASN',
                'slug' => 'manajemen-kepegawaian-asn',
                'description' => 'Pengembangan kompetensi, disiplin ASN, layanan mutasi, kepangkatan, dan kinerja pegawai.',
                'icon' => 'Users',
                'sort_order' => 2,
            ],
            [
                'name' => 'Pengelolaan Keuangan dan Perencanaan',
                'slug' => 'pengelolaan-keuangan-perencanaan',
                'description' => 'Perencanaan program kerja, penganggaran daerah, penatausahaan, dan akuntabilitas kinerja.',
                'icon' => 'FileSpreadsheet',
                'sort_order' => 3,
            ],
            [
                'name' => 'Pelayanan Publik dan Inovasi',
                'slug' => 'pelayanan-publik-inovasi',
                'description' => 'Praktik baik pelayanan prima, inovasi perangkat daerah, dan standar layanan masyarakat.',
                'icon' => 'Lightbulb',
                'sort_order' => 4,
            ],
            [
                'name' => 'Regulasi, Hukum, dan SOP',
                'slug' => 'regulasi-hukum-sop',
                'description' => 'Standar operasional prosedur, kajian regulasi daerah, dan pedoman pelaksanaan teknis.',
                'icon' => 'BookOpen',
                'sort_order' => 5,
            ],
        ];

        foreach ($categories as $item) {
            KmsCategory::firstOrCreate(
                ['slug' => $item['slug']],
                [
                    'name' => $item['name'],
                    'description' => $item['description'],
                    'icon' => $item['icon'],
                    'sort_order' => $item['sort_order'],
                    'is_active' => true,
                ]
            );
        }
    }
}
