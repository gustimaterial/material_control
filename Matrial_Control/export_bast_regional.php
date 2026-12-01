<?php
session_start();
if (empty($_SESSION['user_id'])) {
    die("Akses ditolak. Silakan login terlebih dahulu.");
}

if (file_exists(__DIR__ . '/koneksi.php')) {
    require_once __DIR__ . '/koneksi.php';
} elseif (file_exists(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
} elseif (file_exists(__DIR__ . '/db.php')) {
    require_once __DIR__ . '/db.php';
}

if (!isset($pdo) || !($pdo instanceof PDO)) {
    die("Koneksi database (\$pdo) tidak ditemukan.");
}

function eBast($str): string {
    return htmlspecialchars((string) ($str ?? ''), ENT_QUOTES, 'UTF-8');
}

// =========================================================================
// 1. AUTO-MIGRASI KOLOM TTD & JAM_TRX
// =========================================================================
try {
    $colsKeluar = [
        'jam_trx'            => "VARCHAR(20) NULL",
        'status_approval'    => "VARCHAR(50) NOT NULL DEFAULT 'Pending Operator'",
        'ttd_operator_nama'  => "VARCHAR(100) NULL",
        'ttd_operator_image' => "LONGTEXT NULL",
        'ttd_rpm_nama'       => "VARCHAR(100) NULL",
        'ttd_rpm_image'      => "LONGTEXT NULL",
        'ttd_pm_nama'        => "VARCHAR(100) NULL",
        'ttd_pm_image'       => "LONGTEXT NULL",
        'ttd_kagud_nama'     => "VARCHAR(100) NULL",
        'ttd_kagud_image'    => "LONGTEXT NULL",
        'ttd_subcon_nama'    => "VARCHAR(100) NULL",
        'ttd_subcon_image'   => "LONGTEXT NULL",
        'ttd_waspang_nama'   => "VARCHAR(100) NULL",
        'ttd_waspang_image'  => "LONGTEXT NULL",
    ];
    foreach ($colsKeluar as $col => $def) {
        if (!$pdo->query("SHOW COLUMNS FROM `barang_keluar` LIKE '$col'")->fetch()) {
            $pdo->exec("ALTER TABLE `barang_keluar` ADD COLUMN `$col` $def");
        }
    }

    $colsTransfer = [
        'jam_trx'              => "VARCHAR(20) NULL",
        'status_approval'      => "VARCHAR(50) NOT NULL DEFAULT 'Pending MC Asal'",
        'ttd_pengirim_nama'    => "VARCHAR(100) NULL",
        'ttd_pengirim_image'   => "LONGTEXT NULL",
        'ttd_rpm_asal_nama'    => "VARCHAR(100) NULL",
        'ttd_rpm_asal_image'   => "LONGTEXT NULL",
        'ttd_penerima_nama'    => "VARCHAR(100) NULL",
        'ttd_penerima_image'   => "LONGTEXT NULL",
        'ttd_rpm_tujuan_nama'  => "VARCHAR(100) NULL",
        'ttd_rpm_tujuan_image' => "LONGTEXT NULL",
        'ttd_tl_asal_nama'     => "VARCHAR(100) NULL",
        'ttd_tl_asal_image'    => "LONGTEXT NULL",
        'ttd_tl_tujuan_nama'   => "VARCHAR(100) NULL",
        'ttd_tl_tujuan_image'  => "LONGTEXT NULL",
    ];
    foreach ($colsTransfer as $col => $def) {
        if (!$pdo->query("SHOW COLUMNS FROM `transfer_gudang` LIKE '$col'")->fetch()) {
            $pdo->exec("ALTER TABLE `transfer_gudang` ADD COLUMN `$col` $def");
        }
    }
} catch (Exception $e) {}

// =========================================================================
// 2. AMBIL DATA TRANSAKSI (DETEKSI REGIONAL vs VENDOR)
// =========================================================================
$kode_trx = trim($_GET['kode_trx'] ?? '');
$mode     = strtolower(trim($_GET['mode'] ?? 'pdf')); // word | pdf | excel

if ($kode_trx === '') {
    die("Parameter kode_trx tidak valid.");
}

$stReg = $pdo->prepare("
    SELECT t.*, m.nama_barang, m.satuan, m.kategori
    FROM transfer_gudang t
    JOIN material m ON t.id_barang = m.id
    WHERE t.kode_trx = ?
    ORDER BY t.id ASC
");
$stReg->execute([$kode_trx]);
$items = $stReg->fetchAll(PDO::FETCH_ASSOC);

$isRegional = !empty($items);

if (!$isRegional) {
    $stVnd = $pdo->prepare("
        SELECT k.*, m.nama_barang, m.satuan, m.kategori, COALESCE(p.nama, 'VENDOR EKSTERNAL') AS nama_vendor_db
        FROM barang_keluar k
        JOIN material m ON k.id_barang = m.id
        LEFT JOIN profil_pemakai p ON k.id_profil = p.id
        WHERE k.kode_trx = ?
        ORDER BY k.id ASC
    ");
    $stVnd->execute([$kode_trx]);
    $items = $stVnd->fetchAll(PDO::FETCH_ASSOC);
}

if (empty($items)) {
    die("Data dokumen BAST (<code>" . eBast($kode_trx) . "</code>) tidak ditemukan.");
}

$head   = $items[0];
$ketRaw = (string) ($isRegional ? ($head['keterangan'] ?? '') : ($head['catatan'] ?? ''));

$meta = [
    'jenis'         => $isRegional ? 'Transfer / Peminjaman Regional' : 'Transfer / Peminjaman Vendor',
    'keperluan'     => '',
    'gdg_asal'      => strtoupper((string) ($isRegional ? $head['gudang_asal'] : $head['id_gudang'])),
    'vendor_asal'   => 'PT. Buana Menara Indonesia',
    'alamat_asal'   => '',
    'pic_asal'      => '',
    'hp_asal'       => '',
    'gdg_tujuan'    => strtoupper((string) ($isRegional ? $head['gudang_tujuan'] : ($head['nama_vendor_db'] ?? ''))),
    'vendor_tujuan' => $isRegional ? 'PT. Buana Menara Indonesia' : ($head['nama_vendor_db'] ?? ''),
    'alamat_tujuan' => '',
    'pic_tujuan'    => '',
    'hp_tujuan'     => '',
];

if (preg_match('/^\[(.*?)\]\s*(?:(.*?)\s*\|\s*)?ASAL\s*\((.*?)\s*-\s*(.*?)\):\s*Alamat:\s*(.*?),\s*PIC:\s*(.*?)\s*\((.*?)\)\s*\|\s*PENERIMA(?:\s*VENDOR)?\s*\((.*?)\s*-\s*(.*?)\):\s*Alamat:\s*(.*?),\s*PIC:\s*(.*?)\s*\((.*?)\)$/s', $ketRaw, $m)) {
    $meta['jenis']         = trim($m[1]);
    $meta['keperluan']     = trim($m[2]);
    $meta['gdg_asal']      = trim($m[3]);
    $meta['vendor_asal']   = trim($m[4]);
    $meta['alamat_asal']   = trim($m[5]);
    $meta['pic_asal']      = trim($m[6]);
    $meta['hp_asal']       = trim($m[7]);
    if ($isRegional) {
        $meta['gdg_tujuan']    = trim($m[8]);
        $meta['vendor_tujuan'] = trim($m[9]);
    } else {
        $meta['vendor_tujuan'] = trim($m[8]);
        $meta['gdg_tujuan']    = trim($m[9]);
    }
    $meta['alamat_tujuan'] = trim($m[10]);
    $meta['pic_tujuan']    = trim($m[11]);
    $meta['hp_tujuan']     = trim($m[12]);
}

$bulanIndo = [
    '01' => 'januari', '02' => 'februari', '03' => 'maret', '04' => 'april',
    '05' => 'mei', '06' => 'juni', '07' => 'juli', '08' => 'agustus',
    '09' => 'september', '10' => 'oktober', '11' => 'november', '12' => 'desember'
];
$tglRaw  = (string) ($head['tanggal'] ?? date('Y-m-d'));
$tglPart = explode('-', $tglRaw);
$tglIndo = (count($tglPart) === 3)
    ? ((int) $tglPart[2] . ' ' . ($isRegional ? ($bulanIndo[$tglPart[1]] ?? $tglPart[1]) : strtoupper($bulanIndo[$tglPart[1]] ?? $tglPart[1])) . ' ' . $tglPart[0])
    : $tglRaw;

// =========================================================================
// HELPER RENDER GAMBAR TTD DENGAN DIMENSI EKSPLISIT (AGAR FIT 1 HALAMAN WORD)
// =========================================================================
function renderTtdImg($img, int $maxW = 72, int $maxH = 42): string {
    $img = trim((string) ($img ?? ''));
    if (strpos($img, 'data:image/') !== 0) {
        return ' ';
    }

    $w = $maxW;
    $h = $maxH;

    $parts = explode(',', $img, 2);
    if (count($parts) === 2) {
        $bin = base64_decode($parts[1], true);
        if ($bin !== false && function_exists('getimagesizefromstring')) {
            $info = @getimagesizefromstring($bin);
            if (!empty($info[0]) && !empty($info[1])) {
                $ratio = min($maxW / $info[0], $maxH / $info[1]);
                $w = max(20, (int) round($info[0] * $ratio));
                $h = max(15, (int) round($info[1] * $ratio));
            }
        }
    }

    return '<img src="' . eBast($img) . '" width="' . $w . '" height="' . $h . '" style="width:' . $w . 'px; height:' . $h . 'px; display:inline-block;">';
}

$safeFilename = preg_replace('/[^A-Za-z0-9_\-]/', '_', $kode_trx);
if ($mode === 'word') {
    header("Content-Type: application/vnd.ms-word; charset=UTF-8");
    header("Content-Disposition: attachment; filename=\"{$safeFilename}.doc\"");
} elseif ($mode === 'excel') {
    header("Content-Type: application/vnd.ms-excel; charset=UTF-8");
    header("Content-Disposition: attachment; filename=\"{$safeFilename}.xls\"");
} else {
    header("Content-Type: text/html; charset=UTF-8");
}
?>
<!DOCTYPE html>
<html lang="id" xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word">
<head>
    <meta charset="UTF-8">
    <title>BERITA ACARA SERAH TERIMA MATERIAL - <?= eBast($kode_trx) ?></title>
    <style>
        @page {
            size: A4 portrait;
            margin: 12mm 14mm 12mm 14mm;
        }
        body {
            font-family: Arial, Helvetica, sans-serif;
            font-size: 10.5pt;
            color: #000;
            line-height: 1.35;
            margin: 0;
            padding: <?= $mode === 'pdf' ? '14px' : '0' ?>;
        }
        .sheet {
            width: 100%;
            max-width: 710px;
            margin: 0 auto;
        }
        .logo-bar {
            margin-bottom: 6px;
        }
        .logo-text {
            font-size: 18pt;
            font-weight: bold;
            color: #1f3c88;
            font-family: Arial, sans-serif;
        }
        .doc-title {
            text-align: center;
            font-size: 13pt;
            font-weight: bold;
            margin: 4px 0 10px 0;
            text-transform: uppercase;
        }
        .pihak-block {
            margin-left: 20px;
            margin-bottom: 2px;
        }
        .pihak-block table td {
            padding: 1px 4px;
            vertical-align: top;
            font-size: 10pt;
        }
        .item-table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            margin-top: 8px;
            margin-bottom: 12px;
        }
        .item-table th, .item-table td {
            border: 1px solid #000;
            padding: 4px 5px;
            font-size: 9.5pt;
            word-wrap: break-word;
        }
        .item-table th {
            text-align: center;
            font-weight: bold;
            background: #ffffff;
        }
        .ttd-table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            margin-top: 6px;
        }
        .ttd-table th, .ttd-table td {
            border: 1px solid #000;
            text-align: center;
            vertical-align: middle;
            padding: 3px 2px;
            font-size: 8.5pt;
            word-wrap: break-word;
        }
        .ttd-table th {
            font-weight: bold;
            background: #ffffff;
        }
        .ttd-box-sign {
            height: 48px;
            text-align: center;
            vertical-align: middle;
        }
        .ttd-box-name {
            height: 36px;
            vertical-align: bottom !important;
            padding-bottom: 4px !important;
            line-height: 1.15;
        }
        .footnote {
            font-size: 8pt;
            font-style: italic;
            margin-top: 5px;
            line-height: 1.3;
        }
        .no-print-bar {
            background: #f8f9fa;
            border: 1px solid #dee2e6;
            padding: 10px 14px;
            margin-bottom: 14px;
            border-radius: 6px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .btn-print {
            background: #dc3545;
            color: #fff;
            border: none;
            padding: 7px 14px;
            border-radius: 4px;
            font-weight: bold;
            cursor: pointer;
        }
        @media print {
            .no-print-bar { display: none !important; }
            body { padding: 0; }
        }
    </style>
</head>
<body>
<div class="sheet">

    <?php if ($mode === 'pdf'): ?>
        <div class="no-print-bar">
            <span><strong>Pratinjau Dokumen BAST:</strong> <?= eBast($kode_trx) ?></span>
            <button class="btn-print" onclick="window.print()">Cetak / Simpan PDF</button>
        </div>
    <?php endif; ?>

    <!-- LOGO MORAREPUBLIC -->
    <div class="logo-bar">
        <span style="color:#ff5722; font-size:17pt;">🚀</span>
        <span class="logo-text">MoraRepublic</span>
    </div>

    <!-- JUDUL DOKUMEN -->
    <div class="doc-title">BERITA ACARA SERAH TERIMA MATERIAL</div>

    <p style="margin: 0 0 6px 0; font-size: 10pt;">Kami yang bertanda tangan dibawah ini:</p>

    <?php if ($isRegional): ?>
        <!-- GAMBAR 1: PIHAK PERTAMA & KEDUA (REGIONAL / ANTAR GUDANG) -->
        <div class="pihak-block">
            <table>
                <tr><td width="105">Nama</td><td width="10">:</td><td><?= eBast($meta['vendor_asal']) ?></td></tr>
                <tr><td>Region Asal</td><td>:</td><td><?= eBast($meta['gdg_asal']) ?></td></tr>
                <tr><td>Alamat</td><td>:</td><td><?= eBast($meta['alamat_asal']) ?></td></tr>
                <tr><td>PIC</td><td>:</td><td><?= eBast($meta['pic_asal']) ?></td></tr>
                <tr><td>No.HP</td><td>:</td><td><?= eBast($meta['hp_asal']) ?></td></tr>
            </table>
        </div>
        <div style="margin-bottom: 8px; font-size: 10pt;">Selanjutnya disebut <strong>PIHAK PERTAMA</strong></div>

        <div class="pihak-block">
            <table>
                <tr><td width="105">Nama</td><td width="10">:</td><td><?= eBast($meta['vendor_tujuan']) ?></td></tr>
                <tr><td>Region Tujuan</td><td>:</td><td><?= eBast($meta['gdg_tujuan']) ?></td></tr>
                <tr><td>Alamat</td><td>:</td><td><?= eBast($meta['alamat_tujuan']) ?></td></tr>
                <tr><td>PIC</td><td>:</td><td><?= eBast($meta['pic_tujuan']) ?></td></tr>
                <tr><td>No.HP</td><td>:</td><td><?= eBast($meta['hp_tujuan']) ?></td></tr>
            </table>
        </div>
        <div style="margin-bottom: 10px; font-size: 10pt;">Selanjutnya disebut <strong>PIHAK KEDUA</strong></div>

    <?php else: ?>
        <!-- GAMBAR 2: PIHAK PERTAMA & KEDUA (KE VENDOR LAIN) -->
        <div class="pihak-block">
            <table>
                <tr><td width="105">Nama</td><td width="10">:</td><td><?= eBast($meta['vendor_asal']) ?></td></tr>
                <tr><td>Vendor Asal</td><td>:</td><td><?= eBast($meta['gdg_asal']) ?></td></tr>
                <tr><td>Alamat</td><td>:</td><td><?= eBast($meta['alamat_asal']) ?></td></tr>
                <tr><td>PIC</td><td>:</td><td><?= eBast($meta['pic_asal']) ?></td></tr>
                <tr><td>No.HP</td><td>:</td><td><?= eBast($meta['hp_asal']) ?></td></tr>
            </table>
        </div>
        <div style="margin-bottom: 8px; font-size: 10pt;">Selanjutnya disebut <strong>PIHAK PERTAMA</strong></div>

        <div class="pihak-block">
            <table>
                <tr><td width="105">Nama</td><td width="10">:</td><td><?= eBast($meta['vendor_tujuan']) ?></td></tr>
                <tr><td>Vendor Tujuan</td><td>:</td><td><?= eBast($meta['gdg_tujuan']) ?></td></tr>
                <tr><td>Alamat</td><td>:</td><td><?= eBast($meta['alamat_tujuan']) ?></td></tr>
                <tr><td>PIC</td><td>:</td><td><?= eBast($meta['pic_tujuan']) ?></td></tr>
                <tr><td>No.HP</td><td>:</td><td><?= eBast($meta['hp_tujuan']) ?></td></tr>
            </table>
        </div>
        <div style="margin-bottom: 10px; font-size: 10pt;">Selanjutnya disebut <strong>PIHAK KEDUA</strong></div>
    <?php endif; ?>

    <!-- PARAGRAF PERNYATAAN SERAH TERIMA -->
    <p style="margin: 0 0 8px 0; font-size: 10pt; text-align: justify;">
        <strong>PIHAK PERTAMA</strong> menyerahkan <strong>MATERIAL MILIK PT. EKA MORA REPUBLIK</strong> kepada <strong>PIHAK KEDUA</strong> dan <strong>PIHAK KEDUA</strong> menyatakan telah menerima barang dari <strong>PIHAK</strong> pertama pada tanggal <strong><?= eBast($tglIndo) ?></strong> berupa :
    </p>

    <!-- TABEL RINCIAN MATERIAL -->
    <table class="item-table">
        <thead>
            <tr>
                <th width="6%">NO</th>
                <th width="44%">MATERIAL DESCRIPTION</th>
                <th width="14%">JUMLAH<br>BARANG</th>
                <th width="12%">SATUAN</th>
                <th width="24%">REMARK</th>
            </tr>
        </thead>
        <tbody>
            <?php
            $no = 1;
            foreach ($items as $it):
                $remarkRow = ($no === 1 && $meta['keperluan'] !== '') ? $meta['keperluan'] : '';
                ?>
                <tr>
                    <td style="text-align:center;"><?= $no++ ?></td>
                    <td style="text-align:center; font-weight:bold;"><?= eBast($it['nama_barang']) ?></td>
                    <td style="text-align:center;"><?= number_format((int) $it['jumlah']) ?></td>
                    <td style="text-align:center;"><?= eBast(strtoupper($it['satuan'])) ?></td>
                    <td style="text-align:center;"><?= eBast($remarkRow) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php while ($no <= 5): ?>
                <tr>
                    <td style="text-align:center;"><?= $no++ ?></td>
                    <td> </td>
                    <td> </td>
                    <td> </td>
                    <td> </td>
                </tr>
            <?php endwhile; ?>
        </tbody>
    </table>

    <?php if ($isRegional): ?>
        <!-- GAMBAR 1: TABEL PENGESAHAN REGIONAL (URUTAN: 1 -> 2 -> 3 -> 4) -->
        <table class="ttd-table">
            <colgroup>
                <col style="width:18%;">
                <col style="width:17%;">
                <col style="width:17%;">
                <col style="width:14%;">
                <col style="width:14%;">
                <col style="width:20%;">
            </colgroup>
            <tr>
                <th>Dibuat Oleh</th>
                <th colspan="2">Diperiksa Oleh</th>
                <th colspan="2">Disetujui Oleh</th>
                <th>Diterima Oleh</th>
            </tr>
            <tr>
                <!-- 1. MC Regional Asal -->
                <td class="ttd-box-sign"><?= renderTtdImg($head['ttd_pengirim_image'] ?? '', 68, 40) ?></td>
                <!-- 2. RPM Gudang Asal -->
                <td class="ttd-box-sign"><?= renderTtdImg($head['ttd_rpm_asal_image'] ?? '', 68, 40) ?></td>
                <!-- 4. RPM Gudang Tujuan -->
                <td class="ttd-box-sign"><?= renderTtdImg($head['ttd_rpm_tujuan_image'] ?? '', 68, 40) ?></td>
                <!-- TL Gudang Asal -->
                <td class="ttd-box-sign"><?= renderTtdImg($head['ttd_tl_asal_image'] ?? '', 58, 40) ?></td>
                <!-- TL Gudang Tujuan -->
                <td class="ttd-box-sign"><?= renderTtdImg($head['ttd_tl_tujuan_image'] ?? '', 58, 40) ?></td>
                <!-- 3. MC Regional Tujuan -->
                <td class="ttd-box-sign"><?= renderTtdImg($head['ttd_penerima_image'] ?? '', 68, 40) ?></td>
            </tr>
            <tr>
                <td class="ttd-box-name">
                    <div style="font-weight:bold;"><?= eBast($head['ttd_pengirim_nama'] ?? '') ?></div>
                    <div>................</div>
                    <div>MC Regional Asal</div>
                </td>
                <td class="ttd-box-name">
                    <div style="font-weight:bold;"><?= eBast($head['ttd_rpm_asal_nama'] ?? '') ?></div>
                    <div>................</div>
                    <div>RPM Gudang Asal</div>
                </td>
                <td class="ttd-box-name">
                    <div style="font-weight:bold;"><?= eBast($head['ttd_rpm_tujuan_nama'] ?? '') ?></div>
                    <div>................</div>
                    <div>RPM Gudang Tujuan</div>
                </td>
                <td class="ttd-box-name">
                    <div style="font-weight:bold;"><?= eBast($head['ttd_tl_asal_nama'] ?? '') ?></div>
                    <div>............</div>
                    <div>TL Gudang Asal</div>
                </td>
                <td class="ttd-box-name">
                    <div style="font-weight:bold;"><?= eBast($head['ttd_tl_tujuan_nama'] ?? '') ?></div>
                    <div>............</div>
                    <div>TL Gudang Tujuan</div>
                </td>
                <td class="ttd-box-name">
                    <div style="font-weight:bold;"><?= eBast($head['ttd_penerima_nama'] ?? '') ?></div>
                    <div>................</div>
                    <div>MC Regional Tujuan</div>
                </td>
            </tr>
        </table>

    <?php else: ?>
        <!-- GAMBAR 2: TABEL PENGESAHAN VENDOR (URUTAN: 1. MC Regional BMI -> 2. RPM BMI -> 3. PM BMI -> 4. VENDOR) -->
        <?php
        $namaMcBmi  = $head['ttd_operator_nama'] ?? '';
        $imgMcBmi   = $head['ttd_operator_image'] ?? '';
        $namaPmBmi  = $head['ttd_pm_nama'] ?? '';
        $imgPmBmi   = $head['ttd_pm_image'] ?? '';
        $namaRpmBmi = !empty($head['ttd_rpm_nama']) ? $head['ttd_rpm_nama'] : ($head['ttd_waspang_nama'] ?? '');
        $imgRpmBmi  = !empty($head['ttd_rpm_image']) ? $head['ttd_rpm_image'] : ($head['ttd_waspang_image'] ?? '');
        $namaVendor = $head['ttd_subcon_nama'] ?? '';
        $imgVendor  = $head['ttd_subcon_image'] ?? '';
        ?>
        <table class="ttd-table">
            <colgroup>
                <col style="width:20%;">
                <col style="width:20%;">
                <col style="width:20%;">
                <col style="width:20%;">
                <col style="width:20%;">
            </colgroup>
            <tr>
                <th>Dibuat Oleh</th>
                <th>Diperiksa Oleh</th>
                <th>Disetujui Oleh</th>
                <th>Diketahui Oleh</th>
                <th>Di serahkan<br>Oleh</th>
            </tr>
            <tr>
                <!-- 1. MC Regional BMI -->
                <td class="ttd-box-sign"><?= renderTtdImg($imgMcBmi, 75, 42) ?></td>
                <!-- 3. PM BMI -->
                <td class="ttd-box-sign"><?= renderTtdImg($imgPmBmi, 75, 42) ?></td>
                <!-- 2. RPM BMI -->
                <td class="ttd-box-sign"><?= renderTtdImg($imgRpmBmi, 75, 42) ?></td>
                <!-- TL MYREP -->
                <td class="ttd-box-sign"> </td>
                <!-- 4. VENDOR -->
                <td class="ttd-box-sign"><?= renderTtdImg($imgVendor, 75, 42) ?></td>
            </tr>
            <tr>
                <td class="ttd-box-name">
                    <div style="font-weight:bold;"><?= eBast($namaMcBmi) ?></div>
                    <div>................</div>
                    <div>MC Regional BMI</div>
                </td>
                <td class="ttd-box-name">
                    <div style="font-weight:bold;"><?= eBast($namaPmBmi) ?></div>
                    <div>................</div>
                    <div>PM BMI</div>
                </td>
                <td class="ttd-box-name">
                    <div style="font-weight:bold;"><?= eBast($namaRpmBmi) ?></div>
                    <div>................</div>
                    <div>RPM BMI</div>
                </td>
                <td class="ttd-box-name">
                    <div style="font-weight:bold;"> </div>
                    <div>................</div>
                    <div>TL MYREP</div>
                </td>
                <td class="ttd-box-name">
                    <div style="font-weight:bold;"><?= eBast($namaVendor) ?></div>
                    <div>................</div>
                    <div>VENDOR</div>
                </td>
            </tr>
        </table>
    <?php endif; ?>

    <!-- CATATAN KAKI -->
    <div class="footnote">
        *Satuan setiap material disesuaikan dengan jenis itemnya (misalnya: qty equipment, haspel / roll cable dll.).<br>
        *Form ini merupakan bukti sah subkontraktor untuk pencatatan material dalam proses Rollout Project MyRepublic. Semua pihak yang terlibat wajib memastikan keakuratan data.
    </div>

</div>

<?php if ($mode === 'pdf'): ?>
<script>
    window.addEventListener('load', function () {
        setTimeout(function () { window.print(); }, 400);
    });
</script>
<?php endif; ?>
</body>
</html>