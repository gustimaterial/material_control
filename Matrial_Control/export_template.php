<?php
ob_start();
session_start();
require 'koneksi.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

function hasColumn(PDO $pdo, string $table, string $column): bool {
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `$table` LIKE '$column'");
        return $stmt && $stmt->fetch(PDO::FETCH_ASSOC) !== false;
    } catch (Exception $e) {
        return false;
    }
}

function formatTanggalSlash(?string $dateStr): string {
    if (empty($dateStr) || $dateStr === '0000-00-00') return '-';
    $ts = strtotime($dateStr);
    if (!$ts) return htmlspecialchars($dateStr);
    return date('d/m/Y', $ts);
}

function getLogoBase64(): string {
    $assetDir = __DIR__ . '/asset';
    if (is_dir($assetDir)) {
        $files = @scandir($assetDir);
        if (is_array($files)) {
            foreach ($files as $f) {
                if ($f === '.' || $f === '..') continue;
                $full = $assetDir . '/' . $f;
                $ext  = strtolower(pathinfo($f, PATHINFO_EXTENSION));
                if (is_file($full) && in_array($ext, ['png', 'jpg', 'jpeg', 'webp'])) {
                    $mime = ($ext === 'png') ? 'image/png' : (($ext === 'webp') ? 'image/webp' : 'image/jpeg');
                    $raw  = @file_get_contents($full);
                    if ($raw !== false && $raw !== '') {
                        return 'data:' . $mime . ';base64,' . base64_encode($raw);
                    }
                }
            }
        }
    }

    $fallbacks = [
        __DIR__ . '/logo.png',
        __DIR__ . '/logo.jpg',
        __DIR__ . '/logo.jpeg',
    ];
    foreach ($fallbacks as $path) {
        if (is_file($path) && is_readable($path)) {
            $ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $mime = ($ext === 'png') ? 'image/png' : 'image/jpeg';
            $raw  = @file_get_contents($path);
            if ($raw !== false && $raw !== '') {
                return 'data:' . $mime . ';base64,' . base64_encode($raw);
            }
        }
    }
    return '';
}

function parseSiteDanPekerjaan(?string $rawText): array {
    $text = trim((string)$rawText);
    if ($text === '') {
        return ['site' => '-', 'pekerjaan' => '-'];
    }
    if (preg_match('/^(.*?)\s*\(([^()]+)\)\s*$/', $text, $m)) {
        return [
            'site'      => trim($m[1]) !== '' ? trim($m[1]) : '-',
            'pekerjaan' => trim($m[2]) !== '' ? trim($m[2]) : '-',
        ];
    }
    return ['site' => $text, 'pekerjaan' => '-'];
}

$kode_trx = trim($_GET['kode_trx'] ?? '');
if ($kode_trx === '') {
    ob_end_clean();
    die("Kode transaksi tidak valid.");
}

$user_role   = $_SESSION['role'] ?? 'viewer';
$user_gudang = $_SESSION['id_gudang'] ?? 'PUSAT';
$user_nama   = $_SESSION['nama_lengkap'] ?? 'Admin Gudang';

$gudang_akses = [];
if ($user_role !== 'admin') {
    foreach (explode(',', $user_gudang) as $g) {
        $clean = strtoupper(trim($g));
        if ($clean !== '') $gudang_akses[] = $clean;
    }
    if (empty($gudang_akses)) $gudang_akses = ['PUSAT'];
}

$jenis_doc = '';
$judul_doc = '';
$items     = [];
$has_ttd   = false;
$has_dual  = false;
$has_op5   = false;

