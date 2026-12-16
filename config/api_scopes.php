<?php

return [
    'integration:ping' => [
        'group' => 'Umum',
        'label' => 'Uji Koneksi & Identitas Client',
        'description' => 'Mengakses endpoint ping untuk verifikasi token dan melihat daftar scope aktif client.',
    ],
    'kursus:read' => [
        'group' => 'Pembelajaran',
        'label' => 'Baca Katalog Pembelajaran',
        'description' => 'Membaca daftar pelatihan/kursus terpublikasi beserta informasi dasar JP dan kategori.',
    ],
    'pegawai:read' => [
        'group' => 'Kepegawaian',
        'label' => 'Baca Data Pegawai ASN',
        'description' => 'Membaca data referensi ASN yang terdaftar pada sistem CORPU.',
    ],
    'jp:read' => [
        'group' => 'Kepegawaian',
        'label' => 'Baca Rekap JP ASN',
        'description' => 'Membaca capaian Jam Pelajaran (JP) pegawai dari pelatihan yang telah diselesaikan.',
    ],
    'sertifikat:read' => [
        'group' => 'Sertifikat',
        'label' => 'Baca & Verifikasi Sertifikat',
        'description' => 'Membaca daftar dan status validasi sertifikat pelatihan ASN.',
    ],
];
