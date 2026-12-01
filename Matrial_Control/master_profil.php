<?php
require 'koneksi.php';

// ==========================================
// 1. PROSES HAPUS PROFIL (DELETE)
// ==========================================
if (isset($_GET['hapus'])) {
    $id_hapus = $_GET['hapus'];
    try {
        $stmtDel = $pdo->prepare("DELETE FROM profil_pemakai WHERE id = ?");
        $stmtDel->execute([$id_hapus]);
        echo "<script>alert('Profil berhasil dihapus permanen!'); window.location='master_profil.php';</script>";
    } catch (Exception $e) {
        // Menangkap error Foreign Key jika profil sudah pernah mengambil barang
        echo "<script>alert('GAGAL MENGHAPUS: Profil ini sudah memiliki riwayat pemakaian barang di gudang. Silakan Edit dan ubah statusnya menjadi Selesai.'); window.location='master_profil.php';</script>";
    }
}

// ==========================================
// 2. AMBIL DATA UNTUK FORM EDIT
// ==========================================
$edit_mode = false;
$data_edit = null;
if (isset($_GET['edit'])) {
    $edit_mode = true;
    $stmtEdit = $pdo->prepare("SELECT * FROM profil_pemakai WHERE id = ?");
    $stmtEdit->execute([$_GET['edit']]);
    $data_edit = $stmtEdit->fetch(PDO::FETCH_ASSOC);
}

// ==========================================
// 3. PROSES SIMPAN / UPDATE PROFIL (POST)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $nama = trim($_POST['nama']);
    $kategori = $_POST['kategori'];
    $no_hp = $_POST['no_hp'];
    $status = isset($_POST['status']) ? $_POST['status'] : 'Aktif';

    if (isset($_POST['id_edit']) && !empty($_POST['id_edit'])) {
        // Lakukan UPDATE Data
        try {
            $stmtUpdate = $pdo->prepare("UPDATE profil_pemakai SET nama = ?, kategori = ?, no_hp = ?, status = ? WHERE id = ?");
            $stmtUpdate->execute([$nama, $kategori, $no_hp, $status, $_POST['id_edit']]);
            echo "<script>alert('Data Profil berhasil diperbarui!'); window.location='master_profil.php';</script>";
        } catch (Exception $e) {
            echo "<script>alert('Gagal Update: " . $e->getMessage() . "');</script>";
        }
    } else {
        // Lakukan INSERT Data Baru
        try {
            $stmtInsert = $pdo->prepare("INSERT INTO profil_pemakai (nama, kategori, no_hp) VALUES (?, ?, ?)");
            $stmtInsert->execute([$nama, $kategori, $no_hp]);
            echo "<script>alert('Profil Pemakai Berhasil Dibuat!'); window.location='master_profil.php';</script>";
        } catch (Exception $e) {
            echo "<script>alert('Gagal Simpan: " . $e->getMessage() . "');</script>";
        }
    }
}

