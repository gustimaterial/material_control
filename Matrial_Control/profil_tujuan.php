<?php
require 'koneksi.php';

// Ambil daftar profil dari master profil_pemakai
$stmtTujuan = $pdo->query("SELECT id, nama, kategori, status FROM profil_pemakai ORDER BY status ASC, nama ASC");
$listTujuan = $stmtTujuan->fetchAll(PDO::FETCH_ASSOC);

$selected_id = isset($_GET['id_profil']) ? (int)$_GET['id_profil'] : 0;
$histori_keluar = []; 
$rekap_barang = []; 
$profil_aktif = null;

if ($selected_id > 0) {
    // Ambil detail profil yang dipilih
    $stmtProfil = $pdo->prepare("SELECT * FROM profil_pemakai WHERE id = ?");
    $stmtProfil->execute([$selected_id]);
    $profil_aktif = $stmtProfil->fetch(PDO::FETCH_ASSOC);

    // Rekap total barang keluar berdasarkan id_profil, JOIN ke tabel `material`
    $stmtRekap = $pdo->prepare("
        SELECT mat.nama_barang, SUM(k.jumlah) as total_jumlah, mat.satuan 
        FROM barang_keluar k 
        JOIN material mat ON k.id_barang = mat.id 
        WHERE k.id_profil = ? 
        GROUP BY mat.id 
        ORDER BY mat.nama_barang ASC
    ");
    $stmtRekap->execute([$selected_id]); 
    $rekap_barang = $stmtRekap->fetchAll(PDO::FETCH_ASSOC);

    // Rincian histori barang keluar berdasarkan id_profil, JOIN ke tabel `material`
    $stmtHistori = $pdo->prepare("
        SELECT k.tanggal, mat.nama_barang, k.jumlah, mat.satuan, k.catatan 
        FROM barang_keluar k 
        JOIN material mat ON k.id_barang = mat.id 
        WHERE k.id_profil = ? 
        ORDER BY k.tanggal DESC, k.id DESC
    ");
    $stmtHistori->execute([$selected_id]); 
    $histori_keluar = $stmtHistori->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Profil Pemakaian Material</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootswatch@5.3.2/dist/flatly/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
</head>
<body class="bg-light">
    <nav class="navbar navbar-dark bg-primary mb-4 shadow-sm py-2">
        <div class="container">
            <a class="navbar-brand fs-6" href="index.php"><i class="bi bi-arrow-left"></i> Kembali ke Dashboard</a>
        </div>
    </nav>
    <div class="container pb-5">
        <div class="row">
            
            <!-- Kolom Kiri: Daftar Master Profil -->
            <div class="col-md-4 mb-4">
                <div class="card shadow-sm border-0">
                    <div class="card-header bg-white pt-3 pb-2">
                        <h5 class="text-secondary m-0"><i class="bi bi-people"></i> Daftar Master Profil</h5>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach($listTujuan as $t): ?>
                            <a href="?id_profil=<?= $t['id'] ?>" class="list-group-item list-group-item-action <?= ($selected_id == $t['id']) ? 'active' : '' ?>">
                                <div class="d-flex justify-content-between align-items-center">
                                    <h6 class="mb-1"><?= htmlspecialchars($t['nama']) ?></h6>
                                    <span class="badge bg-<?= $t['status'] == 'Aktif' ? 'success' : 'secondary' ?>"><?= $t['status'] ?></span>
                                </div>
                                <small class="<?= ($selected_id == $t['id']) ? 'text-light' : 'text-muted' ?>">
                                    <i class="bi bi-tag"></i> <?= htmlspecialchars($t['kategori']) ?>
                                </small>
                            </a>
                        <?php endforeach; ?>
                        
                        <?php if(empty($listTujuan)): ?>
                            <div class="list-group-item text-muted">Belum ada profil terdaftar.</div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Kolom Kanan: Rincian & Akumulasi Barang -->
            <div class="col-md-8">
                <?php if ($profil_aktif): ?>
                    <div class="card shadow-sm border-0 mb-4">
                        <div class="card-body">
                            <h4 class="text-primary mb-1"><?= htmlspecialchars($profil_aktif['nama']) ?></h4>
                            <span class="badge bg-warning text-dark mb-2"><?= htmlspecialchars($profil_aktif['kategori']) ?></span>
                            <span class="badge bg-info text-dark mb-3"><i class="bi bi-telephone"></i> <?= htmlspecialchars($profil_aktif['no_hp'] ?: 'Tidak ada kontak') ?></span>
                            
                            <!-- Tabel Akumulasi Total Barang -->
                            <h6 class="fw-bold mt-3"><i class="bi bi-boxes"></i> Total Akumulasi Material yang Dibawa:</h6>
                            <div class="table-responsive mb-4">
                                <table class="table table-sm table-bordered align-middle">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Nama Material</th>
                                            <th class="text-center">Total Pengambilan</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if(empty($rekap_barang)): ?>
                                            <tr><td colspan="2" class="text-center py-3 text-muted">Belum ada material yang dikeluarkan ke profil ini.</td></tr>
                                        <?php endif; ?>
                                        <?php foreach($rekap_barang as $rekap): ?>
                                        <tr>
                                            <td class="fw-bold"><?= htmlspecialchars($rekap['nama_barang']) ?></td>
                                            <td class="text-center text-danger fw-bold">
                                                <?= $rekap['total_jumlah'] ?> <?= htmlspecialchars($rekap['satuan']) ?>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>

                            <!-- Tabel Rincian Histori -->
                            <h6 class="fw-bold"><i class="bi bi-clock-history"></i> Rincian Histori Pengambilan:</h6>
                            <div class="table-responsive">
                                <table class="table table-sm table-striped table-hover align-middle">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Tanggal</th>
                                            <th>Nama Material</th>
                                            <th class="text-center">Qty</th>
                                            <th>Catatan</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if(empty($histori_keluar)): ?>
                                            <tr><td colspan="4" class="text-center py-3 text-muted">Belum ada rincian histori.</td></tr>
                                        <?php endif; ?>
                                        <?php foreach($histori_keluar as $h): ?>
                                        <tr>
                                            <td><?= date('d-m-Y', strtotime($h['tanggal'])) ?></td>
                                            <td class="fw-bold"><?= htmlspecialchars($h['nama_barang']) ?></td>
                                            <td class="text-center text-danger fw-bold">
                                                -<?= $h['jumlah'] ?> <?= htmlspecialchars($h['satuan']) ?>
                                            </td>
                                            <td class="text-muted"><?= htmlspecialchars($h['catatan'] ?: '-') ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>

                        </div>
                    </div>
                <?php else: ?>
                    <div class="alert alert-info shadow-sm">
                        <i class="bi bi-info-circle"></i> Silakan pilih salah satu Master Profil di sebelah kiri untuk melihat rekapitulasi dan rincian material yang dibawa.
                    </div>
                <?php endif; ?>
            </div>

        </div>
    </div>
</body>
</html>