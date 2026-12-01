<?php
if (!isset($pdo)) {
    require_once 'koneksi.php';
}

if (!function_exists('bastHasColumn')) {
    function bastHasColumn(PDO $pdo, string $table, string $column): bool {
        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM `$table` LIKE '$column'");
            return $stmt && $stmt->fetch(PDO::FETCH_ASSOC) !== false;
        } catch (Exception $e) {
            return false;
        }
    }
}

if (!function_exists('bastGetPk')) {
    function bastGetPk(PDO $pdo, string $table, array $fallbacks = ['id']): ?string {
        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM `$table`");
            if (!$stmt) return $fallbacks[0] ?? null;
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
            return $fields[0] ?? null;
        } catch (Exception $e) {
            return $fallbacks[0] ?? null;
        }
    }
}

$bast_role   = strtolower(trim($_SESSION['role'] ?? 'viewer'));
$bast_gudang = $_SESSION['id_gudang'] ?? 'PUSAT';
$bast_nama   = $_SESSION['nama_lengkap'] ?? 'Admin Gudang';

$bast_isAdmin    = in_array($bast_role, ['admin', 'superadmin', 'administrator'], true);
$bast_isOperator = in_array($bast_role, ['operator', 'admin_gudang', 'gudang', 'op'], true);
$bast_isRpm      = in_array($bast_role, ['rpm', 'regional_project_manager'], true);
$bast_isPm       = in_array($bast_role, ['pm', 'pbmi', 'project_manager'], true);

$bast_akses = [];
foreach (explode(',', $bast_gudang) as $g) {
    $clean = strtoupper(trim($g));
    if ($clean !== '') $bast_akses[] = $clean;
}
if (empty($bast_akses)) $bast_akses = ['PUSAT'];

$bastHasAccess = function (string $target) use ($bast_isAdmin, $bast_akses): bool {
    if ($bast_isAdmin) return true;
    if (in_array('ALL', $bast_akses, true) || in_array('SEMUA', $bast_akses, true)) return true;
    return in_array(strtoupper(trim($target)), $bast_akses, true);
};

// Ambil daftar gudang & username pengelola dari tabel users
$bast_daftarGudang  = ['PUSAT'];
$bast_gudangUserMap = [];
try {
    $uTbl = null;
    foreach (['users', 'user'] as $cand) {
        $st = $pdo->query("SHOW TABLES LIKE '$cand'");
        if ($st && $st->fetchColumn()) { $uTbl = $cand; break; }
    }
    if ($uTbl !== null) {
        $cGdg  = bastHasColumn($pdo, $uTbl, 'id_gudang') ? 'id_gudang' : (bastHasColumn($pdo, $uTbl, 'gudang') ? 'gudang' : null);
        $cUser = bastHasColumn($pdo, $uTbl, 'username') ? 'username' : (bastHasColumn($pdo, $uTbl, 'nama_lengkap') ? 'nama_lengkap' : null);
        if ($cGdg !== null) {
            $sqlU = "SELECT " . ($cUser ? "`$cUser` AS uname, " : "'' AS uname, ") . "`$cGdg` AS gdg FROM `$uTbl` WHERE `$cGdg` IS NOT NULL AND TRIM(`$cGdg`) != ''";
            $rowsU = $pdo->query($sqlU)->fetchAll(PDO::FETCH_ASSOC);
            $gdgUsers = [];
            foreach ($rowsU as $ru) {
                $uname = trim((string)($ru['uname'] ?? ''));
                foreach (explode(',', (string)$ru['gdg']) as $p) {
                    $cg = strtoupper(trim($p));
                    if ($cg !== '' && $cg !== 'ALL' && $cg !== 'SEMUA') {
                        $gdgUsers[] = $cg;
                        if ($uname !== '') {
                            $bast_gudangUserMap[$cg][] = $uname;
                            $bast_gudangUserMap[$cg] = array_values(array_unique($bast_gudangUserMap[$cg]));
                        }
                    }
                }
            }
            if (!empty($gdgUsers)) {
                $cleanAkses = array_filter($bast_akses, fn($x) => $x !== 'ALL' && $x !== 'SEMUA');
                $bast_daftarGudang = array_values(array_unique(array_merge($cleanAkses, $gdgUsers)));
            }
        }
    }
    $dbG = $pdo->query("SELECT DISTINCT UPPER(TRIM(id_gudang)) FROM stok_gudang WHERE id_gudang IS NOT NULL AND TRIM(id_gudang) != ''")->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($dbG)) {
        $bast_daftarGudang = array_values(array_unique(array_merge($bast_daftarGudang, $dbG)));
    }
    sort($bast_daftarGudang);
} catch (Exception $e) {}