// Ambil seluruh daftar profil
$profils = $pdo->query("SELECT * FROM profil_pemakai ORDER BY status ASC, nama ASC")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Master Profil Pemakai</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootswatch@5.3.2/dist/flatly/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
</head>
<body class="bg-light">
    <nav class="navbar navbar-dark bg-primary mb-4 shadow-sm">
        <div class="container"><a class="navbar-brand" href="index.php"><i class="bi bi-arrow-left"></i> Kembali ke Dashboard</a></div>
    </nav>
    <div class="container pb-5">
        <div class="row">
            
            <!-- FORM INPUT / EDIT PROFIL -->
            <div class="col-md-4 mb-4">
                <div class="card shadow-sm border-0 border-top border-info border-4">
                    <div class="card-header bg-white pt-3 pb-2">
                        <h5 class="<?= $edit_mode ? 'text-warning' : 'text-info' ?> m-0">
                            <i class="bi <?= $edit_mode ? 'bi-pencil-square' : 'bi-person-plus' ?>"></i> 
                            <?= $edit_mode ? 'Update Data Profil' : 'Buat Profil Baru' ?>
                        </h5>
                    </div>
                    <div class="card-body bg-light">
                        <form method="POST">
                            <?php if($edit_mode): ?>
                                <input type="hidden" name="id_edit" value="<?= $data_edit['id'] ?>">
                            <?php endif; ?>

                            <div class="mb-3">
                                <label class="form-label fw-bold">Nama Profil</label>
                                <input type="text" class="form-control" name="nama" required placeholder="Cth: Proyek FO Sudirman" 
                                       value="<?= $edit_mode ? htmlspecialchars($data_edit['nama']) : '' ?>">
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-bold">Kategori</label>
                                <select class="form-select" name="kategori" required>
                                    <option value="Mandor / Teknisi" <?= ($edit_mode && $data_edit['kategori'] == 'Mandor / Teknisi') ? 'selected' : '' ?>>Mandor / Teknisi</option>
                                    <option value="Proyek Baru" <?= ($edit_mode && $data_edit['kategori'] == 'Proyek Baru') ? 'selected' : '' ?>>Proyek Baru</option>
                                    <option value="Maintenance / Perbaikan" <?= ($edit_mode && $data_edit['kategori'] == 'Maintenance / Perbaikan') ? 'selected' : '' ?>>Maintenance / Perbaikan</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-bold">Kontak (Opsional)</label>
                                <input type="text" class="form-control" name="no_hp" placeholder="08xxx..." 
                                       value="<?= $edit_mode ? htmlspecialchars($data_edit['no_hp']) : '' ?>">
                            </div>

                            <?php if($edit_mode): ?>
                            <div class="mb-4">
                                <label class="form-label fw-bold text-danger">Status Profil</label>
                                <select class="form-select border-danger" name="status" required>
                                    <option value="Aktif" <?= ($data_edit['status'] == 'Aktif') ? 'selected' : '' ?>>Aktif (Berjalan)</option>
                                    <option value="Selesai" <?= ($data_edit['status'] == 'Selesai') ? 'selected' : '' ?>>Selesai (Nonaktif)</option>
                                </select>
                            </div>
                            <button type="submit" class="btn btn-warning w-100 fw-bold text-dark mb-2"><i class="bi bi-check2-circle"></i> Simpan Perubahan</button>
                            <a href="master_profil.php" class="btn btn-outline-secondary w-100">Batal Edit</a>
                            
                            <?php else: ?>
                            <button type="submit" class="btn btn-info w-100 fw-bold text-white mt-3"><i class="bi bi-save"></i> Simpan Profil</button>
                            <?php endif; ?>
                        </form>
                    </div>
                </div>
            </div>

            <!-- TABEL DAFTAR PROFIL -->
            <div class="col-md-8">
                <div class="card shadow-sm border-0">
                    <div class="card-header bg-white pt-3 pb-2 border-bottom">
                        <h5 class="text-secondary m-0"><i class="bi bi-card-list"></i> Daftar Profil Terdaftar</h5>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-striped table-hover m-0 align-middle">
                                <thead class="table-light">
                                    <tr>
                                        <th class="ps-4">Nama Profil</th>
                                        <th>Kategori</th>
                                        <th class="text-center">Status</th>
                                        <th class="text-center pe-4">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($profils as $p): ?>
                                    <tr>
                                        <td class="ps-4 fw-bold">
                                            <?= htmlspecialchars($p['nama']) ?><br>
                                            <small class="text-muted fw-normal"><i class="bi bi-telephone"></i> <?= htmlspecialchars($p['no_hp'] ?: '-') ?></small>
                                        </td>
                                        <td><?= htmlspecialchars($p['kategori']) ?></td>
                                        <td class="text-center">
                                            <span class="badge bg-<?= $p['status'] == 'Aktif' ? 'success' : 'secondary' ?>"><?= $p['status'] ?></span>
                                        </td>
                                        <td class="text-center pe-4">
                                            <!-- Tombol Lihat -->
                                            <a href="profil_tujuan.php?id_profil=<?= $p['id'] ?>" class="btn btn-sm btn-info text-white shadow-sm" title="Lihat Histori Barang">
                                                <i class="bi bi-eye"></i>
                                            </a>
                                            <!-- Tombol Edit -->
                                            <a href="master_profil.php?edit=<?= $p['id'] ?>" class="btn btn-sm btn-warning text-dark shadow-sm" title="Edit Profil">
                                                <i class="bi bi-pencil-square"></i>
                                            </a>
                                            <!-- Tombol Hapus -->
                                            <a href="master_profil.php?hapus=<?= $p['id'] ?>" class="btn btn-sm btn-danger shadow-sm" title="Hapus Profil" 
                                               onclick="return confirm('Yakin ingin menghapus profil ini? (Gagal jika sudah ada riwayat barang)')">
                                                <i class="bi bi-trash"></i>
                                            </a>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                    
                                    <?php if(empty($profils)): ?>
                                    <tr><td colspan="4" class="text-center py-4 text-muted">Belum ada master profil yang terdaftar.</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            
        </div>
    </div>
</body>
</html>