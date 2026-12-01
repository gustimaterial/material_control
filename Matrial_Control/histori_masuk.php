<?php
require 'koneksi.php';

// ==========================================
// 1. PROSES HAPUS HISTORI MASUK
// ==========================================
if (isset($_GET['hapus'])) {
    $id_hapus = (int)$_GET['hapus'];
    try {
        $pdo->beginTransaction();
        
        // Ambil data transaksi sebelum dihapus untuk mengembalikan stok
        $stmtGet = $pdo->prepare("SELECT id_barang, jumlah FROM barang_masuk WHERE id = ?");
        $stmtGet->execute([$id_hapus]);
        $trx = $stmtGet->fetch(PDO::FETCH_ASSOC);
        
        if ($trx) {
            // Kurangi kembali stok material di gudang karena data masuk dibatalkan
            $stmtUpd = $pdo->prepare("UPDATE material SET stok = stok - ? WHERE id = ?");
            $stmtUpd->execute([$trx['jumlah'], $trx['id_barang']]);
            
            // Hapus histori
            $stmtDel = $pdo->prepare("DELETE FROM barang_masuk WHERE id = ?");
            $stmtDel->execute([$id_hapus]);
        }
        
        $pdo->commit();
        echo "<script>alert('Histori masuk berhasil dihapus dan stok disesuaikan!'); window.location='histori_masuk.php';</script>";
        exit;
    } catch (Exception $e) {
        $pdo->rollBack();
        echo "<script>alert('Gagal Hapus: " . $e->getMessage() . "'); window.location='histori_masuk.php';</script>";
        exit;
    }
}

// ==========================================
// 2. PROSES UPDATE (EDIT) DATA MASUK
// ==========================================
$edit_mode = false;
$data_edit = null;
if (isset($_GET['edit'])) {
    $edit_mode = true;
    $stmtEdit = $pdo->prepare("SELECT * FROM barang_masuk WHERE id = ?");
    $stmtEdit->execute([(int)$_GET['edit']]);
    $data_edit = $stmtEdit->fetch(PDO::FETCH_ASSOC);
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['id_edit'])) {
    $id_edit = (int)$_POST['id_edit'];
    $tanggal_baru = $_POST['tanggal'];
    $jumlah_baru = (int)$_POST['jumlah'];
    $sumber = $_POST['sumber'];
    $keterangan = $_POST['keterangan'];

    try {
        $pdo->beginTransaction();

        // Ambil data lama di database
        $stmtOld = $pdo->prepare("SELECT id_barang, jumlah FROM barang_masuk WHERE id = ?");
        $stmtOld->execute([$id_edit]);
        $oldData = $stmtOld->fetch(PDO::FETCH_ASSOC);

        if ($oldData) {
            $id_barang = $oldData['id_barang'];
            $jumlah_lama = $oldData['jumlah'];

            // Hitung selisih perubahan jumlah untuk disesuaikan ke stok material
            $selisih = $jumlah_baru - $jumlah_lama;

            // Update stok material
            $stmtStok = $pdo->prepare("UPDATE material SET stok = stok + ? WHERE id = ?");
            $stmtStok->execute([$selisih, $id_barang]);

            // Update data histori masuk
            $stmtUpdate = $pdo->prepare("UPDATE barang_masuk SET tanggal = ?, jumlah = ?, sumber = ?, keterangan = ? WHERE id = ?");
            $stmtUpdate->execute([$tanggal_baru, $jumlah_baru, $sumber, $keterangan, $id_edit]);
        }

        $pdo->commit();
        echo "<script>alert('Data berhasil diperbarui!'); window.location='histori_masuk.php';</script>";
        exit;
    } catch (Exception $e) {
        $pdo->rollBack();
        echo "<script>alert('Gagal Update: " . $e->getMessage() . "');</script>";
    }
}