$bast_matPk     = bastGetPk($pdo, 'material', ['id', 'id_barang', 'id_material']) ?? 'id';
$bast_pmPk      = bastGetPk($pdo, 'peminjaman_material', ['id', 'id_peminjaman', 'id_bast']);
$bast_materials = $pdo->query("SELECT `$bast_matPk` AS id, nama_barang, satuan FROM material ORDER BY nama_barang ASC")->fetchAll(PDO::FETCH_ASSOC);

// Ambil data BAST terbaru & kelompokkan per kode_trx
$bast_docs = [];
$bast_needMySign = 0;
try {
    $orderParts = [];
    if (bastHasColumn($pdo, 'peminjaman_material', 'created_at')) $orderParts[] = 'pm.created_at DESC';
    if ($bast_pmPk) $orderParts[] = "pm.`$bast_pmPk` ASC";
    $orderSql = !empty($orderParts) ? 'ORDER BY ' . implode(', ', $orderParts) : '';

    $stBast = $pdo->query("
        SELECT pm.*, mat.nama_barang, mat.satuan
        FROM peminjaman_material pm
        JOIN material mat ON pm.id_barang = mat.`$bast_matPk`
        $orderSql
    ");
    $allBastRows = $stBast ? $stBast->fetchAll(PDO::FETCH_ASSOC) : [];

    foreach ($allBastRows as $r) {
        $gA = strtoupper(trim($r['gudang_asal'] ?? ''));
        $gT = strtoupper(trim($r['gudang_tujuan'] ?? ''));
        if (!$bast_isAdmin && !$bast_isPm && !$bastHasAccess($gA) && !$bastHasAccess($gT)) {
            continue;
        }
        $k = $r['kode_trx'];
        if (!isset($bast_docs[$k])) {
            $bast_docs[$k] = $r;
            $bast_docs[$k]['items'] = [];
        }
        $bast_docs[$k]['items'][] = $r;
    }

    foreach ($bast_docs as $d) {
        $st = $d['status_approval'];
        $jp = $d['jenis_pinjam'];
        $gA = strtoupper(trim($d['gudang_asal'] ?? ''));
        $gT = strtoupper(trim($d['gudang_tujuan'] ?? ''));
        if ($jp === 'regional') {
            if ($st === 'Menunggu RPM Asal' && ($bast_isAdmin || $bast_isRpm) && $bastHasAccess($gA)) $bast_needMySign++;
            if ($st === 'Menunggu Operator Tujuan' && ($bast_isAdmin || $bast_isOperator) && $bastHasAccess($gT)) $bast_needMySign++;
            if ($st === 'Menunggu RPM Tujuan' && ($bast_isAdmin || $bast_isRpm) && $bastHasAccess($gT)) $bast_needMySign++;
        } else {
            if ($st === 'Menunggu RPM' && ($bast_isAdmin || $bast_isRpm) && $bastHasAccess($gA)) $bast_needMySign++;
            if ($st === 'Menunggu PM / PBMI' && ($bast_isAdmin || $bast_isPm)) $bast_needMySign++;
        }
    }
} catch (Exception $e) {}

$bast_recentDocs = array_slice($bast_docs, 0, 8, true);
$bast_flash = $_SESSION['bast_flash'] ?? null;
unset($_SESSION['bast_flash']);
?>

<style>
    .bast-sig-canvas {
        border: 2px dashed #94a3b8;
        border-radius: 6px;
        background: #ffffff;
        cursor: crosshair;
        touch-action: none;
        width: 100%;
        height: 150px;
    }
    .bast-sig-preview {
        border: 2px dashed #94a3b8;
        border-radius: 6px;
        background: #ffffff;
        min-height: 120px;
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 8px;
    }
    .bast-sig-preview img {
        max-height: 130px;
        max-width: 100%;
        object-fit: contain;
    }
</style>

<div id="bast-dashboard-section" class="mt-4">
    <?php if (!empty($bast_flash)): ?>
        <div class="alert alert-<?= htmlspecialchars($bast_flash['type']) ?> alert-dismissible fade show shadow-sm">
            <?= $bast_flash['msg'] ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="card shadow-sm border-0">
        <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h5 class="fw-bold mb-0">
                    <i class="bi bi-file-earmark-check text-primary me-2"></i>BAST Material (Peminjaman & Transfer)
                    <?php if ($bast_needMySign > 0): ?>
                        <span class="badge bg-danger ms-1"><?= $bast_needMySign ?> Menunggu TTD Anda</span>
                    <?php endif; ?>
                </h5>
                <small class="text-muted">Input BAST baru, tanda tangan approval, dan export Word langsung dari Dashboard</small>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <?php if ($bast_isAdmin || $bast_isOperator): ?>
                    <button type="button" class="btn btn-primary btn-sm fw-semibold" data-bs-toggle="modal" data-bs-target="#modalDashBuatBast">
                        <i class="bi bi-plus-circle me-1"></i>Input BAST Baru
                    </button>
                <?php endif; ?>
                <a href="peminjaman_material.php" class="btn btn-outline-dark btn-sm fw-semibold">
                    <i class="bi bi-list-ul me-1"></i>Lihat Semua BAST (<?= count($bast_docs) ?>)
                </a>
            </div>
        </div>

        <div class="card-body table-responsive p-0">
            <table class="table table-hover table-bordered align-middle mb-0">
                <thead class="table-light text-center">
                    <tr>
                        <th width="18%">Kode & Jenis BAST</th>
                        <th width="18%">Rute (Asal → Tujuan)</th>
                        <th width="24%">Material</th>
                        <th width="22%">Status & Progres TTD</th>
                        <th width="18%">Aksi Cepat</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($bast_recentDocs)): ?>
                        <tr>
                            <td colspan="5" class="text-center text-muted py-4">Belum ada transaksi BAST material.</td>
                        </tr>
                    <?php else: foreach ($bast_recentDocs as $doc):
                        $st    = $doc['status_approval'];
                        $jBast = $doc['jenis_bast'] ?? 'peminjaman';
                        $jPinj = $doc['jenis_pinjam'] ?? 'regional';
                        $gA    = strtoupper(trim($doc['gudang_asal'] ?? ''));
                        $gT    = strtoupper(trim($doc['gudang_tujuan'] ?? ''));

                        $canRpmAsal   = ($bast_isAdmin || $bast_isRpm) && $bastHasAccess($gA);
                        $canOpTujuan  = ($bast_isAdmin || $bast_isOperator) && $bastHasAccess($gT);
                        $canRpmTujuan = ($bast_isAdmin || $bast_isRpm) && $bastHasAccess($gT);
                        $canPmVendor  = ($bast_isAdmin || $bast_isPm);
                    ?>
                        <tr>
                            <td class="ps-3">
                                <div class="fw-bold text-primary"><?= htmlspecialchars($doc['kode_trx']) ?></div>
                                <span class="badge <?= $jBast === 'transfer' ? 'bg-info text-dark' : 'bg-primary' ?>">
                                    <?= strtoupper($jBast) ?>
                                </span>
                                <span class="badge bg-light text-dark border"><?= strtoupper($jPinj) ?></span>
                                <div class="small text-muted mt-1"><?= date('d/m/Y', strtotime($doc['tanggal'])) ?> <?= htmlspecialchars($doc['jam_trx'] ?? '') ?></div>
                            </td>
                            <td class="text-center">
                                <span class="badge bg-secondary"><?= htmlspecialchars($gA) ?></span>
                                <i class="bi bi-arrow-right mx-1"></i>
                                <?php if ($jPinj === 'regional'): ?>
                                    <span class="badge bg-info text-dark"><?= htmlspecialchars($gT) ?></span>
                                <?php else: ?>
                                    <span class="badge bg-warning text-dark"><?= htmlspecialchars($doc['vendor_tujuan'] ?? '-') ?></span>
                                <?php endif; ?>
                                <?php if (!empty($doc['cluster_site'])): ?>
                                    <div class="small text-muted mt-1"><?= htmlspecialchars($doc['cluster_site']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <ul class="mb-0 ps-3 small">
                                    <?php foreach ($doc['items'] as $it): ?>
                                        <li><?= htmlspecialchars($it['nama_barang']) ?>: <strong><?= number_format((int)$it['jumlah']) ?> <?= htmlspecialchars($it['satuan']) ?></strong></li>
                                    <?php endforeach; ?>
                                </ul>
                            </td>
                            <td class="small">
                                <div><i class="bi bi-check-circle-fill text-success me-1"></i>1. Op. Asal: <strong><?= htmlspecialchars($doc['ttd1_nama']) ?></strong></div>
                                <div>
                                    <?php if (!empty($doc['ttd2_nama'])): ?>
                                        <i class="bi bi-check-circle-fill text-success me-1"></i>2. RPM<?= $jPinj === 'regional' ? ' Asal' : '' ?>: <strong><?= htmlspecialchars($doc['ttd2_nama']) ?></strong>
                                    <?php else: ?>
                                        <i class="bi bi-clock text-muted me-1"></i>2. RPM<?= $jPinj === 'regional' ? ' Asal' : '' ?>: <span class="text-muted">Pending</span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($jPinj === 'regional'): ?>
                                    <div>
                                        <?php if (!empty($doc['ttd3_nama'])): ?>
                                            <i class="bi bi-check-circle-fill text-success me-1"></i>3. Op. Tujuan: <strong><?= htmlspecialchars($doc['ttd3_nama']) ?></strong>
                                        <?php else: ?>
                                            <i class="bi bi-clock text-muted me-1"></i>3. Op. Tujuan: <span class="text-muted">Pending</span>
                                        <?php endif; ?>
                                    </div>
                                    <div>
                                        <?php if (!empty($doc['ttd4_nama'])): ?>
                                            <i class="bi bi-check-circle-fill text-success me-1"></i>4. RPM Tujuan: <strong><?= htmlspecialchars($doc['ttd4_nama']) ?></strong>
                                        <?php else: ?>
                                            <i class="bi bi-clock text-muted me-1"></i>4. RPM Tujuan: <span class="text-muted">Pending</span>
                                        <?php endif; ?>
                                    </div>
                                <?php else: ?>
                                    <div>
                                        <?php if (!empty($doc['ttd3_nama'])): ?>
                                            <i class="bi bi-check-circle-fill text-success me-1"></i>3. PM / PBMI: <strong><?= htmlspecialchars($doc['ttd3_nama']) ?></strong>
                                        <?php else: ?>
                                            <i class="bi bi-clock text-muted me-1"></i>3. PM / PBMI: <span class="text-muted">Pending</span>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="text-center pe-3">
                                <?php if ($jPinj === 'regional'): ?>
                                    <?php if ($st === 'Menunggu RPM Asal' && $canRpmAsal): ?>
                                        <button type="button" class="btn btn-warning btn-sm w-100 mb-1 fw-semibold"
                                            onclick="dashOpenApproveBast('<?= htmlspecialchars($doc['kode_trx']) ?>', 2, 'TTD RPM Gudang Asal (<?= htmlspecialchars($gA) ?>)')">
                                            <i class="bi bi-pen me-1"></i>TTD RPM Asal
                                        </button>
                                    <?php elseif ($st === 'Menunggu Operator Tujuan' && $canOpTujuan): ?>
                                        <button type="button" class="btn btn-info btn-sm w-100 mb-1 fw-semibold"
                                            onclick="dashOpenApproveBast('<?= htmlspecialchars($doc['kode_trx']) ?>', 3, 'TTD Operator Gudang Tujuan (<?= htmlspecialchars($gT) ?>)')">
                                            <i class="bi bi-pen me-1"></i>TTD Op. Tujuan
                                        </button>
                                    <?php elseif ($st === 'Menunggu RPM Tujuan' && $canRpmTujuan): ?>
                                        <button type="button" class="btn btn-success btn-sm w-100 mb-1 fw-semibold"
                                            onclick="dashOpenApproveBast('<?= htmlspecialchars($doc['kode_trx']) ?>', 4, 'TTD RPM Gudang Tujuan (<?= htmlspecialchars($gT) ?>) — Masuk Stok')">
                                            <i class="bi bi-check2-all me-1"></i>TTD RPM Tujuan
                                        </button>
                                    <?php elseif ($st === 'Approved'): ?>
                                        <span class="badge bg-success w-100 py-2 mb-1"><i class="bi bi-check-circle me-1"></i>Approved</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary w-100 py-2 mb-1"><?= htmlspecialchars($st) ?></span>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <?php if ($st === 'Menunggu RPM' && $canRpmAsal): ?>
                                        <button type="button" class="btn btn-warning btn-sm w-100 mb-1 fw-semibold"
                                            onclick="dashOpenApproveBast('<?= htmlspecialchars($doc['kode_trx']) ?>', 2, 'TTD RPM (BAST Vendor)')">
                                            <i class="bi bi-pen me-1"></i>TTD RPM
                                        </button>
                                    <?php elseif ($st === 'Menunggu PM / PBMI' && $canPmVendor): ?>
                                        <button type="button" class="btn btn-success btn-sm w-100 mb-1 fw-semibold"
                                            onclick="dashOpenApproveBast('<?= htmlspecialchars($doc['kode_trx']) ?>', 3, 'TTD PM / PBMI — Keluarkan Barang')">
                                            <i class="bi bi-check2-all me-1"></i>TTD PM / PBMI
                                        </button>
                                    <?php elseif ($st === 'Approved'): ?>
                                        <span class="badge bg-success w-100 py-2 mb-1"><i class="bi bi-check-circle me-1"></i>Approved</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary w-100 py-2 mb-1"><?= htmlspecialchars($st) ?></span>
                                    <?php endif; ?>
                                <?php endif; ?>

                                <a href="export_peminjaman_material.php?kode_trx=<?= urlencode($doc['kode_trx']) ?>" class="btn btn-outline-primary btn-sm w-100">
                                    <i class="bi bi-file-earmark-word me-1"></i>Export Word
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- MODAL INPUT BAST LANGSUNG DARI DASHBOARD -->
<div class="modal fade" id="modalDashBuatBast" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <form method="POST" action="peminjaman_material.php" class="modal-content" onsubmit="return dashSubmitBuatBast()">
            <input type="hidden" name="aksi" value="buat_peminjaman">
            <input type="hidden" name="redirect_to" value="index.php">
            <input type="hidden" name="ttd1_image" id="dash_ttd1_image">

            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-file-earmark-plus me-2"></i>Input BAST Material (Dashboard)</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body">
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Jenis Transaksi BAST</label>
                        <select name="jenis_bast" id="dash_jenis_bast" class="form-select border-primary fw-semibold" onchange="dashToggleJenisBast()">
                            <option value="peminjaman">Peminjaman Material (Sementara)</option>
                            <option value="transfer">Transfer Material (Mutasi Permanen)</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Tujuan BAST (Regional / Vendor)</label>
                        <select name="jenis_pinjam" id="dash_jenis_pinjam" class="form-select border-success fw-semibold" onchange="dashToggleJenisPinjam()">
                            <option value="regional">Antar Regional (Antar Gudang)</option>
                            <option value="vendor">Antar Vendor (PBMI ke Vendor)</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Gudang Asal</label>
                        <select name="gudang_asal" id="dash_gudang_asal" class="form-select" required onchange="dashSyncGudangTujuan()">
                            <?php foreach ($bast_daftarGudang as $g): ?>
                                <?php if ($bastHasAccess($g)):
                                    $uLbl = !empty($bast_gudangUserMap[$g]) ? ' (User: ' . implode(', ', $bast_gudangUserMap[$g]) . ')' : '';
                                ?>
                                    <option value="<?= htmlspecialchars($g) ?>"><?= htmlspecialchars($g . $uLbl) ?></option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6" id="dash_box_gudang_tujuan">
                        <label class="form-label fw-bold">Gudang Tujuan</label>
                        <select name="gudang_tujuan" id="dash_gudang_tujuan" class="form-select">
                            <option value="">-- Pilih Gudang Tujuan --</option>
                            <?php foreach ($bast_daftarGudang as $g):
                                $uLbl = !empty($bast_gudangUserMap[$g]) ? ' (User: ' . implode(', ', $bast_gudangUserMap[$g]) . ')' : '';
                            ?>
                                <option value="<?= htmlspecialchars($g) ?>"><?= htmlspecialchars($g . $uLbl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6 d-none" id="dash_box_vendor_tujuan">
                        <label class="form-label fw-bold">Nama Vendor Tujuan</label>
                        <input type="text" name="vendor_tujuan" class="form-control" placeholder="Nama PT / Mitra Vendor">
                    </div>
                    <div class="col-md-6 d-none" id="dash_box_pic_vendor">
                        <label class="form-label fw-bold">PIC Vendor</label>
                        <input type="text" name="pic_vendor" class="form-control" placeholder="Nama PIC / No. HP">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label fw-bold">Tanggal</label>
                        <input type="date" name="tanggal" class="form-control" value="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label fw-bold">Jam</label>
                        <input type="time" name="jam_trx" class="form-control" value="<?= date('H:i') ?>" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Cluster / Site</label>
                        <input type="text" name="cluster_site" class="form-control" placeholder="Nama Cluster / Site">
                    </div>
                    <div class="col-md-6" id="dash_box_estimasi">
                        <label class="form-label fw-bold">Estimasi Tanggal Kembali</label>
                        <input type="date" name="estimasi_kembali" class="form-control">
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-bold">Keperluan / Keterangan</label>
                        <input type="text" name="keperluan" class="form-control" placeholder="Keperluan peminjaman / transfer material">
                    </div>
                </div>

                <div class="d-flex justify-content-between align-items-center mb-2">
                    <label class="fw-bold mb-0">Daftar Material</label>
                    <button type="button" class="btn btn-sm btn-outline-success" onclick="dashTambahBarisBast()">
                        <i class="bi bi-plus-lg me-1"></i>Tambah Baris
                    </button>
                </div>
                <table class="table table-bordered table-sm" id="dashTabelItemBast">
                    <thead class="table-light text-center">
                        <tr>
                            <th width="48%">Nama Material</th>
                            <th width="18%">Jumlah</th>
                            <th width="26%">Keterangan</th>
                            <th width="8%">Hapus</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>
                                <select name="id_barang[]" class="form-select form-select-sm" required>
                                    <option value="">-- Pilih Material --</option>
                                    <?php foreach ($bast_materials as $m): ?>
                                        <option value="<?= $m['id'] ?>"><?= htmlspecialchars($m['nama_barang']) ?> (<?= htmlspecialchars($m['satuan']) ?>)</option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td><input type="number" name="jumlah[]" class="form-control form-control-sm text-center" min="1" required></td>
                            <td><input type="text" name="keterangan_item[]" class="form-control form-control-sm" placeholder="Opsional"></td>
                            <td class="text-center"><button type="button" class="btn btn-sm btn-outline-danger" onclick="dashHapusBarisBast(this)"><i class="bi bi-trash"></i></button></td>
                        </tr>
                    </tbody>
                </table>

                <div class="border rounded p-3 bg-light mt-3">
                    <div class="row g-2 align-items-end mb-2">
                        <div class="col-md-6">
                            <label class="form-label fw-bold mb-1">Nama Operator Gudang Asal (TTD 1)</label>
                            <input type="text" name="ttd1_nama" class="form-control form-control-sm" value="<?= htmlspecialchars($bast_nama) ?>" required>
                        </div>
                        <div class="col-md-6 text-md-end">
                            <div class="btn-group btn-group-sm">
                                <button type="button" id="dashBtnDrawCreate" class="btn btn-primary active" onclick="dashSigCreate.setMode('draw')">
                                    <i class="bi bi-pen me-1"></i>Gores TTD
                                </button>
                                <button type="button" id="dashBtnUploadCreate" class="btn btn-outline-primary" onclick="dashSigCreate.setMode('upload')">
                                    <i class="bi bi-upload me-1"></i>Upload Gambar
                                </button>
                            </div>
                        </div>
                    </div>

                    <div id="dashBoxDrawCreate">
                        <canvas id="dashCanvasCreate" class="bast-sig-canvas"></canvas>
                        <div class="text-end mt-1">
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="dashSigCreate.clear()">
                                <i class="bi bi-eraser me-1"></i>Bersihkan
                            </button>
                        </div>
                    </div>

                    <div id="dashBoxUploadCreate" class="d-none">
                        <input type="file" id="dashFileCreate" class="form-control form-control-sm mb-2" accept="image/png, image/jpeg, image/webp" onchange="dashSigCreate.handleFile(this)">
                        <div class="bast-sig-preview">
                            <span id="dashPlaceholderCreate" class="text-muted small"><i class="bi bi-image me-1"></i>Belum ada gambar TTD dipilih</span>
                            <img id="dashPreviewCreate" src="" alt="Preview TTD" class="d-none">
                        </div>
                        <div class="text-end mt-1">
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="dashSigCreate.clear()">
                                <i class="bi bi-trash me-1"></i>Hapus Gambar
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary fw-bold"><i class="bi bi-save me-1"></i>Simpan BAST & TTD</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL TTD APPROVAL LANGSUNG DARI DASHBOARD -->
<div class="modal fade" id="modalDashApproveBast" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" action="peminjaman_material.php" class="modal-content" onsubmit="return dashSubmitApproveBast()">
            <input type="hidden" name="aksi" value="approve_ttd">
            <input type="hidden" name="redirect_to" value="index.php">
            <input type="hidden" name="kode_trx" id="dash_app_kode_trx">
            <input type="hidden" name="step" id="dash_app_step">
            <input type="hidden" name="ttd_image" id="dash_app_ttd_image">

            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title fw-bold" id="dash_app_title">Pengesahan BAST</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold">Nama Penandatangan</label>
                    <input type="text" name="ttd_nama" class="form-control" value="<?= htmlspecialchars($bast_nama) ?>" required>
                </div>

                <div class="d-flex justify-content-between align-items-center mb-2">
                    <label class="form-label fw-bold mb-0">Tanda Tangan Digital</label>
                    <div class="btn-group btn-group-sm">
                        <button type="button" id="dashBtnDrawApprove" class="btn btn-dark active" onclick="dashSigApprove.setMode('draw')">
                            <i class="bi bi-pen me-1"></i>Gores TTD
                        </button>
                        <button type="button" id="dashBtnUploadApprove" class="btn btn-outline-dark" onclick="dashSigApprove.setMode('upload')">
                            <i class="bi bi-upload me-1"></i>Upload Gambar
                        </button>
                    </div>
                </div>

                <div id="dashBoxDrawApprove">
                    <canvas id="dashCanvasApprove" class="bast-sig-canvas"></canvas>
                    <div class="text-end mt-1">
                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="dashSigApprove.clear()">
                            <i class="bi bi-eraser me-1"></i>Hapus TTD
                        </button>
                    </div>
                </div>

                <div id="dashBoxUploadApprove" class="d-none">
                    <input type="file" id="dashFileApprove" class="form-control form-control-sm mb-2" accept="image/png, image/jpeg, image/webp" onchange="dashSigApprove.handleFile(this)">
                    <div class="bast-sig-preview">
                        <span id="dashPlaceholderApprove" class="text-muted small"><i class="bi bi-image me-1"></i>Belum ada gambar TTD dipilih</span>
                        <img id="dashPreviewApprove" src="" alt="Preview TTD" class="d-none">
                    </div>
                    <div class="text-end mt-1">
                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="dashSigApprove.clear()">
                            <i class="bi bi-trash me-1"></i>Hapus Gambar
                        </button>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-success fw-bold"><i class="bi bi-check-circle me-1"></i>Simpan TTD & Proses</button>
            </div>
        </form>
    </div>
</div>

<script>
function dashToggleJenisBast() {
    const jb = document.getElementById('dash_jenis_bast').value;
    document.getElementById('dash_box_estimasi').classList.toggle('d-none', jb !== 'peminjaman');
}
function dashToggleJenisPinjam() {
    const jp = document.getElementById('dash_jenis_pinjam').value;
    document.getElementById('dash_box_gudang_tujuan').classList.toggle('d-none', jp !== 'regional');
    document.getElementById('dash_box_vendor_tujuan').classList.toggle('d-none', jp !== 'vendor');
    document.getElementById('dash_box_pic_vendor').classList.toggle('d-none', jp !== 'vendor');
}
function dashSyncGudangTujuan() {
    const asal = document.getElementById('dash_gudang_asal');
    const tuj  = document.getElementById('dash_gudang_tujuan');
    if (!asal || !tuj) return;
    Array.from(tuj.options).forEach(opt => {
        if (opt.value !== '' && opt.value === asal.value) {
            opt.disabled = true;
            if (tuj.value === asal.value) tuj.value = '';
        } else {
            opt.disabled = false;
        }
    });
}
function dashTambahBarisBast() {
    const tbody = document.querySelector('#dashTabelItemBast tbody');
    const clone = tbody.querySelector('tr').cloneNode(true);
    clone.querySelector('select').value = '';
    clone.querySelector('input[type="number"]').value = '';
    clone.querySelector('input[type="text"]').value = '';
    tbody.appendChild(clone);
}
function dashHapusBarisBast(btn) {
    const tbody = document.querySelector('#dashTabelItemBast tbody');
    if (tbody.querySelectorAll('tr').length > 1) btn.closest('tr').remove();
}

function dashInitSig(cfg) {
    const canvas      = document.getElementById(cfg.canvasId);
    const ctx         = canvas.getContext('2d');
    const boxDraw     = document.getElementById(cfg.boxDrawId);
    const boxUpload   = document.getElementById(cfg.boxUploadId);
    const btnDraw     = document.getElementById(cfg.btnDrawId);
    const btnUpload   = document.getElementById(cfg.btnUploadId);
    const fileInput   = document.getElementById(cfg.fileInputId);
    const previewImg  = document.getElementById(cfg.previewImgId);
    const placeholder = document.getElementById(cfg.placeholderId);

    let mode = 'draw', drawing = false, hasStroke = false, uploadedDataUrl = '';

    function resize() {
        const rect = canvas.getBoundingClientRect();
        if (rect.width > 0) {
            canvas.width = rect.width;
            canvas.height = 150;
            ctx.lineWidth = 2.2;
            ctx.lineCap = 'round';
            ctx.strokeStyle = '#000000';
        }
    }
    function getPos(e) {
        const rect = canvas.getBoundingClientRect();
        const cx = e.touches ? e.touches[0].clientX : e.clientX;
        const cy = e.touches ? e.touches[0].clientY : e.clientY;
        return { x: cx - rect.left, y: cy - rect.top };
    }
    canvas.addEventListener('mousedown', e => { drawing = true; hasStroke = true; const p = getPos(e); ctx.beginPath(); ctx.moveTo(p.x, p.y); });
    canvas.addEventListener('mousemove', e => { if (!drawing) return; const p = getPos(e); ctx.lineTo(p.x, p.y); ctx.stroke(); });
    window.addEventListener('mouseup', () => { drawing = false; });
    canvas.addEventListener('touchstart', e => { e.preventDefault(); drawing = true; hasStroke = true; const p = getPos(e); ctx.beginPath(); ctx.moveTo(p.x, p.y); }, { passive: false });
    canvas.addEventListener('touchmove', e => { e.preventDefault(); if (!drawing) return; const p = getPos(e); ctx.lineTo(p.x, p.y); ctx.stroke(); }, { passive: false });
    canvas.addEventListener('touchend', () => { drawing = false; });

    function setMode(m) {
        mode = m;
        if (mode === 'draw') {
            boxDraw.classList.remove('d-none');
            boxUpload.classList.add('d-none');
            btnDraw.classList.add('active', cfg.activeClass);
            btnDraw.classList.remove(cfg.outlineClass);
            btnUpload.classList.remove('active', cfg.activeClass);
            btnUpload.classList.add(cfg.outlineClass);
            setTimeout(resize, 30);
        } else {
            boxDraw.classList.add('d-none');
            boxUpload.classList.remove('d-none');
            btnUpload.classList.add('active', cfg.activeClass);
            btnUpload.classList.remove(cfg.outlineClass);
            btnDraw.classList.remove('active', cfg.activeClass);
            btnDraw.classList.add(cfg.outlineClass);
        }
    }
    function handleFile(input) {
        const file = input.files && input.files[0];
        if (!file) return;
        const reader = new FileReader();
        reader.onload = function(evt) {
            const img = new Image();
            img.onload = function() {
                const maxW = 500, maxH = 220;
                let w = img.width, h = img.height;
                if (w > maxW || h > maxH) {
                    const r = Math.min(maxW / w, maxH / h);
                    w = Math.round(w * r);
                    h = Math.round(h * r);
                }
                const c = document.createElement('canvas');
                c.width = w; c.height = h;
                c.getContext('2d').drawImage(img, 0, 0, w, h);
                uploadedDataUrl = c.toDataURL('image/png');
                previewImg.src = uploadedDataUrl;
                previewImg.classList.remove('d-none');
                placeholder.classList.add('d-none');
            };
            img.src = evt.target.result;
        };
        reader.readAsDataURL(file);
    }
    function clear() {
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        hasStroke = false;
        uploadedDataUrl = '';
        if (fileInput) fileInput.value = '';
        if (previewImg) { previewImg.src = ''; previewImg.classList.add('d-none'); }
        if (placeholder) placeholder.classList.remove('d-none');
    }
    function isEmpty() { return mode === 'draw' ? !hasStroke : uploadedDataUrl === ''; }
    function getDataURL() { return mode === 'draw' ? canvas.toDataURL('image/png') : uploadedDataUrl; }
    return { resize, setMode, handleFile, clear, isEmpty, getDataURL };
}

const dashSigCreate = dashInitSig({
    canvasId: 'dashCanvasCreate', boxDrawId: 'dashBoxDrawCreate', boxUploadId: 'dashBoxUploadCreate',
    btnDrawId: 'dashBtnDrawCreate', btnUploadId: 'dashBtnUploadCreate', fileInputId: 'dashFileCreate',
    previewImgId: 'dashPreviewCreate', placeholderId: 'dashPlaceholderCreate',
    activeClass: 'btn-primary', outlineClass: 'btn-outline-primary'
});
const dashSigApprove = dashInitSig({
    canvasId: 'dashCanvasApprove', boxDrawId: 'dashBoxDrawApprove', boxUploadId: 'dashBoxUploadApprove',
    btnDrawId: 'dashBtnDrawApprove', btnUploadId: 'dashBtnUploadApprove', fileInputId: 'dashFileApprove',
    previewImgId: 'dashPreviewApprove', placeholderId: 'dashPlaceholderApprove',
    activeClass: 'btn-dark', outlineClass: 'btn-outline-dark'
});

const dashModalBuatEl = document.getElementById('modalDashBuatBast');
if (dashModalBuatEl) {
    dashModalBuatEl.addEventListener('shown.bs.modal', () => {
        dashSigCreate.resize();
        dashSyncGudangTujuan();
    });
}
document.getElementById('modalDashApproveBast').addEventListener('shown.bs.modal', () => dashSigApprove.resize());

function dashSubmitBuatBast() {
    if (dashSigCreate.isEmpty()) {
        alert('Silakan bubuhkan tanda tangan atau upload gambar tanda tangan terlebih dahulu.');
        return false;
    }
    document.getElementById('dash_ttd1_image').value = dashSigCreate.getDataURL();
    return true;
}
function dashOpenApproveBast(kode, step, title) {
    document.getElementById('dash_app_kode_trx').value = kode;
    document.getElementById('dash_app_step').value = step;
    document.getElementById('dash_app_title').innerText = title;
    dashSigApprove.clear();
    dashSigApprove.setMode('draw');
    new bootstrap.Modal(document.getElementById('modalDashApproveBast')).show();
}
function dashSubmitApproveBast() {
    if (dashSigApprove.isEmpty()) {
        alert('Silakan bubuhkan tanda tangan digital atau upload gambar terlebih dahulu.');
        return false;
    }
    document.getElementById('dash_app_ttd_image').value = dashSigApprove.getDataURL();
    return true;
}
</script>