if (strpos($kode_trx, 'TRX-IN-') === 0) {
    $jenis_doc = 'masuk';
    $judul_doc = 'FORM PENERIMAAN MATERIAL';
    $has_ttd   = hasColumn($pdo, 'barang_masuk', 'status_approval');
    $has_dual  = hasColumn($pdo, 'barang_masuk', 'ttd1_nama');
    $has_op5   = hasColumn($pdo, 'barang_masuk', 'ttd_operator_image');

    $stmt = $pdo->prepare("
        SELECT m.*, mat.nama_barang, mat.satuan
        FROM barang_masuk m
        JOIN material mat ON m.id_barang = mat.id
        WHERE m.kode_trx = ?
        ORDER BY m.id ASC
    ");
    $stmt->execute([$kode_trx]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

} elseif (strpos($kode_trx, 'TRX-OUT-') === 0) {
    $jenis_doc = 'keluar';
    $judul_doc = 'FORM PENGAMBILAN MATERIAL';
    $has_ttd   = hasColumn($pdo, 'barang_keluar', 'status_approval');
    $has_dual  = hasColumn($pdo, 'barang_keluar', 'ttd1_nama');
    $has_op5   = hasColumn($pdo, 'barang_keluar', 'ttd_operator_image');

    $stmt = $pdo->prepare("
        SELECT k.*, mat.nama_barang, mat.satuan, p.nama AS nama_mandor, p.kategori, p.lokasi
        FROM barang_keluar k
        JOIN material mat ON k.id_barang = mat.id
        JOIN profil_pemakai p ON k.id_profil = p.id
        WHERE k.kode_trx = ?
        ORDER BY k.id ASC
    ");
    $stmt->execute([$kode_trx]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

} elseif (strpos($kode_trx, 'TRX-RET-') === 0) {
    $jenis_doc = 'return';
    $judul_doc = 'FORM PENGEMBALIAN MATERIAL';

    $stmt = $pdo->prepare("
        SELECT r.*, mat.nama_barang, mat.satuan, p.nama AS nama_mandor, p.kategori, p.lokasi
        FROM barang_return r
        JOIN material mat ON r.id_barang = mat.id
        JOIN profil_pemakai p ON r.id_profil = p.id
        WHERE r.kode_trx = ?
        ORDER BY r.id ASC
    ");
    $stmt->execute([$kode_trx]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

} elseif (strpos($kode_trx, 'TRX-TRF-') === 0) {
    $jenis_doc = 'transfer';
    $judul_doc = 'FORM TRANSFER MATERIAL';

    $stmt = $pdo->prepare("
        SELECT t.*, mat.nama_barang, mat.satuan
        FROM transfer_gudang t
        JOIN material mat ON t.id_barang = mat.id
        WHERE t.kode_trx = ?
        ORDER BY t.id ASC
    ");
    $stmt->execute([$kode_trx]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

if (empty($items)) {
    ob_end_clean();
    die("Data transaksi tidak ditemukan untuk kode: " . htmlspecialchars($kode_trx));
}

$head = $items[0];

if ($user_role !== 'admin') {
    if ($jenis_doc === 'transfer') {
        $g_asal   = strtoupper(trim($head['gudang_asal'] ?? ''));
        $g_tujuan = strtoupper(trim($head['gudang_tujuan'] ?? ''));
        if (!in_array($g_asal, $gudang_akses) && !in_array($g_tujuan, $gudang_akses)) {
            ob_end_clean();
            die("Akses Ditolak: Anda tidak memiliki akses ke dokumen transfer ini.");
        }
    } else {
        $g_trx = strtoupper(trim($head['id_gudang'] ?? ''));
        if (!in_array($g_trx, $gudang_akses)) {
            ob_end_clean();
            die("Akses Ditolak: Anda tidak memiliki akses ke dokumen Gudang $g_trx.");
        }
    }
}

$status_app = $has_ttd ? trim((string)($head['status_approval'] ?? 'Pending RPM')) : 'Pending RPM';

// 1. TTD Waspang (Kolom 1 - Dibuat Oleh)
$ttd_waspang_nama  = $has_op5 ? trim((string)($head['ttd_waspang_nama'] ?? '')) : '';
$ttd_waspang_image = ($has_op5 && !empty($head['ttd_waspang_image']) && strpos($head['ttd_waspang_image'], 'data:image/') === 0)
    ? $head['ttd_waspang_image'] : '';

// 2. TTD RPM (Kolom 2 - Diperiksa Oleh)
$ttd1_nama  = $has_dual ? trim((string)($head['ttd1_nama'] ?? '')) : '';
$ttd1_image = ($has_dual && !empty($head['ttd1_image']) && strpos($head['ttd1_image'], 'data:image/') === 0)
    ? $head['ttd1_image'] : '';

// 3. TTD PM / Kepala Gudang (Kolom 3 - Disetujui)
$ttd2_nama  = $has_dual ? trim((string)($head['ttd2_nama'] ?? '')) : '';
$ttd2_image = ($has_dual && !empty($head['ttd2_image']) && strpos($head['ttd2_image'], 'data:image/') === 0)
    ? $head['ttd2_image'] : '';
if ($ttd2_nama === '' && $ttd2_image === '' && $status_app === 'Approved') {
    $ttd2_nama = trim((string)($head['ttd_nama'] ?? ''));
    if (!empty($head['ttd_image']) && strpos($head['ttd_image'], 'data:image/') === 0) {
        $ttd2_image = $head['ttd_image'];
    }
}

// 4. TTD Operator / Admin Material Regional (Kolom 4 - Dikeluarkan Oleh)
$ttd_operator_nama  = $has_op5 ? trim((string)($head['ttd_operator_nama'] ?? '')) : '';
$ttd_operator_image = ($has_op5 && !empty($head['ttd_operator_image']) && strpos($head['ttd_operator_image'], 'data:image/') === 0)
    ? $head['ttd_operator_image'] : '';

// 5. TTD Mandor / Subcont (Kolom 5 - Diambil Oleh)
$ttd_mandor_nama  = $has_op5 ? trim((string)($head['ttd_mandor_nama'] ?? '')) : '';
$ttd_mandor_image = ($has_op5 && !empty($head['ttd_mandor_image']) && strpos($head['ttd_mandor_image'], 'data:image/') === 0)
    ? $head['ttd_mandor_image'] : '';

// Siapkan field informasi header transaksi sesuai gambar
$mandor_display = '-';
$gudang_display = '-';
$pekerjaan_disp = '-';
$site_display   = '-';
$jam_display    = trim((string)($head['jam_trx'] ?? ''));
if ($jam_display === '' && !empty($head['created_at'])) {
    $tsJam = strtotime($head['created_at']);
    if ($tsJam) $jam_display = date('H:i', $tsJam);
}
if ($jam_display === '') $jam_display = '-';

if ($jenis_doc === 'keluar') {
    $parsed         = parseSiteDanPekerjaan($head['catatan'] ?? '');
    $mandor_display = $head['nama_mandor'] ?? '-';
    $site_display   = $parsed['site'];
    $pekerjaan_disp = $parsed['pekerjaan'];
    $gudang_display = 'Gudang ' . ($head['id_gudang'] ?? '') . ($site_display !== '-' ? ' / ' . $site_display : '');
} elseif ($jenis_doc === 'masuk') {
    $parsed         = parseSiteDanPekerjaan($head['keterangan'] ?? '');
    $mandor_display = $head['sumber'] ?? '-';
    $site_display   = $parsed['site'];
    $pekerjaan_disp = $parsed['pekerjaan'] !== '-' ? $parsed['pekerjaan'] : 'Barang Masuk Gudang';
    $gudang_display = 'Gudang ' . ($head['id_gudang'] ?? '');
} elseif ($jenis_doc === 'return') {
    $parsed         = parseSiteDanPekerjaan($head['alasan'] ?? '');
    $mandor_display = $head['nama_mandor'] ?? '-';
    $site_display   = $parsed['site'];
    $pekerjaan_disp = $parsed['pekerjaan'] !== '-' ? $parsed['pekerjaan'] : 'Retur Material';
    $gudang_display = 'Gudang ' . ($head['id_gudang'] ?? '') . ($site_display !== '-' ? ' / ' . $site_display : '');
} elseif ($jenis_doc === 'transfer') {
    $mandor_display = $head['created_by'] ?: 'Transfer Internal';
    $gudang_display = 'Gudang ' . ($head['gudang_asal'] ?? '') . ' -> Gudang ' . ($head['gudang_tujuan'] ?? '');
    $pekerjaan_disp = 'Mutasi Antar Gudang';
    $site_display   = $head['keterangan'] ?: '-';
}

$logo_base64 = getLogoBase64();

$nama_form    = ucwords(strtolower($judul_doc));
$nama_cluster = ($site_display !== '' && $site_display !== '-') ? $site_display : ('Gudang ' . ($head['id_gudang'] ?? ''));
$tgl_file     = (!empty($head['tanggal']) && $head['tanggal'] !== '0000-00-00') ? date('d-m-Y', strtotime($head['tanggal'])) : date('d-m-Y');
$jam_file     = ($jam_display !== '' && $jam_display !== '-') ? str_replace(':', '.', substr($jam_display, 0, 5)) : date('H.i');

$raw_filename  = trim($nama_form . ' - ' . $nama_cluster . ' - ' . $tgl_file . ' ' . $jam_file);
$safe_filename = preg_replace('/[\/\\\\:*?"<>|]+/', '-', $raw_filename) . '.doc';

ob_end_clean();
header("Content-Type: application/vnd.ms-word; charset=utf-8");
header("Content-Disposition: attachment; filename=\"" . $safe_filename . "\"");
header("Pragma: no-cache");
header("Expires: 0");
?>
<html xmlns:o="urn:schemas-microsoft-com:office:office"
      xmlns:w="urn:schemas-microsoft-com:office:word"
      xmlns="http://www.w3.org/TR/REC-html40">
<head>
    <meta charset="UTF-8">
    <title><?= htmlspecialchars($kode_trx) ?></title>
    <style>
        @page {
            size: A4 portrait;
            margin: 1.0cm 1.3cm 1.0cm 1.3cm;
        }
        body {
            font-family: 'Times New Roman', Times, serif;
            font-size: 10.5pt;
            color: #000000;
            line-height: 1.25;
            margin: 0;
            padding: 0;
        }
        .kop-table {
            width: 100%;
            border-collapse: collapse;
            border-bottom: 1.5px solid #b5a36a;
            margin-bottom: 12px;
        }
        .kop-table td {
            padding-bottom: 6px;
            vertical-align: middle;
        }
        .kop-address {
            text-align: right;
            font-family: 'Calibri', 'Arial', sans-serif;
            font-size: 8.5pt;
            color: #4b5563;
            line-height: 1.3;
        }
        .form-title {
            text-align: center;
            font-size: 13pt;
            font-weight: bold;
            letter-spacing: 0.4px;
            margin: 6px 0 8px 0;
            text-transform: uppercase;
        }
        .date-box {
            text-align: right;
            font-size: 10pt;
            margin-bottom: 6px;
            line-height: 1.35;
        }
        .meta-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
            font-size: 10.5pt;
        }
        .meta-table td {
            padding: 3px 2px;
            vertical-align: top;
        }
        .meta-lbl {
            width: 24%;
            font-weight: bold;
        }
        .meta-sep {
            width: 2%;
            text-align: center;
            font-weight: bold;
        }
        .meta-val {
            width: 74%;
        }
        .grid-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 10pt;
        }
        .grid-table th, .grid-table td {
            border: 1px solid #000000;
            padding: 5px 6px;
        }
        .grid-table th {
            font-weight: bold;
            text-align: center;
            background-color: #ffffff;
        }
        .sign-table {
            width: 100%;
            table-layout: fixed;
            border-collapse: collapse;
            border-top: none;
            font-size: 9pt;
        }
        .sign-table td {
            border: 1px solid #000000;
            text-align: center;
            padding: 4px 3px;
        }
        .sign-head td {
            border-top: none;
            height: 24px;
            vertical-align: middle;
        }
        .sign-img-row td {
            height: 62px;
            vertical-align: middle;
        }
        .sign-role-row td {
            height: 36px;
            vertical-align: bottom;
            padding-bottom: 4px;
            font-size: 8.5pt;
            line-height: 1.2;
        }
        .footer-note {
            margin-top: 6px;
            font-size: 8pt;
            color: #111827;
            line-height: 1.3;
        }
    </style>
</head>
<body>

    <!-- KOP SURAT SESUAI GAMBAR -->
    <table class="kop-table">
        <tr>
            <td style="width: 48%; text-align: left;">
                <?php if ($logo_base64 !== ''): ?>
                    <img src="<?= $logo_base64 ?>" width="225" style="width: 225px; height: auto;" alt="BUANA MENARA INDONESIA">
                <?php else: ?>
                    <div style="font-family: Arial, sans-serif; font-size: 18pt; font-weight: bold; color: #b5a36a; line-height: 1;">BUANA</div>
                    <div style="font-family: Arial, sans-serif; font-size: 10pt; letter-spacing: 1px; color: #555555;">MENARA INDONESIA</div>
                <?php endif; ?>
            </td>
            <td class="kop-address" style="width: 52%;">
                Pergudangan Bandara Benda Permai Blok G31<br>
                Jl. Raya Perancis No. 68, Kel. Benda, Kec Benda<br>
                Kota Tangerang, Banten 15125<br>
                <span style="font-size: 7.5pt; color: #6b7280;">Email buanamenaraindonesia@gmail.com</span><br>
                <span style="font-size: 7.5pt; color: #6b7280;">Tlp +62 821-3586-6988</span>
            </td>
        </tr>
    </table>

    <!-- JUDUL FORM -->
    <div class="form-title"><?= htmlspecialchars($judul_doc) ?></div>

    <!-- TANGGAL & JAM KANAN ATAS -->
    <div class="date-box">
        <div><strong>Date: <?= formatTanggalSlash($head['tanggal'] ?? '') ?></strong></div>
        <div><strong>Time: <?= htmlspecialchars($jam_display) ?></strong></div>
        <div style="font-size: 8pt; font-style: italic; font-weight: bold;">*(Harus diisi lengkap)</div>
    </div>

    <!-- INFORMASI MANDOR, GUDANG, JENIS PEKERJAAN, SITE -->
    <table class="meta-table">
        <tr>
            <td class="meta-lbl"><?= $jenis_doc === 'masuk' ? 'Supplier / Sumber' : 'Mandor / Subcont Name' ?></td>
            <td class="meta-sep">:</td>
            <td class="meta-val"><strong><?= htmlspecialchars($mandor_display) ?></strong></td>
        </tr>
        <tr>
            <td class="meta-lbl">Gudang</td>
            <td class="meta-sep">:</td>
            <td class="meta-val"><?= htmlspecialchars($gudang_display) ?></td>
        </tr>
        <tr>
            <td class="meta-lbl">Jenis Pekerjaan</td>
            <td class="meta-sep">:</td>
            <td class="meta-val"><?= htmlspecialchars($pekerjaan_disp) ?></td>
        </tr>
        <tr>
            <td class="meta-lbl">Site</td>
            <td class="meta-sep">:</td>
            <td class="meta-val"><?= htmlspecialchars($site_display) ?></td>
        </tr>
    </table>

    <!-- TABEL MATERIAL (MINIMAL 8 BARIS SESUAI GAMBAR) -->
    <table class="grid-table">
        <thead>
            <tr>
                <th width="7%">No</th>
                <th width="45%">Nama Material</th>
                <th width="20%"><?= $jenis_doc === 'masuk' ? 'Masuk (Qty)' : 'Ambil (Qty)' ?></th>
                <th width="28%">Keterangan</th>
            </tr>
        </thead>
        <tbody>
            <?php
            $total_rows = max(8, count($items));
            for ($i = 0; $i < $total_rows; $i++):
                if (isset($items[$i])):
                    $it = $items[$i];
            ?>
                <tr>
                    <td style="text-align: center; height: 22px;"><?= $i + 1 ?></td>
                    <td><?= htmlspecialchars($it['nama_barang']) ?></td>
                    <td style="text-align: center;"><?= number_format((int)$it['jumlah']) . ' ' . htmlspecialchars($it['satuan']) ?></td>
                    <td></td>
                </tr>
            <?php else: ?>
                <tr>
                    <td style="text-align: center; height: 22px;"><?= $i + 1 ?></td>
                    <td></td>
                    <td></td>
                    <td></td>
                </tr>
            <?php endif; endfor; ?>
        </tbody>
    </table>

    <!-- TABEL PENGESAHAN 5 KOLOM MENYATU PERSIS SEPERTI GAMBAR -->
    <table class="sign-table">
        <tr class="sign-head">
            <td width="20%">Dibuat Oleh</td>
            <td width="20%">Diperiksa Oleh</td>
            <td width="20%">Disetujui</td>
            <td width="20%">Dikeluarkan Oleh</td>
            <td width="20%">Diambil Oleh</td>
        </tr>
        <tr class="sign-img-row">
            <!-- 1. Waspang -->
            <td>
                <?php if ($ttd_waspang_image !== ''): ?>
                    <img src="<?= htmlspecialchars($ttd_waspang_image) ?>" width="95" style="width: 95px; height: auto;" alt="TTD Waspang">
                <?php else: ?>
                     
                <?php endif; ?>
            </td>
            <!-- 2. Regional Project Manager (RPM) -->
            <td>
                <?php if ($ttd1_image !== ''): ?>
                    <img src="<?= htmlspecialchars($ttd1_image) ?>" width="95" style="width: 95px; height: auto;" alt="TTD RPM">
                <?php else: ?>
                     
                <?php endif; ?>
            </td>
            <!-- 3. Project Manager / Kepala Gudang -->
            <td>
                <?php if ($ttd2_image !== ''): ?>
                    <img src="<?= htmlspecialchars($ttd2_image) ?>" width="95" style="width: 95px; height: auto;" alt="TTD PM">
                <?php else: ?>
                     
                <?php endif; ?>
            </td>
            <!-- 4. Admin Material Regional (Operator Gudang) -->
            <td>
                <?php if ($ttd_operator_image !== ''): ?>
                    <img src="<?= htmlspecialchars($ttd_operator_image) ?>" width="95" style="width: 95px; height: auto;" alt="TTD Operator">
                <?php else: ?>
                     
                <?php endif; ?>
            </td>
            <!-- 5. Mandor / Subcont -->
            <td>
                <?php if ($ttd_mandor_image !== ''): ?>
                    <img src="<?= htmlspecialchars($ttd_mandor_image) ?>" width="95" style="width: 95px; height: auto;" alt="TTD Mandor">
                <?php else: ?>
                     
                <?php endif; ?>
            </td>
        </tr>
        <tr class="sign-role-row">
            <td>
                <?php if ($ttd_waspang_nama !== ''): ?>
                    <div style="font-weight: bold; text-decoration: underline;"><?= htmlspecialchars($ttd_waspang_nama) ?></div>
                <?php endif; ?>
                <div>Waspang</div>
            </td>
            <td>
                <?php if ($ttd1_nama !== ''): ?>
                    <div style="font-weight: bold; text-decoration: underline;"><?= htmlspecialchars($ttd1_nama) ?></div>
                <?php endif; ?>
                <div>Regional Project<br>Manager</div>
            </td>
            <td>
                <?php if ($ttd2_nama !== ''): ?>
                    <div style="font-weight: bold; text-decoration: underline;"><?= htmlspecialchars($ttd2_nama) ?></div>
                <?php endif; ?>
                <div>Kepala Gudang</div>
            </td>
            <td>
                <?php if ($ttd_operator_nama !== ''): ?>
                    <div style="font-weight: bold; text-decoration: underline;"><?= htmlspecialchars($ttd_operator_nama) ?></div>
                <?php endif; ?>
                <div>Admin Material<br>Regional</div>
            </td>
            <td>
                <?php if ($ttd_mandor_nama !== ''): ?>
                    <div style="font-weight: bold; text-decoration: underline;"><?= htmlspecialchars($ttd_mandor_nama) ?></div>
                <?php endif; ?>
                <div>Mandor/Subcont</div>
            </td>
        </tr>
    </table>

    <!-- CATATAN FOOTER SESUAI GAMBAR -->
    <div class="footer-note">
        *Satuan setiap material disesuaikan dengan jenis itemnya (misalnya: qty equipment, hasble / roll cable dll.).<br>
        Form ini merupakan bukti sah pengambilan/penyerahan material dalam proses Rollout Project MyRepublic. Semua pihak yang terlibat diharapkan memeriksa dan menandatangani dengan benar.
    </div>

</body>
</html>