// Filter Pencarian
$cari = isset($_GET['cari']) ? trim($_GET['cari']) : '';
if ($cari != '') {
    $stmt = $pdo->prepare("
        SELECT m.*, mat.nama_barang, mat.satuan 
        FROM barang_masuk m 
        JOIN material mat ON m.id_barang = mat.id 
        WHERE mat.nama_barang LIKE ? OR m.sumber LIKE ? OR m.keterangan LIKE ?
        ORDER BY m.tanggal DESC, m.id DESC
    ");
    $stmt->execute(["%$cari%", "%$cari%", "%$cari%"]);
} else {
    $stmt = $pdo->query("
        SELECT m.*, mat.nama_barang, mat.satuan 
        FROM barang_masuk m 
        JOIN material mat ON m.id_barang = mat.id 
        ORDER BY m.tanggal DESC, m.id DESC
    ");
}
$histori = $stmt->fetchAll(PDO::FETCH_ASSOC);
$material_list = $pdo->query("SELECT id, nama_barang FROM material ORDER BY nama_barang ASC")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Histori Masuk</title>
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
        <h4 class="text-success mb-3"><i class="bi bi-box-arrow-in-down"></i> Histori Barang Masuk</h4>

        <?php if($edit_mode && $data_edit): ?>
        <!-- FORM EDIT MODAL/CARD -->
        <div class="card shadow-sm border-warning mb-4">
            <div class="card-header bg-warning text-dark fw-bold">Edit Histori Barang Masuk</div>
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
                            <label class="form-label fw-bold">Sumber</label>
                            <input type="text" class="form-control" name="sumber" required value="<?= htmlspecialchars($data_edit['sumber']) ?>">
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label fw-bold">Keterangan</label>
                            <input type="text" class="form-control" name="keterangan" value="<?= htmlspecialchars($data_edit['keterangan']) ?>">
                        </div>
                    </div>
                    <button type="submit" class="btn btn-warning fw-bold text-dark"><i class="bi bi-save"></i> Simpan Perubahan</button>
                    <a href="histori_masuk.php" class="btn btn-secondary">Batal</a>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <div class="card shadow-sm border-0 border-top border-success border-4">
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-striped table-hover align-middle m-0">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-4">Tanggal</th>
                                <th>Sumber</th>
                                <th>Nama Material</th>
                                <th class="text-center">Jumlah</th>
                                <th>Keterangan</th>
                                <th class="text-center">Aksi</th>
                            </tr>
                            <tr class="bg-white">
                                <form method="GET">
                                    <th colspan="6" class="p-2 bg-light">
                                        <div class="input-group input-group-sm">
                                            <span class="input-group-text bg-white text-muted"><i class="bi bi-search"></i></span>
                                            <input type="text" name="cari" class="form-control" placeholder="Cari data masuk..." value="<?= htmlspecialchars($cari) ?>">
                                            <?php if($cari): ?>
                                                <a href="histori_masuk.php" class="btn btn-outline-secondary"><i class="bi bi-x-lg"></i></a>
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
                                <td><span class="badge bg-info text-dark"><?= htmlspecialchars($row['sumber']) ?></span></td>
                                <td class="fw-bold"><?= htmlspecialchars($row['nama_barang']) ?></td>
                                <td class="text-center text-success fw-bold">+<?= $row['jumlah'] ?> <?= htmlspecialchars($row['satuan']) ?></td>
                                <td class="text-muted"><?= htmlspecialchars($row['keterangan']) ?></td>
                                <td class="text-center">
                                    <a href="histori_masuk.php?edit=<?= $row['id'] ?>" class="btn btn-sm btn-warning text-dark" title="Edit"><i class="bi bi-pencil-square"></i></a>
                                    <a href="histori_masuk.php?hapus=<?= $row['id'] ?>" class="btn btn-sm btn-danger" title="Hapus" onclick="return confirm('Yakin ingin menghapus histori ini? Stok gudang akan disesuaikan kembali.')"><i class="bi bi-trash"></i></a>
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