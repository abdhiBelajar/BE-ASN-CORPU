<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Sertifikat Pelatihan KPK - {{ $nomorSertifikat }}</title>
    <style>
        @page {
            size: 297mm 210mm landscape;
            margin: 0;
        }
        * {
            box-sizing: border-box;
        }
        html, body {
            margin: 0;
            padding: 0;
            width: 297mm;
            height: 210mm;
            font-family: 'Helvetica', 'Arial', sans-serif;
            color: #111827;
            background-color: #FAF6EF;
        }
        .page {
            position: relative;
            width: 297mm;
            height: 210mm;
            page-break-inside: avoid;
            clear: both;
        }
        .page-break {
            page-break-after: always;
        }
        .bg-container {
            position: absolute;
            top: 0;
            left: 0;
            width: 297mm;
            height: 210mm;
            z-index: 1;
        }
        .bg-image {
            width: 297mm;
            height: 210mm;
            display: block;
        }
        .content-layer {
            position: absolute;
            top: 0;
            left: 0;
            width: 297mm;
            height: 210mm;
            z-index: 10;
        }

        /* ================= HALAMAN 1 (MUKA SERTIFIKAT) ================= */
        .main-text-area {
            position: absolute;
            top: 25.5mm;
            left: 45mm;
            width: 207mm;
            text-align: center;
        }
        .cert-title {
            font-family: 'Times-Bold', 'Times New Roman', Georgia, serif;
            font-size: 42pt;
            font-weight: bold;
            letter-spacing: 2.5px;
            color: #0E2540;
            margin: 0;
            padding: 0;
            text-transform: uppercase;
            line-height: 1;
        }
        .cert-number {
            font-size: 12pt;
            font-weight: bold;
            letter-spacing: 1.5px;
            color: #0E2540;
            margin-top: 3.5mm;
        }
        .cert-subtitle {
            font-size: 13pt;
            color: #1F2937;
            margin-top: 3mm;
        }
        .participant-name {
            font-size: 25pt;
            font-weight: bold;
            color: #000000;
            margin-top: 3.5mm;
            letter-spacing: 0.5px;
            line-height: 1.2;
        }
        .participant-nip {
            font-size: 13pt;
            font-weight: bold;
            color: #000000;
            margin-top: 1.5mm;
        }
        .participant-unit {
            font-size: 11.5pt;
            font-weight: bold;
            color: #000000;
            margin-top: 1.5mm;
            line-height: 1.3;
        }
        .divider-line {
            width: 170mm;
            border-top: 2px solid #000000;
            margin: 3.5mm auto 3.5mm auto;
        }
        .role-text {
            font-size: 13pt;
            color: #1F2937;
            margin: 0;
        }
        .course-title {
            font-size: 15.5pt;
            font-weight: bold;
            color: #000000;
            margin-top: 2mm;
            line-height: 1.35;
            text-transform: uppercase;
        }
        .course-desc {
            font-size: 11.5pt;
            color: #1F2937;
            margin-top: 2.5mm;
            line-height: 1.4;
        }
        .issue-date {
            font-size: 14pt;
            font-weight: bold;
            color: #7A0C16;
            margin-top: 4mm;
        }

        /* ================= HALAMAN 2 (LAMPIRAN JP) ================= */
        .lampiran-header {
            position: absolute;
            top: 31mm;
            left: 35mm;
            width: 227mm;
            text-align: center;
        }
        .lampiran-title {
            font-size: 20pt;
            font-weight: bold;
            color: #111827;
            margin: 0;
            padding: 0;
            line-height: 1.2;
            letter-spacing: 0.5px;
        }
        .lampiran-subtitle {
            font-size: 11.5pt;
            color: #374151;
            margin-top: 2.5mm;
            margin-bottom: 0;
        }
        .table-container {
            position: absolute;
            top: 54mm;
            left: 45mm;
            width: 207mm;
        }
        .jp-table {
            width: 100%;
            border-collapse: collapse;
            background-color: #FFFFFF;
            border: 1.5px solid #8B0000;
        }
        .jp-table th {
            background-color: #8B0000;
            color: #FFFFFF;
            font-size: 9.5pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            padding: 2.8mm 2.5mm;
            border: 1px solid #7F1D1D;
            text-align: center;
        }
        .jp-table td {
            font-size: 8.5pt;
            padding: 2.2mm 3.5mm;
            border: 1px solid #D1D5DB;
            color: #111827;
            line-height: 1.25;
        }
        .col-no {
            width: 7%;
            text-align: center;
            font-weight: bold;
        }
        .col-materi {
            width: 77%;
            text-align: left;
            font-weight: bold;
        }
        .col-jp {
            width: 16%;
            text-align: center;
            font-weight: bold;
        }
        .total-row td {
            background-color: #FDE68A;
            color: #000000;
            font-size: 9.5pt;
            font-weight: bold;
            border-top: 1.5px solid #8B0000;
            padding: 2.5mm 3.5mm;
        }
        .total-row .total-title {
            text-align: center;
            letter-spacing: 1.2px;
        }
        .total-row .total-value {
            text-align: center;
        }

        /* QR Code di Halaman 1 (Kiri Bawah, Sejajar TTE) */
        .qr-section-p1 {
            position: absolute;
            left: 46mm;
            top: 153.5mm;
            width: 30mm;
            text-align: center;
            z-index: 15;
        }
        .qr-image-p1 {
            width: 24mm;
            height: 24mm;
            display: block;
            margin: 0 auto;
        }
        .qr-label-p1 {
            font-size: 7.5pt;
            font-weight: bold;
            color: #1F2937;
            margin-top: 1.2mm;
            text-align: center;
            letter-spacing: 0.3px;
        }
    </style>
