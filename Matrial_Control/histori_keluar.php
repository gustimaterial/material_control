<?php
require 'koneksi.php';

// ==========================================
// 1. PROSES HAPUS HISTORI KELUAR
// ==========================================
if (isset($_GET['hapus'])) {
    $id_hapus = (int)$_GET['hapus'];
    try {
        $pdo->beginTransaction();
        
        $stmtGet = $pdo->prepare("SELECT id_barang, jumlah FROM barang_keluar WHERE id = ?");
        $stmtGet->execute([$id_hapus]);
        $trx = $stmtGet->fetch(PDO::FETCH_ASSOC);
        
        if ($trx) {
            $stmtUpd = $pdo->prepare("UPDATE material SET stok = stok + ? WHERE id = ?");
            $stmtUpd->execute([$trx['jumlah'], $trx['id_barang']]);
            
            $stmtDel = $pdo->prepare("DELETE FROM barang_keluar WHERE id = ?");
            $stmtDel->execute([$id_hapus]);
        }
        
        $pdo->commit();
        echo "<script>alert('Histori keluar berhasil dihapus dan stok dikembalikan ke gudang!'); window.location='histori_keluar.php';</script>";
        exit;
    } catch (Exception $e) {
        $pdo->rollBack();
        echo "<script>alert('Gagal Hapus: " . $e->getMessage() . "'); window.location='histori_keluar.php';</script>";
        exit;
    }
}

// ==========================================
// 2. PROSES UPDATE (EDIT) DATA KELUAR
// ==========================================
$edit_mode = false;
$data_edit = null;
if (isset($_GET['edit'])) {
    $edit_mode = true;
    $stmtEdit = $pdo->prepare("SELECT * FROM barang_keluar WHERE id = ?");
    $stmtEdit->execute([(int)$_GET['edit']]);
    $data_edit = $stmtEdit->fetch(PDO::FETCH_ASSOC);
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['id_edit'])) {
    $id_edit = (int)$_POST['id_edit'];
    $tanggal_baru = $_POST['tanggal'];
    $jumlah_baru = (int)$_POST['jumlah'];
    $id_profil = (int)$_POST['id_profil'];
    $catatan = $_POST['catatan'];

    try {
        $pdo->beginTransaction();

        $stmtOld = $pdo->prepare("SELECT id_barang, jumlah FROM barang_keluar WHERE id = ?");
        $stmtOld->execute([$id_edit]);
        $oldData = $stmtOld->fetch(PDO::FETCH_ASSOC);

        if ($oldData) {
            $id_barang = $oldData['id_barang'];
            $jumlah_lama = $oldData['jumlah'];

            $selisih = $jumlah_baru - $jumlah_lama;

            if ($selisih > 0) {
                $stmtCekStok = $pdo->prepare("SELECT stok FROM material WHERE id = ?");
                $stmtCekStok->execute([$id_barang]);
                $stok_sekarang = $stmtCekStok->fetchColumn();
                if ($stok_sekarang < $selisih) {
                    throw new Exception("Stok gudang tidak mencukupi untuk penambahan jumlah ini!");
                }
            }

            $stmtStok = $pdo->prepare("UPDATE material SET stok = stok - ? WHERE id = ?");
            $stmtStok->execute([$selisih, $id_barang]);

            $stmtUpdate = $pdo->prepare("UPDATE barang_keluar SET tanggal = ?, jumlah = ?, id_profil = ?, catatan = ? WHERE id = ?");
            $stmtUpdate->execute([$tanggal_baru, $jumlah_baru, $id_profil, $catatan, $id_edit]);
        }

        $pdo->commit();
        echo "<script>alert('Data keluar berhasil diperbarui!'); window.location='histori_keluar.php';</script>";
        exit;
    } catch (Exception $e) {
        $pdo->rollBack();
        echo "<script>alert('Gagal Update: " . addslashes($e->getMessage()) . "');</script>";
    }
}

