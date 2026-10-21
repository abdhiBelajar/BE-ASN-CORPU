<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Laporan Data Komunitas Belajar - BKPSDM</title>
    <style>
        @page {
            size: 297mm 210mm landscape;
            margin: 12mm 12mm 15mm 12mm;
        }
        * {
            box-sizing: border-box;
        }
        body {
            font-family: 'Helvetica', 'Arial', sans-serif;
            color: #1e293b;
            margin: 0;
            padding: 0;
            font-size: 9px;
            line-height: 1.35;
        }
        .header-table {
            width: 100%;
            border-bottom: 2px solid #0f766e;
            padding-bottom: 8px;
            margin-bottom: 12px;
        }
        .kop-instansi {
            text-align: center;
        }
        .kop-instansi h1 {
            font-size: 14px;
            font-weight: bold;
            margin: 0;
            text-transform: uppercase;
            color: #0f172a;
            letter-spacing: 0.5px;
        }
        .kop-instansi h2 {
            font-size: 12px;
            font-weight: bold;
            margin: 2px 0 0 0;
            text-transform: uppercase;
            color: #0f766e;
            letter-spacing: 0.5px;
        }
        .kop-instansi p {
            font-size: 8px;
            color: #64748b;
            margin: 2px 0 0 0;
        }

        .report-title {
            text-align: center;
            margin-bottom: 12px;
        }
        .report-title h3 {
            font-size: 12px;
            font-weight: bold;
            margin: 0;
            text-transform: uppercase;
            color: #1e293b;
        }
        .report-title .subtitle {
            font-size: 8.5px;
            color: #64748b;
            margin-top: 2px;
        }

        .meta-box {
            width: 100%;
            margin-bottom: 12px;
            background-color: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 4px;
            padding: 6px 10px;
        }
        .meta-table {
            width: 100%;
            border-collapse: collapse;
        }
        .meta-table td {
            font-size: 8.5px;
            padding: 2px 6px;
            vertical-align: middle;
        }
        .meta-label {
            color: #64748b;
            font-weight: bold;
            width: 100px;
        }
        .meta-value {
            color: #0f172a;
            font-weight: 600;
        }

        .data-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 6px;
        }
        .data-table th {
            background-color: #0f766e;
            color: #ffffff;
            font-weight: bold;
            text-transform: uppercase;
            font-size: 8px;
            letter-spacing: 0.4px;
            padding: 6px 5px;
            border: 1px solid #0f766e;
            text-align: left;
        }
        .data-table th.center {
            text-align: center;
        }
        .data-table td {
            padding: 5px 6px;
            border: 1px solid #cbd5e1;
            font-size: 8px;
            vertical-align: top;
        }
        .data-table tr:nth-child(even) td {
            background-color: #f8fafc;
        }

        .badge {
            display: inline-block;
            padding: 2px 6px;
            border-radius: 9999px;
            font-size: 7.5px;
            font-weight: bold;
            text-transform: uppercase;
        }
        .badge-aktif {
            background-color: #dcfce7;
            color: #166534;
            border: 1px solid #bbf7d0;
        }
        .badge-menunggu {
            background-color: #fef3c7;
            color: #92400e;
            border: 1px solid #fde68a;
        }
        .badge-ditolak {
            background-color: #fee2e2;
            color: #991b1b;
            border: 1px solid #fecaca;
        }
        .badge-nonaktif {
            background-color: #f1f5f9;
            color: #475569;
            border: 1px solid #e2e8f0;
        }
        .badge-rumpun {
            display: inline-block;
            padding: 1px 5px;
            border-radius: 4px;
            background-color: #e0f2fe;
            color: #0369a1;
            font-weight: 600;
            font-size: 7.5px;
        }
        .badge-rumpun-umum {
            background-color: #ccfbf1;
            color: #0f766e;
            border: 1px solid #99f6e4;
        }

        .footer {
            margin-top: 15px;
            width: 100%;
            font-size: 7.5px;
            color: #94a3b8;
            border-top: 1px dashed #cbd5e1;
            padding-top: 6px;
        }
    </style>
