<?php
require 'koneksi.php';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $tanggal = trim($_POST['tanggal']); 
    $sumber = trim($_POST['sumber']);
    $keterangan = trim($_POST['keterangan']);
    
    $id_barang_array = $_POST['id_barang'];
    $jumlah_array = $_POST['jumlah'];

    try {
        $pdo->beginTransaction();
        for ($i = 0; $i < count($id_barang_array); $i++) {
            $id_b = (int) $id_barang_array[$i];
            $jumlah = (int) $jumlah_array[$i];

            if ($id_b > 0 && $jumlah > 0) {
                // Insert ke barang_masuk
                $stmt1 = $pdo->prepare("INSERT INTO barang_masuk (id_barang, tanggal, jumlah, sumber, keterangan) VALUES (?, ?, ?, ?, ?)");
                $stmt1->execute([$id_b, $tanggal, $jumlah, $sumber, $keterangan]);
                
                // Update stok di tabel MATERIAL
                $stmt2 = $pdo->prepare("UPDATE material SET stok = stok + ? WHERE id = ?");
                $stmt2->execute([$jumlah, $id_b]);
            }
        }
        $pdo->commit();
        echo "<script>alert('Barang masuk berhasil disimpan!'); window.location='index.php';</script>";
        exit;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        echo "<script>alert('Gagal: " . addslashes($e->getMessage()) . "'); window.history.back();</script>";
        exit;
    }
}

// Ambil data dari tabel material
$barang = $pdo->query("SELECT id, nama_barang FROM material ORDER BY nama_barang ASC")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Input Material Masuk</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootswatch@5.3.2/dist/flatly/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
</head>
<body class="bg-light">
    <nav class="navbar navbar-dark bg-primary mb-4 shadow-sm">
        <div class="container"><a class="navbar-brand" href="index.php"><i class="bi bi-arrow-left"></i> Kembali</a></div>
    </nav>
    <div class="container pb-5">
        <div class="card shadow-sm border-0">
            <div class="card-header bg-white border-bottom-0 pt-4 pb-0"><h5 class="text-success"><i class="bi bi-box-arrow-in-down"></i> Multiple Barang Masuk</h5></div>
            <div class="card-body">
                <form method="POST">
                    <div class="row mb-4 bg-light p-3 rounded">
                        <div class="col-md-4 mb-3"><label class="form-label fw-bold">Tanggal Masuk</label><input type="date" class="form-control" name="tanggal" required value="<?= date('Y-m-d') ?>"></div>
                        <div class="col-md-4 mb-3"><label class="form-label fw-bold">Sumber Material</label>
                            <select class="form-select" name="sumber" required>
                                <option value="Gudang Pusat">Gudang Pusat</option>
                                <option value="Vendor / Supplier">Vendor / Supplier</option>
                                <option value="Pengembalian Proyek">Pengembalian Proyek</option>
                            </select>
                        </div>
                        <div class="col-md-4"><label class="form-label fw-bold">Keterangan</label><input type="text" class="form-control" name="keterangan" placeholder="Keterangan"></div>
                    </div>
                    <label class="form-label fw-bold">Daftar Material</label>
                    <div id="dynamic-items">
                        <div class="row item-row mb-2">
                            <div class="col-md-8">
                                <select class="form-select" name="id_barang[]" required>
                                    <option value="">-- Pilih Material --</option>
                                    <?php foreach($barang as $b): ?><option value="<?= $b['id'] ?>"><?= htmlspecialchars($b['nama_barang']) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3"><input type="number" class="form-control" name="jumlah[]" required min="1" placeholder="Qty"></div>
                            <div class="col-md-1"><button type="button" class="btn btn-danger w-100 disabled"><i class="bi bi-trash"></i></button></div>
                        </div>
                    </div>
                    <button type="button" class="btn btn-outline-primary mb-4" id="btn-tambah"><i class="bi bi-plus-circle"></i> Tambah Baris</button>
                    <hr>
                    <button type="submit" class="btn btn-success w-100 fw-bold"><i class="bi bi-save"></i> Simpan Data Masuk</button>
                </form>
            </div>
        </div>
    </div>
    <script>
        document.getElementById('btn-tambah').addEventListener('click', function() {
            let newRow = document.querySelector('.item-row').cloneNode(true);
            newRow.querySelector('select').value = "";
            newRow.querySelector('input').value = "";
            let btn = newRow.querySelector('.btn-danger');
            btn.classList.remove('disabled');
            btn.addEventListener('click', function() { newRow.remove(); });
            document.getElementById('dynamic-items').appendChild(newRow);
        });
    </script>
</body>
</html>