// Filter Pencarian
$cari = isset($_GET['cari']) ? trim($_GET['cari']) : '';
if ($cari != '') {
    $stmt = $pdo->prepare("
        SELECT k.*, mat.nama_barang, mat.satuan, p.kategori, p.nama as nama_profil 
        FROM barang_keluar k 
        JOIN material mat ON k.id_barang = mat.id 
        JOIN profil_pemakai p ON k.id_profil = p.id
        WHERE mat.nama_barang LIKE ? OR p.nama LIKE ? OR k.catatan LIKE ?
        ORDER BY k.tanggal DESC, k.id DESC
    ");
    $stmt->execute(["%$cari%", "%$cari%", "%$cari%"]);
} else {
    $stmt = $pdo->query("
        SELECT k.*, mat.nama_barang, mat.satuan, p.kategori, p.nama as nama_profil 
        FROM barang_keluar k 
        JOIN material mat ON k.id_barang = mat.id 
        JOIN profil_pemakai p ON k.id_profil = p.id
        ORDER BY k.tanggal DESC, k.id DESC
    ");
}
$histori = $stmt->fetchAll(PDO::FETCH_ASSOC);
$profil_aktif = $pdo->query("SELECT id, nama FROM profil_pemakai WHERE status = 'Aktif' ORDER BY nama ASC")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Histori Keluar</title>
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
        
        <!-- Header Judul dan Tombol Cetak -->
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h4 class="text-warning m-0"><i class="bi bi-box-arrow-up"></i> Histori Barang Keluar</h4>
            <a href="cetak_keluar.php<?= $cari ? '?cari='.urlencode($cari) : '' ?>" target="_blank" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-printer"></i> Cetak Laporan
            </a>
        </div>

        <?php if($edit_mode && $data_edit): ?>
        <!-- FORM EDIT KELUAR -->
        <div class="card shadow-sm border-warning mb-4">
            <div class="card-header bg-warning text-dark fw-bold">Edit Histori Barang Keluar</div>
            <div class="card-body bg-white">
                <form method="POST">
                    <input type="hidden" name="id_edit" value="<?= $data_edit['id'] ?>">
                    <div class="row">
                        <div class="col-md-3 mb-3">
                            <label class="form-label fw-bold">Tanggal</label>
                            <input type="date" class="form-control" name="tanggal" required value="<?= $data_edit['tanggal'] ?>">
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label fw-bold">Jumlah Qty</label>
                            <input type="number" class="form-control" name="jumlah" required min="1" value="<?= $data_edit['jumlah'] ?>">
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label fw-bold">Profil Tujuan</label>
                            <select class="form-select" name="id_profil" required>
                                <?php foreach($profil_aktif as $p): ?>
                                    <option value="<?= $p['id'] ?>" <?= ($data_edit['id_profil'] == $p['id']) ? 'selected' : '' ?>><?= htmlspecialchars($p['nama']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label fw-bold">Catatan</label>
                            <input type="text" class="form-control" name="catatan" value="<?= htmlspecialchars($data_edit['catatan']) ?>">
                        </div>
                    </div>
                    <button type="submit" class="btn btn-warning fw-bold text-dark"><i class="bi bi-save"></i> Simpan Perubahan</button>
                    <a href="histori_keluar.php" class="btn btn-secondary">Batal</a>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <div class="card shadow-sm border-0 border-top border-warning border-4">
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-striped table-hover align-middle m-0">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-4">Tanggal</th>
                                <th>Kategori</th>
                                <th>Nama Material</th>
                                <th class="text-center">Jumlah</th>
                                <th>Profil Tujuan (Catatan)</th>
                                <th class="text-center">Aksi</th>
                            </tr>
                            <!-- Baris Filter di dalam Header -->
                            <tr class="bg-white">
                                <form method="GET">
                                    <th colspan="6" class="p-2 bg-light">
                                        <div class="input-group input-group-sm">
                                            <span class="input-group-text bg-white text-muted"><i class="bi bi-search"></i></span>
                                            <input type="text" name="cari" class="form-control" placeholder="Ketik kata kunci untuk memfilter data keluar..." value="<?= htmlspecialchars($cari) ?>">
                                            <?php if($cari): ?>
                                                <a href="histori_keluar.php" class="btn btn-outline-secondary" title="Reset Filter"><i class="bi bi-x-lg"></i></a>
                                            <?php endif; ?>
                                            <button type="submit" class="btn btn-primary px-3">Filter</button>
                                        </div>
                                    </th>
                                </form>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($histori as $row): ?>
                            <tr>
                                <td class="ps-4"><?= date('d-m-Y', strtotime($row['tanggal'])) ?></td>
                                <td><span class="badge bg-warning text-dark"><?= htmlspecialchars($row['kategori']) ?></span></td>
                                <td class="fw-bold"><?= htmlspecialchars($row['nama_barang']) ?></td>
                                <td class="text-center text-danger fw-bold">-<?= $row['jumlah'] ?> <?= htmlspecialchars($row['satuan']) ?></td>
                                <td class="text-muted">
                                    <span class="fw-bold text-dark"><?= htmlspecialchars($row['nama_profil']) ?></span>
                                    <?= $row['catatan'] ? '<br><small>('.htmlspecialchars($row['catatan']).')</small>' : '' ?>
                                </td>
                                <td class="text-center">
                                    <a href="histori_keluar.php?edit=<?= $row['id'] ?>" class="btn btn-sm btn-warning text-dark px-2 py-1 shadow-sm" title="Edit Data">
                                        <i class="bi bi-pencil-square"></i>
                                    </a>
                                    <a href="histori_keluar.php?hapus=<?= $row['id'] ?>" class="btn btn-sm btn-danger px-2 py-1 shadow-sm" title="Hapus Data" onclick="return confirm('Yakin ingin menghapus histori ini? Stok gudang akan dikembalikan.')">
                                        <i class="bi bi-trash"></i>
                                    </a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if(empty($histori)): ?>
                                <tr><td colspan="6" class="text-center py-4 text-muted">Tidak ada data ditemukan.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</body>
</html>