</head>
<body>

    <!-- KOP DOKUMEN -->
    <table class="header-table">
        <tr>
            <td class="kop-instansi">
                <h1>PEMERINTAH KABUPATEN BULELENG</h1>
                <h2>BADAN KEPEGAWAIAN DAN PENGEMBANGAN SUMBER DAYA MANUSIA</h2>
                <p>Jln. Laksamana Baktiseraga (LC), Singaraja - Bali | Sistem Pengembangan Kompetensi ASN Terintegrasi</p>
            </td>
        </tr>
    </table>

    <!-- JUDUL LAPORAN -->
    <div class="report-title">
        <h3>LAPORAN DATA KOMUNITAS BELAJAR</h3>
        <div class="subtitle">Dokumen Resmi Manajemen Komunitas Belajar ASN Lingkup Pemerintah Kabupaten Buleleng</div>
    </div>

    <!-- META INFO FILTER -->
    <div class="meta-box">
        <table class="meta-table">
            <tr>
                <td class="meta-label">Filter Status:</td>
                <td class="meta-value">{{ $filterStatus }}</td>
                <td class="meta-label">Total Komunitas:</td>
                <td class="meta-value">{{ $total }} Komunitas</td>
            </tr>
            <tr>
                <td class="meta-label">Kata Kunci:</td>
                <td class="meta-value">{{ $searchTerm ? '"'.$searchTerm.'"' : '-' }}</td>
                <td class="meta-label">Waktu Cetak:</td>
                <td class="meta-value">{{ $tanggalCetak }}</td>
            </tr>
        </table>
    </div>

    <!-- TABEL DATA KOMUNITAS -->
    <table class="data-table">
        <thead>
            <tr>
                <th class="center" style="width: 25px;">NO</th>
                <th style="width: 200px;">KOMUNITAS</th>
                <th style="width: 160px;">PENGURUS (KETUA & ADMIN)</th>
                <th style="width: 110px;">RUMPUN & ANGGOTA</th>
                <th style="width: 95px;" class="center">STATUS</th>
                <th style="width: 75px;" class="center">TGL DIBUAT</th>
            </tr>
        </thead>
        <tbody>
            @forelse($komunitas as $index => $item)
                <tr>
                    <td class="center" style="vertical-align: middle; font-weight: bold;">{{ $index + 1 }}</td>
                    
                    <!-- Info Komunitas -->
                    <td>
                        <strong style="color: #0f172a; font-size: 8.5px;">{{ $item->nama_komunitas }}</strong>
                        <div style="color: #64748b; font-size: 7px; margin-top: 1px;">ID: #{{ $item->komunitas_id }}</div>
                        @if($item->deskripsi)
                            <div style="color: #475569; font-size: 7.5px; margin-top: 2px;">{{ $item->deskripsi }}</div>
                        @endif
                    </td>

                    <!-- Pengurus -->
                    <td>
                        <div>
                            <span style="font-weight: bold; color: #b45309;">Ketua:</span> 
                            <span>{{ $item->nama_ketua ?: '-' }}</span>
                            @if($item->nip_ketua)
                                <div style="font-size: 7px; color: #64748b; font-family: monospace;">NIP: {{ $item->nip_ketua }}</div>
                            @endif
                        </div>
                        <div style="margin-top: 3px;">
                            <span style="font-weight: bold; color: #0f766e;">Admin:</span> 
                            <span>{{ $item->nama_admin ?: '-' }}</span>
                            @if($item->nip_admin)
                                <div style="font-size: 7px; color: #64748b; font-family: monospace;">NIP: {{ $item->nip_admin }}</div>
                            @endif
                        </div>
                    </td>

                    <!-- Rumpun & Anggota -->
                    <td>
                        <div>
                            @if($item->rumpun_jabatan === 'UMUM')
                                <span class="badge-rumpun badge-rumpun-umum">UMUM (Semua Rumpun)</span>
                            @else
                                <span class="badge-rumpun">{{ $item->rumpun_jabatan ?: '-' }}</span>
                            @endif
                        </div>
                        <div style="color: #475569; font-size: 7.5px; margin-top: 3px;">
                            <strong>{{ $item->jumlah_anggota ?? 0 }}</strong> Anggota
                        </div>
                    </td>

                    <!-- Status -->
                    <td class="center">
                        @if($item->status === 'aktif')
                            <span class="badge badge-aktif">Aktif</span>
                        @elseif($item->status === 'menunggu_persetujuan')
                            <span class="badge badge-menunggu">Menunggu ACC</span>
                        @elseif($item->status === 'ditolak')
                            <span class="badge badge-ditolak">Ditolak</span>
                            @if($item->alasan_penolakan)
                                <div style="font-size: 6.5px; color: #dc2626; margin-top: 2px; font-style: italic;">
                                    "{{ $item->alasan_penolakan }}"
                                </div>
                            @endif
                        @else
                            <span class="badge badge-nonaktif">Nonaktif</span>
                        @endif
                    </td>

                    <!-- Tanggal Dibuat -->
                    <td class="center" style="font-size: 7.5px; color: #64748b;">
                        {{ $item->dibuat_pada ? \Illuminate\Support\Carbon::parse($item->dibuat_pada)->format('d/m/Y') : '-' }}
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" class="center" style="padding: 20px; color: #94a3b8;">
                        Tidak ada data komunitas yang sesuai dengan filter atau kata kunci pencarian.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <!-- FOOTER INFORMASI SISTEM -->
    <table class="footer">
        <tr>
            <td style="text-align: left;">
                Dicetak secara otomatis dari Sistem Pembelajaran & Manajemen Komunitas BKPSDM Kabupaten Buleleng
            </td>
            <td style="text-align: right;">
                Halaman 1 dari 1
            </td>
        </tr>
    </table>

</body>
</html>
