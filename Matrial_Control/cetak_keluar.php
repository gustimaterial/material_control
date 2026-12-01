<?php
require 'koneksi.php';

$kode_trx = isset($_GET['kode_trx']) ? trim($_GET['kode_trx']) : '';

// LOGIKA EMBED LOGO BASE64
$pathLogo = __DIR__ . '/logo.png';
$logoBase64 = '';
if (file_exists($pathLogo)) {
    $type = pathinfo($pathLogo, PATHINFO_EXTENSION);
    $data = file_get_contents($pathLogo);
    $logoBase64 = 'data:image/' . $type . ';base64,' . base64_encode($data);
}

if ($kode_trx != '') {
    // Mode 1: Cetak Form Transaksi Spesifik
    $stmt = $pdo->prepare("
        SELECT k.*, 
               COALESCE(mat.nama_barang, 'Material Dihapus') AS nama_barang, 
               COALESCE(mat.satuan, 'Unit') AS satuan, 
               COALESCE(p.nama, 'Profil Dihapus') AS nama_profil, 
               COALESCE(p.kategori, '-') AS kategori,
               COALESCE(p.lokasi, '-') AS lokasi_profil
        FROM barang_keluar k 
        LEFT JOIN material mat ON k.id_barang = mat.id 
        LEFT JOIN profil_pemakai p ON k.id_profil = p.id
        WHERE k.kode_trx = ?
        ORDER BY k.id ASC
    ");
    $stmt->execute([$kode_trx]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $header = $items[0] ?? null;
    $judul = "FORM PENGAMBILAN MATERIAL";
} else {
    // Mode 2: Cetak Master Rekap Stok Gudang
    $items = $pdo->query("SELECT * FROM material ORDER BY nama_barang ASC")->fetchAll(PDO::FETCH_ASSOC);
    $header = null;
    $judul = "LAPORAN REKAPITULASI STOK MASTER MATERIAL";
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title><?= $judul ?></title>
    <style>
        body { font-family: 'Arial', sans-serif; font-size: 10pt; color: #000; margin: 15px; }
        
        /* HEADER KOP NAMA PERUSAHAAN & ALAMAT KANTOR */
        table.kop-table { width: 100%; border-collapse: collapse; border-bottom: 2px solid #b89752; padding-bottom: 5px; margin-bottom: 15px; }
        table.kop-table td { vertical-align: middle; border: none; padding: 0; }
        .company-title { font-size: 16pt; font-weight: bold; color: #b89752; margin: 0; }
        .company-sub { font-size: 9pt; font-weight: bold; color: #555; letter-spacing: 1px; margin: 0; }
        .company-address { font-size: 8pt; color: #444; text-align: right; line-height: 1.2; }
        
        .form-title { text-align: center; font-size: 12pt; font-weight: bold; margin-bottom: 15px; text-transform: uppercase; }
        
        /* LAYOUT META HEADER DETAIL TRANSAKSI */
        table.meta-header-table { width: 100%; border-collapse: collapse; margin-bottom: 15px; }
        table.meta-header-table td { vertical-align: top; font-size: 10pt; border: none; padding: 0; }
        
        .u-line { text-decoration: underline; font-weight: bold; }
        .u-line-text { text-decoration: underline; }
        
        table.data-table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        table.data-table th, table.data-table td { border: 1px solid #000; padding: 5px 6px; font-size: 9.5pt; }
        table.data-table th { background-color: #f2f2f2; text-align: center; }
        
        .text-center { text-align: center; }
        .fw-bold { font-weight: bold; }
        
        /* TABLE PENGESAHAN 5 KOLOM */
        table.sig-table { width: 100%; border-collapse: collapse; margin-top: 35px; page-break-inside: avoid; }
        table.sig-table th { border-bottom: 1px solid #000; padding-bottom: 4px; font-weight: normal; text-align: center; font-size: 9.5pt; }
        table.sig-table td { padding-top: 50px; text-align: center; font-size: 9.5pt; vertical-align: bottom; }
        
        @media print {
            .no-print { display: none; }
            body { margin: 0; }
        }
    </style>
</head>
<body onload="window.print()">

    <div class="no-print" style="margin-bottom: 15px; text-align: right;">
        <button onclick="window.print()" style="padding: 6px 12px; cursor: pointer;">Cetak Dokumen</button>
    </div>

    <!-- KOP HEADER DENGAN GAMBAR LOGO BASE64 -->
    <table class="kop-table">
        <tr>
            <td width="55%">
                <img width="558" height="90" src="asset/logo.png" align="left" hspace="12" v:shapes="Picture_x0020_1">
            </td>
        </tr>
    </table>

    <div class="form-title"><?= $judul ?></div>

    <?php if ($kode_trx != '' && $header): ?>
    <!-- METADATA DETAIL TRANSAKSI & DATE/TIME KANAN -->
    <table class="meta-header-table">
        <tr>
            <!-- SISI KIRI: METADATA -->
            <td width="60%">
                <table style="width: 100%; border-collapse: collapse;">
                    <tr>
                        <td width="35%" style="padding: 2px 0;">Mandor / Subcont</td>
                        <td width="65%" style="padding: 2px 0;">: <span class="u-line"><?= htmlspecialchars($header['nama_profil']) ?></span></td>
                    </tr>
                    <tr>
                        <td style="padding: 2px 0;">Name Gudang</td>
                        <td style="padding: 2px 0;">: <span class="u-line">Probolinggo</span></td>
                    </tr>
                    <tr>
                        <td style="padding: 2px 0;">Jenis Pekerjaan</td>
                        <td style="padding: 2px 0;">: <span class="u-line-text"><?= htmlspecialchars($header['kategori'] ?? 'Cluster / Subfeeder / Mainfeeder') ?></span></td>
                    </tr>
                    <tr>
                        <td style="padding: 2px 0;">Site</td>
                        <td style="padding: 2px 0;">: <b><?= htmlspecialchars($header['catatan'] ?: $header['lokasi_profil'] ?: '-') ?></b></td>
                    </tr>
                </table>
            </td>
            
            <!-- SISI KANAN: DATE & TIME -->
            <td width="40%" style="text-align: right;">
                <div style="display: inline-block; text-align: left;">
                    <b>Date</b> <span class="u-line"><?= date('d F Y', strtotime($header['tanggal'])) ?></span><br>
                    <b>Time :</b> <span class="u-line">&nbsp;&nbsp;<?= date('H.i', strtotime($header['tanggal'] . ' ' . date('H:i:s'))) ?>&nbsp;&nbsp;</span><br>
                    <i style="font-size: 8pt; color: #333;">*(Harus diisi lengkap)</i>
                </div>
            </td>
        </tr>
    </table>

    <table class="data-table">
        <thead>
            <tr>
                <th width="8%">No</th>
                <th>Nama Material</th>
                <th width="20%">Qty Keluar</th>
                <th width="25%">Keterangan / Site</th>
            </tr>
        </thead>
        <tbody>
            <?php $no = 1; foreach($items as $row): ?>
            <tr>
                <td class="text-center"><?= $no++ ?></td>
                <td class="fw-bold"><?= htmlspecialchars($row['nama_barang']) ?></td>
                <td class="text-center fw-bold"><?= $row['jumlah'] ?> <?= htmlspecialchars($row['satuan']) ?></td>
                <td><?= htmlspecialchars($row['catatan'] ?: '-') ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <?php else: ?>

    <!-- CETAK STOK MASTER GUDANG -->
    <table class="data-table">
        <thead>
            <tr>
                <th width="8%">No</th>
                <th>Nama Material Master</th>
                <th width="25%">Stok Available</th>
                <th width="20%">Satuan</th>
            </tr>
        </thead>
        <tbody>
            <?php $no = 1; foreach($items as $m): ?>
            <tr>
                <td class="text-center"><?= $no++ ?></td>
                <td class="fw-bold"><?= htmlspecialchars($m['nama_barang']) ?></td>
                <td class="text-center fw-bold"><?= number_format($m['stok']) ?></td>
                <td class="text-center"><?= htmlspecialchars($m['satuan']) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <?php endif; ?>

    <!-- LEMBAR PENGESAHAN 5 KOLOM -->
    <table class="sig-table">
        <thead>
            <tr>
                <th width="20%">Dibuat Oleh</th>
                <th width="20%">Diperiksa Oleh</th>
                <th width="20%">Disetujui Oleh</th>
                <th width="20%">Dikeluarkan Oleh</th>
                <th width="20%">Diambil Oleh</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>Wasbang</td>
                <td>Regional Project<br>Manager</td>
                <td>Kepala Gudang</td>
                <td>Admin Material<br>Regional</td>
                <td>Mandor/Subcont</td>
            </tr>
        </tbody>
    </table>

</body>
</html>