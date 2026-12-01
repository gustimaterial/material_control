<?php
require 'koneksi.php';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $tanggal = trim($_POST['tanggal']);
    $id_profil = (int) $_POST['id_profil']; 
    $catatan = trim($_POST['catatan']);
    
    $id_barang_array = $_POST['id_barang'];
    $jumlah_array = $_POST['jumlah'];

    try {
        if ($id_profil <= 0) {
            throw new Exception("Profil tujuan belum dipilih!");
        }

        $total_permintaan = [];
        $ada_barang_valid = false;
        
        for ($i = 0; $i < count($id_barang_array); $i++) {
            $id_b = (int) $id_barang_array[$i];
            $qty = (int) $jumlah_array[$i];
            
            if ($id_b > 0 && $qty > 0) {
                $ada_barang_valid = true;
                if (!isset($total_permintaan[$id_b])) {
                    $total_permintaan[$id_b] = 0;
                }
                $total_permintaan[$id_b] += $qty;
            }
        }

        if (!$ada_barang_valid) {
            throw new Exception("Tidak ada material valid yang dipilih.");
        }

        // CEK STOK KE TABEL `material`
        foreach ($total_permintaan as $id_cek => $total_qty) {
            $stmtCek = $pdo->prepare("SELECT nama_barang, stok FROM material WHERE id = ?");
            $stmtCek->execute([$id_cek]);
            $data_stok = $stmtCek->fetch(PDO::FETCH_ASSOC);
            
            if (!$data_stok) {
                throw new Exception("Material dengan ID ($id_cek) tidak ada di tabel master material.");
            }

            if ($data_stok['stok'] < $total_qty) {
                throw new Exception("Stok tidak cukup untuk " . $data_stok['nama_barang'] . " (Minta: $total_qty, Sisa: " . $data_stok['stok'] . ")");
            }
        }

        $pdo->beginTransaction();
        
        for ($i = 0; $i < count($id_barang_array); $i++) {
            $id_b = (int) $id_barang_array[$i];
            $qty = (int) $jumlah_array[$i];
            
            if ($id_b > 0 && $qty > 0) {
                // Insert ke barang_keluar
                $stmt1 = $pdo->prepare("INSERT INTO barang_keluar (id_barang, id_profil, tanggal, jumlah, catatan) VALUES (?, ?, ?, ?, ?)");
                $stmt1->execute([$id_b, $id_profil, $tanggal, $qty, $catatan]);
                
                // UPDATE STOK KE TABEL `material`
                $stmt2 = $pdo->prepare("UPDATE material SET stok = stok - ? WHERE id = ?");
                $stmt2->execute([$qty, $id_b]);
            }
        }
        
        $pdo->commit();
        echo "<script>alert('Barang keluar berhasil dicatat!'); window.location='index.php';</script>";
        exit;

    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        echo "<script>alert('Transaksi Dibatalkan:\\n" . addslashes($e->getMessage()) . "'); window.history.back();</script>";
        exit;
    }
}

$profil_aktif = $pdo->query("SELECT id, nama, kategori FROM profil_pemakai WHERE status = 'Aktif' ORDER BY nama ASC")->fetchAll(PDO::FETCH_ASSOC);
// AMBIL DATA DARI TABEL `material`
$barang = $pdo->query("SELECT id, nama_barang, stok, satuan FROM material WHERE stok > 0 ORDER BY nama_barang ASC")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Input Material Keluar</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootswatch@5.3.2/dist/flatly/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
</head>
<body class="bg-light">
    <nav class="navbar navbar-dark bg-primary mb-4 shadow-sm">
        <div class="container"><a class="navbar-brand" href="index.php"><i class="bi bi-arrow-left"></i> Kembali Dashboard</a></div>
    </nav>
    <div class="container pb-5">
        <div class="card shadow-sm border-0">
            <div class="card-header bg-white border-bottom-0 pt-4 pb-0"><h5 class="text-warning"><i class="bi bi-box-arrow-up"></i> Form Barang Keluar</h5></div>
            <div class="card-body">
                <form method="POST">
                    <div class="row mb-4 bg-light p-3 rounded">
                        <div class="col-md-4 mb-3">
                            <label class="form-label fw-bold">Tanggal</label>
                            <input type="date" class="form-control" name="tanggal" required value="<?= date('Y-m-d') ?>">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label fw-bold">Pilih Profil Proyek/Mandor</label>
                            <select class="form-select" name="id_profil" required>
                                <option value="">-- Wajib Pilih --</option>
                                <?php foreach($profil_aktif as $profil): ?>
                                    <option value="<?= $profil['id'] ?>"><?= htmlspecialchars($profil['nama']) ?> (<?= htmlspecialchars($profil['kategori']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Catatan (Opsional)</label>
                            <input type="text" class="form-control" name="catatan" placeholder="Cth: Blok A no 5">
                        </div>
                    </div>
                    <label class="form-label fw-bold">Daftar Material yang Diambil</label>
                    <div id="dynamic-items">
                        <div class="row item-row mb-2">
                            <div class="col-md-8">
                                <select class="form-select" name="id_barang[]" required>
                                    <option value="">-- Pilih Material --</option>
                                    <?php foreach($barang as $b): ?>
                                        <option value="<?= $b['id'] ?>"><?= htmlspecialchars($b['nama_barang']) ?> (Sisa: <?= $b['stok'] ?> <?= $b['satuan'] ?>)</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <input type="number" class="form-control" name="jumlah[]" required min="1" placeholder="Qty">
                            </div>
                            <div class="col-md-1">
                                <button type="button" class="btn btn-danger w-100 disabled"><i class="bi bi-trash"></i></button>
                            </div>
                        </div>
                    </div>
                    <button type="button" class="btn btn-outline-primary mb-4" id="btn-tambah"><i class="bi bi-plus-circle"></i> Tambah Baris</button>
                    <hr>
                    <button type="submit" class="btn btn-warning w-100 fw-bold text-dark"><i class="bi bi-send"></i> Catat Barang Keluar</button>
                </form>
            </div>
        </div>
    </div>
    <script>
        document.getElementById('btn-tambah').addEventListener('click', function() {
            let newRow = document.querySelector('.item-row').cloneNode(true);
            newRow.querySelector('select').value = "";
            newRow.querySelector('input[type="number"]').value = "";
            let btn = newRow.querySelector('.btn-danger');
            btn.classList.remove('disabled');
            btn.addEventListener('click', function() { newRow.remove(); });
            document.getElementById('dynamic-items').appendChild(newRow);
        });
    </script>
</body>
</html>