</head>
<body>
    <!-- ================= HALAMAN 1: MUKA SERTIFIKAT ================= -->
    <div class="page">
        @if (!empty($page1Bg))
            <div class="bg-container">
                <img src="{{ $page1Bg }}" class="bg-image" alt="Background Halaman 1">
            </div>
        @endif

        <div class="content-layer">
            <div class="main-text-area">
                <h1 class="cert-title">SERTIFIKAT</h1>
                <div class="cert-number">NO : {{ $nomorSertifikat }}</div>
                <div class="cert-subtitle">Diberikan kepada</div>
                
                <div class="participant-name">{{ $namaPeserta }}</div>
                <div class="participant-nip">NIP {{ $nip }}</div>
                <div class="participant-unit">Unit Kerja: {{ $unitKerja }}</div>

                <div class="divider-line"></div>

                <div class="role-text">Sebagai Peserta</div>
                <div class="course-title">"{!! strtoupper(e($judulPembelajaran)) !!}"</div>

                <div class="course-desc">
                    yang diselenggarakan secara daring, selama {{ $durasiJp }} Jam Pelajaran (JP) oleh BKPSDM Kabupaten Buleleng
                </div>

                <div class="issue-date">{{ $tanggalTerbit }}</div>
            </div>

            @if (!empty($qrCode))
                <div class="qr-section-p1">
                    <img src="{{ $qrCode }}" class="qr-image-p1" alt="QR Validasi">
                    <div class="qr-label-p1">Validasi Sertifikat</div>
                </div>
            @endif
        </div>
    </div>

    <!-- PEMISAH HALAMAN (PAGE BREAK DOMPDF) -->
    <div class="page-break"></div>

    <!-- ================= HALAMAN 2: LAMPIRAN JP ================= -->
    <div class="page">
        @if (!empty($page2Bg))
            <div class="bg-container">
                <img src="{{ $page2Bg }}" class="bg-image" alt="Background Halaman 2">
            </div>
        @endif

        <div class="content-layer">
            <div class="lampiran-header">
                <h2 class="lampiran-title">Daftar Materi dan Jumlah Jam Pelajaran (JP)</h2>
                <div class="lampiran-subtitle">Learning Management System Buleleng ASN CORPU</div>
            </div>

            <div class="table-container">
                <table class="jp-table">
                    <thead>
                        <tr>
                            <th class="col-no">No.</th>
                            <th class="col-materi">MATERI</th>
                            <th class="col-jp">JAM PELAJARAN</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($modulList as $index => $modul)
                            <tr>
                                <td class="col-no">{{ $index + 1 }}</td>
                                <td class="col-materi">Modul {{ $modul['urutan'] }}: {{ $modul['judul'] }}</td>
                                <td class="col-jp">{{ $modul['jp'] }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td class="col-no">1</td>
                                <td class="col-materi">{{ $judulPembelajaran }}</td>
                                <td class="col-jp">{{ $durasiJp }} JP</td>
                            </tr>
                        @endforelse
                    </tbody>
                    <tfoot>
                        <tr class="total-row">
                            <td colspan="2" class="total-title">TOTAL</td>
                            <td class="total-value">{{ $totalJp }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>
</body>
</html>

