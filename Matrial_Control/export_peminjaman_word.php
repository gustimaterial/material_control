<?php
session_start();
require 'koneksi.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

function getPrimaryKeyColumn(PDO $pdo, string $table, array $fallbacks = ['id']): string {
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `$table`");
        if (!$stmt) return $fallbacks[0];
        $cols = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($cols as $col) {
            if (strtoupper((string)($col['Key'] ?? '')) === 'PRI') {
                return $col['Field'];
            }
        }
        $fields = array_column($cols, 'Field');
        foreach ($fallbacks as $fb) {
            if (in_array($fb, $fields, true)) return $fb;
        }
        return $fields[0] ?? $fallbacks[0];
    } catch (Exception $e) {
        return $fallbacks[0];
    }
}

$kode_trx = trim($_GET['kode_trx'] ?? '');
if ($kode_trx === '') {
    die("Parameter kode_trx tidak ditemukan.");
}

$matPk = getPrimaryKeyColumn($pdo, 'material', ['id', 'id_barang', 'id_material']);
$pmPk  = getPrimaryKeyColumn($pdo, 'peminjaman_material', ['id', 'id_peminjaman', 'id_bast']);

$st = $pdo->prepare("
    SELECT pm.*, mat.nama_barang, mat.satuan
    FROM peminjaman_material pm
    JOIN material mat ON pm.id_barang = mat.`$matPk`
    WHERE pm.kode_trx = ?
    ORDER BY pm.`$pmPk` ASC
");
$st->execute([$kode_trx]);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

if (empty($rows)) {
    die("Data BAST dengan kode transaksi " . htmlspecialchars($kode_trx) . " tidak ditemukan.");
}

$head       = $rows[0];
$jenisBast  = strtolower(trim($head['jenis_bast'] ?? 'peminjaman')); // peminjaman | transfer
$jenisPinjam = strtolower(trim($head['jenis_pinjam'] ?? 'regional')); // regional | vendor

$judulDokumen = ($jenisBast === 'transfer')
    ? 'BERITA ACARA SERAH TERIMA (BAST) TRANSFER MATERIAL'
    : 'BERITA ACARA SERAH TERIMA (BAST) PEMINJAMAN MATERIAL';

$subJudulDokumen = ($jenisPinjam === 'regional')
    ? 'ANTAR REGIONAL / ANTAR GUDANG'
    : 'ANTAR VENDOR / MITRA KERJA (PBMI)';

$tanggalIndo = !empty($head['tanggal']) ? date('d/m/Y', strtotime($head['tanggal'])) : '-';
$jamTrx      = trim($head['jam_trx'] ?? '');
$estKembali  = ($jenisBast === 'peminjaman' && !empty($head['estimasi_kembali']))
    ? date('d/m/Y', strtotime($head['estimasi_kembali']))
    : '-';

// =========================================================================
// SIAPKAN BAGIAN GAMBAR TTD UNTUK MHTML (AGAR TAMPIL DI MICROSOFT WORD)
// =========================================================================
$mhtmlParts = [];
$boundary   = "----=_NextPart_BAST_" . md5($kode_trx);

function registerMhtmlImage(?string $dataUri, string $cidName, array &$mhtmlParts): string {
    $dataUri = trim((string)$dataUri);
    if ($dataUri === '' || strpos($dataUri, 'data:image/') !== 0) {
        return '';
    }
    if (!preg_match('/^data:(image\/[a-zA-Z0-9.+-]+);base64,(.+)$/s', $dataUri, $matches)) {
        return '';
    }
    $mimeType   = $matches[1];
    $rawBase64  = preg_replace('/\s+/', '', $matches[2]);
    $ext        = ($mimeType === 'image/jpeg' || $mimeType === 'image/jpg') ? 'jpg' : 'png';
    $virtualUrl = "file:///C:/{$cidName}.{$ext}";

    $mhtmlParts[] = [
        'location' => $virtualUrl,
        'mime'     => $mimeType,
        'base64'   => chunk_split($rawBase64, 76, "\r\n")
    ];

    return $virtualUrl;
}

$imgTtd1 = registerMhtmlImage($head['ttd1_image'] ?? '', 'ttd_1', $mhtmlParts);
$imgTtd2 = registerMhtmlImage($head['ttd2_image'] ?? '', 'ttd_2', $mhtmlParts);
$imgTtd3 = registerMhtmlImage($head['ttd3_image'] ?? '', 'ttd_3', $mhtmlParts);
$imgTtd4 = registerMhtmlImage($head['ttd4_image'] ?? '', 'ttd_4', $mhtmlParts);

function renderTtdCell(string $jabatan, ?string $nama, string $imgUrl, ?string $waktu): string {
    $namaTampil  = trim((string)$nama) !== '' ? htmlspecialchars($nama) : '____________________';
    $waktuTampil = !empty($waktu) ? '<div style="font-size:8pt;color:#555;">' . date('d/m/Y H:i', strtotime($waktu)) . '</div>' : '<div style="font-size:8pt;color:#888;">(Pending)</div>';
    $imgHtml     = $imgUrl !== ''
        ? '<img src="' . htmlspecialchars($imgUrl) . '" width="120" height="55" style="width:120px;height:55px;object-fit:contain;" />'
        : '<div style="height:55px;"></div>';

    return '
        <td style="border:1px solid #000;padding:8px 6px;text-align:center;vertical-align:top;">
            <div style="font-weight:bold;font-size:9.5pt;margin-bottom:4px;">' . htmlspecialchars($jabatan) . '</div>
            ' . $imgHtml . '
            <div style="font-weight:bold;font-size:9.5pt;text-decoration:underline;margin-top:4px;">' . $namaTampil . '</div>
            ' . $waktuTampil . '
        </td>
    ';
}

$safeFilename = preg_replace('/[^A-Za-z0-9_\-]/', '_', $kode_trx) . '.doc';
header("Content-Type: application/msword; charset=utf-8");
header("Content-Disposition: attachment; filename=\"$safeFilename\"");
header("Cache-Control: max-age=0");

// =========================================================================
// OUTPUT ENVELOPE MHTML
// =========================================================================
echo "MIME-Version: 1.0\r\n";
echo "Content-Type: multipart/related; boundary=\"$boundary\"\r\n\r\n";

echo "--$boundary\r\n";
echo "Content-Type: text/html; charset=\"utf-8\"\r\n";
echo "Content-Transfer-Encoding: 8bit\r\n\r\n";
?>
<!DOCTYPE html>
<html xmlns:o="urn:schemas-microsoft-com:office:office"
      xmlns:w="urn:schemas-microsoft-com:office:word"
      xmlns="http://www.w3.org/TR/REC-html40">
<head>
<meta charset="utf-8">
<title><?= htmlspecialchars($judulDokumen) ?></title>
<style>
    @page Section1 {
        size: 21cm 29.7cm;
        margin: 1.5cm 1.5cm 1.5cm 1.5cm;
        mso-header-margin: 35.4pt;
        mso-footer-margin: 35.4pt;
    }
    div.Section1 { page: Section1; }
    body {
        font-family: Arial, Helvetica, sans-serif;
        font-size: 10pt;
        color: #000;
    }
    .header-box {
        border-bottom: 3px double #000;
        padding-bottom: 8px;
        margin-bottom: 14px;
        text-align: center;
    }
    .title-main {
        font-size: 13pt;
        font-weight: bold;
        margin: 0;
        text-transform: uppercase;
    }
    .title-sub {
        font-size: 10.5pt;
        font-weight: bold;
        margin: 3px 0 0 0;
    }
    .doc-no {
        font-size: 9.5pt;
        margin-top: 4px;
    }
    table.meta-table {
        width: 100%;
        border-collapse: collapse;
        margin-bottom: 14px;
        font-size: 9.5pt;
    }
    table.meta-table td {
        padding: 4px 6px;
        vertical-align: top;
    }
    table.item-table {
        width: 100%;
        border-collapse: collapse;
        margin-bottom: 14px;
        font-size: 9.5pt;
    }
    table.item-table th {
        border: 1px solid #000;
        background-color: #e9ecef;
        padding: 6px;
        text-align: center;
        font-weight: bold;
    }
    table.item-table td {
        border: 1px solid #000;
        padding: 5px 6px;
    }
    table.sig-table {
        width: 100%;
        border-collapse: collapse;
        margin-top: 12px;
        table-layout: fixed;
    }
</style>
</head>
<body>
<div class="Section1">

    <div class="header-box">
        <p class="title-main"><?= htmlspecialchars($judulDokumen) ?></p>
        <p class="title-sub"><?= htmlspecialchars($subJudulDokumen) ?></p>
        <div class="doc-no">Nomor Dokumen: <strong><?= htmlspecialchars($head['kode_trx']) ?></strong></div>
    </div>

    <p style="margin-bottom:10px;line-height:1.45;">
        Pada hari ini tanggal <strong><?= $tanggalIndo ?></strong><?= $jamTrx !== '' ? ' pukul <strong>' . htmlspecialchars($jamTrx) . ' WIB</strong>' : '' ?>,
        telah dilakukan serah terima <?= $jenisBast === 'transfer' ? '<strong>transfer (mutasi permanen)</strong>' : '<strong>peminjaman</strong>' ?>
        material telekomunikasi dengan rincian sebagai berikut:
    </p>

    <table class="meta-table">
        <tr>
            <td width="24%"><strong>Jenis Transaksi</strong></td>
            <td width="2%">:</td>
            <td width="24%"><?= strtoupper($jenisBast) ?> MATERIAL</td>
            <td width="24%"><strong>Cluster / Site</strong></td>
            <td width="2%">:</td>
            <td width="24%"><?= htmlspecialchars($head['cluster_site'] ?: '-') ?></td>
        </tr>
        <tr>
            <td><strong>Gudang Asal</strong></td>
            <td>:</td>
            <td><?= htmlspecialchars($head['gudang_asal']) ?></td>
            <?php if ($jenisPinjam === 'regional'): ?>
                <td><strong>Gudang Tujuan</strong></td>
                <td>:</td>
                <td><?= htmlspecialchars($head['gudang_tujuan'] ?: '-') ?></td>
            <?php else: ?>
                <td><strong>Vendor Tujuan</strong></td>
                <td>:</td>
                <td><?= htmlspecialchars($head['vendor_tujuan'] ?: '-') ?></td>
            <?php endif; ?>
        </tr>
        <tr>
            <td><strong>Status Dokumen</strong></td>
            <td>:</td>
            <td><?= htmlspecialchars($head['status_approval']) ?></td>
            <?php if ($jenisPinjam === 'vendor'): ?>
                <td><strong>PIC Vendor</strong></td>
                <td>:</td>
                <td><?= htmlspecialchars($head['pic_vendor'] ?: '-') ?></td>
            <?php elseif ($jenisBast === 'peminjaman'): ?>
                <td><strong>Estimasi Kembali</strong></td>
                <td>:</td>
                <td><?= $estKembali ?></td>
            <?php else: ?>
                <td><strong>Sifat Mutasi</strong></td>
                <td>:</td>
                <td>Permanen (Antar Gudang)</td>
            <?php endif; ?>
        </tr>
        <tr>
            <td><strong>Keperluan</strong></td>
            <td>:</td>
            <td colspan="4"><?= htmlspecialchars($head['keperluan'] ?: '-') ?></td>
        </tr>
    </table>

    <table class="item-table">
        <thead>
            <tr>
                <th width="6%">No</th>
                <th width="46%">Nama Material</th>
                <th width="14%">Jumlah</th>
                <th width="12%">Satuan</th>
                <th width="22%">Keterangan</th>
            </tr>
        </thead>
        <tbody>
            <?php $no = 1; $totalQty = 0; foreach ($rows as $it): $qty = (int)$it['jumlah']; $totalQty += $qty; ?>
                <tr>
                    <td style="text-align:center;"><?= $no++ ?></td>
                    <td><?= htmlspecialchars($it['nama_barang']) ?></td>
                    <td style="text-align:center;font-weight:bold;"><?= number_format($qty) ?></td>
                    <td style="text-align:center;"><?= htmlspecialchars($it['satuan']) ?></td>
                    <td><?= htmlspecialchars($it['keterangan_item'] ?: '-') ?></td>
                </tr>
            <?php endforeach; ?>
            <tr>
                <td colspan="2" style="text-align:right;font-weight:bold;background:#f8f9fa;">TOTAL ITEM / KUANTITAS</td>
                <td style="text-align:center;font-weight:bold;background:#f8f9fa;"><?= number_format($totalQty) ?></td>
                <td colspan="2" style="background:#f8f9fa;"></td>
            </tr>
        </tbody>
    </table>

    <p style="margin-top:8px;margin-bottom:10px;line-height:1.45;">
        Demikian Berita Acara Serah Terima (BAST) ini dibuat dengan sebenar-benarnya untuk dipergunakan sebagaimana mestinya.
    </p>

    <?php if ($jenisPinjam === 'regional'): ?>
        <!-- 4 KOLOM TTD UNTUK ANTAR REGIONAL -->
        <table class="sig-table">
            <tr>
                <?= renderTtdCell('1. Diserahkan Oleh (Operator Asal)', $head['ttd1_nama'] ?? '', $imgTtd1, $head['ttd1_at'] ?? null) ?>
                <?= renderTtdCell('2. Diketahui Oleh (RPM Asal)', $head['ttd2_nama'] ?? '', $imgTtd2, $head['ttd2_at'] ?? null) ?>
                <?= renderTtdCell('3. Diterima Oleh (Operator Tujuan)', $head['ttd3_nama'] ?? '', $imgTtd3, $head['ttd3_at'] ?? null) ?>
                <?= renderTtdCell('4. Disahkan Oleh (RPM Tujuan)', $head['ttd4_nama'] ?? '', $imgTtd4, $head['ttd4_at'] ?? null) ?>
            </tr>
        </table>
    <?php else: ?>
        <!-- 3 KOLOM TTD UNTUK ANTAR VENDOR -->
        <table class="sig-table">
            <tr>
                <?= renderTtdCell('1. Diserahkan Oleh (Operator Gudang)', $head['ttd1_nama'] ?? '', $imgTtd1, $head['ttd1_at'] ?? null) ?>
                <?= renderTtdCell('2. Diketahui Oleh (RPM)', $head['ttd2_nama'] ?? '', $imgTtd2, $head['ttd2_at'] ?? null) ?>
                <?= renderTtdCell('3. Disetujui Oleh (PM / PBMI)', $head['ttd3_nama'] ?? '', $imgTtd3, $head['ttd3_at'] ?? null) ?>
            </tr>
        </table>
    <?php endif; ?>

</div>
</body>
</html>
<?php
echo "\r\n";

// =========================================================================
// LAMPIRKAN SETIAP GAMBAR TANDA TANGAN KE DALAM PART MIME MHTML
// =========================================================================
foreach ($mhtmlParts as $part) {
    echo "--$boundary\r\n";
    echo "Content-Location: {$part['location']}\r\n";
    echo "Content-Transfer-Encoding: base64\r\n";
    echo "Content-Type: {$part['mime']}\r\n\r\n";
    echo $part['base64'] . "\r\n";
}

echo "--$boundary--\r\n";
exit;