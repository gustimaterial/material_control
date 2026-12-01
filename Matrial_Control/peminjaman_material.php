<?php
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

// Deteksi otomatis nama kolom Primary Key pada tabel
function getPrimaryKeyColumn(PDO $pdo, string $table, array $fallbacks = ['id']): ?string {
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `$table`");
        if (!$stmt) return $fallbacks[0] ?? null;
        $cols = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($cols as $col) {
            if (strtoupper((string)($col['Key'] ?? '')) === 'PRI') {
                return $col['Field'];
            }
        }
        $fieldNames = array_column($cols, 'Field');
        foreach ($fallbacks as $fb) {
            if (in_array($fb, $fieldNames, true)) {
                return $fb;
            }
        }
        return $fieldNames[0] ?? null;
    } catch (Exception $e) {
        return $fallbacks[0] ?? null;
    }
}

// Helper pembagian wewenang ketat berdasarkan role
function isAdminRole(string $role): bool {
    return in_array($role, ['admin', 'superadmin', 'administrator'], true);
}
function isOperatorRole(string $role): bool {
    return in_array($role, ['operator', 'admin_gudang', 'gudang', 'op'], true);
}
function isRpmRole(string $role): bool {
    return in_array($role, ['rpm', 'regional_project_manager'], true);
}
function isPmRole(string $role): bool {
    return in_array($role, ['pm', 'pbmi', 'project_manager'], true);
}
function hasGudangAccess(string $targetGudang, array $gudang_akses, string $user_role): bool {
    if (isAdminRole($user_role)) return true;
    if (in_array('ALL', $gudang_akses, true) || in_array('SEMUA', $gudang_akses, true)) return true;
    return in_array(strtoupper(trim($targetGudang)), $gudang_akses, true);
}

// Auto-tambah kolom jenis_bast (peminjaman / transfer) pada tabel peminjaman_material jika belum ada
if (!hasColumn($pdo, 'peminjaman_material', 'jenis_bast')) {
    try {
        $pdo->exec("ALTER TABLE peminjaman_material ADD COLUMN jenis_bast VARCHAR(20) NOT NULL DEFAULT 'peminjaman' AFTER kode_trx");
    } catch (Exception $e) {}
}

$matPk    = getPrimaryKeyColumn($pdo, 'material', ['id', 'id_barang', 'id_material']) ?? 'id';
$profilPk = getPrimaryKeyColumn($pdo, 'profil_pemakai', ['id', 'id_profil', 'id_pemakai']) ?? 'id';
$pmPk     = getPrimaryKeyColumn($pdo, 'peminjaman_material', ['id', 'id_peminjaman', 'id_bast']);

$user_role   = strtolower(trim($_SESSION['role'] ?? 'viewer'));
$user_gudang = $_SESSION['id_gudang'] ?? 'PUSAT';
$user_nama   = $_SESSION['nama_lengkap'] ?? 'Admin Gudang';

$gudang_akses = [];
foreach (explode(',', $user_gudang) as $g) {
    $clean = strtoupper(trim($g));
    if ($clean !== '') $gudang_akses[] = $clean;
}
if (empty($gudang_akses)) $gudang_akses = ['PUSAT'];

// Ambil daftar gudang & username pengelola dari tabel users (serta gabungkan dengan stok_gudang)
$daftarGudang  = ['PUSAT'];
$gudangUserMap = [];

try {
    $userTable = null;
    foreach (['users', 'user'] as $tblCandidate) {
        $stTbl = $pdo->query("SHOW TABLES LIKE '$tblCandidate'");
        if ($stTbl && $stTbl->fetchColumn()) {
            $userTable = $tblCandidate;
            break;
        }
    }

    if ($userTable !== null) {
        $colGdg  = hasColumn($pdo, $userTable, 'id_gudang') ? 'id_gudang' : (hasColumn($pdo, $userTable, 'gudang') ? 'gudang' : null);
        $colUser = hasColumn($pdo, $userTable, 'username') ? 'username' : (hasColumn($pdo, $userTable, 'nama_lengkap') ? 'nama_lengkap' : null);

        if ($colGdg !== null) {
            $sqlU  = "SELECT " . ($colUser ? "`$colUser` AS uname, " : "'' AS uname, ") . "`$colGdg` AS gdg FROM `$userTable` WHERE `$colGdg` IS NOT NULL AND TRIM(`$colGdg`) != ''";
            $stU   = $pdo->query($sqlU);
            $rowsU = $stU ? $stU->fetchAll(PDO::FETCH_ASSOC) : [];

            $gdgFromUsers = [];
            foreach ($rowsU as $ru) {
                $uname = trim((string)($ru['uname'] ?? ''));
                foreach (explode(',', (string)$ru['gdg']) as $part) {
                    $cleanG = strtoupper(trim($part));
                    if ($cleanG !== '' && $cleanG !== 'ALL' && $cleanG !== 'SEMUA') {
                        $gdgFromUsers[] = $cleanG;
                        if ($uname !== '') {
                            if (!isset($gudangUserMap[$cleanG])) $gudangUserMap[$cleanG] = [];
                            if (!in_array($uname, $gudangUserMap[$cleanG])) {
                                $gudangUserMap[$cleanG][] = $uname;
                            }
                        }
                    }
                }
            }
            if (!empty($gdgFromUsers)) {
                $cleanAkses   = array_filter($gudang_akses, fn($x) => $x !== 'ALL' && $x !== 'SEMUA');
                $daftarGudang = array_values(array_unique(array_merge($cleanAkses, $gdgFromUsers)));
            }
        }
    }

    $stG = $pdo->query("SELECT DISTINCT UPPER(TRIM(id_gudang)) AS gdg FROM stok_gudang WHERE id_gudang IS NOT NULL AND TRIM(id_gudang) != '' ORDER BY gdg ASC");
    $dbG = $stG ? $stG->fetchAll(PDO::FETCH_COLUMN) : [];
    if (!empty($dbG)) {
        $daftarGudang = array_values(array_unique(array_merge($daftarGudang, $dbG)));
    }
    sort($daftarGudang);
} catch (Exception $e) {}

// Ambil master material menggunakan primary key dinamis ($matPk)
$materials = $pdo->query("SELECT `$matPk` AS id, nama_barang, satuan FROM material ORDER BY nama_barang ASC")->fetchAll(PDO::FETCH_ASSOC);

$flash_msg  = '';
$flash_type = 'success';

// =========================================================================
// PROSES 1: SIMPAN DOKUMEN BAST BARU + TTD 1 (KHUSUS OPERATOR GUDANG ASAL)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'buat_peminjaman') {
    try {
        if (!isAdminRole($user_role) && !isOperatorRole($user_role)) {
            throw new Exception("Akses ditolak: Pembuatan BAST & TTD 1 hanya boleh dilakukan oleh akun Operator Gudang Asal (RPM tidak diperbolehkan).");
        }

        $jenis_bast       = ($_POST['jenis_bast'] ?? 'peminjaman') === 'transfer' ? 'transfer' : 'peminjaman';
        $jenis_pinjam     = ($_POST['jenis_pinjam'] ?? 'regional') === 'vendor' ? 'vendor' : 'regional';
        $gudang_asal      = strtoupper(trim($_POST['gudang_asal'] ?? ''));
        $gudang_tujuan    = strtoupper(trim($_POST['gudang_tujuan'] ?? ''));
        $vendor_tujuan    = trim($_POST['vendor_tujuan'] ?? '');
        $pic_vendor       = trim($_POST['pic_vendor'] ?? '');
        $cluster_site     = trim($_POST['cluster_site'] ?? '');
        $keperluan        = trim($_POST['keperluan'] ?? '');
        $tanggal          = trim($_POST['tanggal'] ?? date('Y-m-d'));
        $jam_trx          = trim($_POST['jam_trx'] ?? date('H:i'));
        $estimasi_kembali = ($jenis_bast === 'peminjaman') ? trim($_POST['estimasi_kembali'] ?? '') : '';
        $ttd1_nama        = trim($_POST['ttd1_nama'] ?? $user_nama);
        $ttd1_image       = trim($_POST['ttd1_image'] ?? '');

        $id_barangs = $_POST['id_barang'] ?? [];
        $jumlahs    = $_POST['jumlah'] ?? [];
        $ket_items  = $_POST['keterangan_item'] ?? [];

        if ($gudang_asal === '') {
            throw new Exception("Gudang Asal wajib dipilih.");
        }
        if (!hasGudangAccess($gudang_asal, $gudang_akses, $user_role)) {
            throw new Exception("Anda tidak memiliki akses untuk mengeluarkan barang dari Gudang $gudang_asal.");
        }
        if ($jenis_pinjam === 'regional') {
            if ($gudang_tujuan === '' || $gudang_tujuan === $gudang_asal) {
                throw new Exception("Gudang Tujuan wajib dipilih dan tidak boleh sama dengan Gudang Asal.");
            }
        } else {
            if ($vendor_tujuan === '') {
                throw new Exception("Nama Vendor Tujuan wajib diisi.");
            }
        }
        if ($ttd1_image === '' || strpos($ttd1_image, 'data:image/') !== 0) {
            throw new Exception("Tanda tangan Operator Gudang Asal wajib diisi (gores atau upload gambar).");
        }

        $validItems = [];
        for ($i = 0; $i < count($id_barangs); $i++) {
            $idB = (int)($id_barangs[$i] ?? 0);
            $qty = (int)($jumlahs[$i] ?? 0);
            $ket = trim($ket_items[$i] ?? '');
            if ($idB > 0 && $qty > 0) {
                if (!isset($validItems[$idB])) {
                    $validItems[$idB] = ['qty' => 0, 'ket' => $ket];
                }
                $validItems[$idB]['qty'] += $qty;
            }
        }

        if (empty($validItems)) {
            throw new Exception("Minimal pilih 1 material dengan jumlah lebih dari 0.");
        }

        foreach ($validItems as $idB => $info) {
            $stCek = $pdo->prepare("SELECT COALESCE(SUM(stok), 0) FROM stok_gudang WHERE id_barang = ? AND id_gudang = ?");
            $stCek->execute([$idB, $gudang_asal]);
            $stokTersedia = (int)$stCek->fetchColumn();
            if ($stokTersedia < $info['qty']) {
                $stNm = $pdo->prepare("SELECT nama_barang FROM material WHERE `$matPk` = ?");
                $stNm->execute([$idB]);
                $nmBrg = $stNm->fetchColumn() ?: "ID $idB";
                throw new Exception("Stok tidak mencukupi di Gudang $gudang_asal untuk material '$nmBrg' (Tersedia: $stokTersedia, Diminta: {$info['qty']}).");
            }
        }

        if ($jenis_bast === 'transfer') {
            $prefix = ($jenis_pinjam === 'regional') ? 'TRX-TRF-' : 'TRX-TRV-';
        } else {
            $prefix = ($jenis_pinjam === 'regional') ? 'TRX-PJM-' : 'TRX-PJV-';
        }
        $kode_trx    = $prefix . date('Ymd-His') . '-' . rand(100, 999);
        $status_awal = ($jenis_pinjam === 'regional') ? 'Menunggu RPM Asal' : 'Menunggu RPM';

        $pdo->beginTransaction();

        $ins = $pdo->prepare("
            INSERT INTO peminjaman_material (
                kode_trx, jenis_bast, jenis_pinjam, gudang_asal, gudang_tujuan, vendor_tujuan, pic_vendor,
                cluster_site, keperluan, tanggal, jam_trx, estimasi_kembali,
                id_barang, jumlah, keterangan_item, status_approval,
                ttd1_nama, ttd1_image, ttd1_at, created_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)
        ");

        foreach ($validItems as $idB => $info) {
            $ins->execute([
                $kode_trx,
                $jenis_bast,
                $jenis_pinjam,
                $gudang_asal,
                $jenis_pinjam === 'regional' ? $gudang_tujuan : null,
                $jenis_pinjam === 'vendor' ? $vendor_tujuan : null,
                $jenis_pinjam === 'vendor' ? $pic_vendor : null,
                $cluster_site,
                $keperluan,
                $tanggal,
                $jam_trx,
                $estimasi_kembali !== '' ? $estimasi_kembali : null,
                $idB,
                $info['qty'],
                $info['ket'],
                $status_awal,
                $ttd1_nama,
                $ttd1_image,
                $user_nama
            ]);
        }

        $pdo->commit();
        $labelBast  = ($jenis_bast === 'transfer') ? 'Transfer' : 'Peminjaman';
        $flash_msg  = "Dokumen BAST $labelBast <strong>$kode_trx</strong> berhasil dibuat dan ditandatangani oleh Operator Gudang Asal.";
        $flash_type = 'success';

    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $flash_msg  = $e->getMessage();
        $flash_type = 'danger';
    }
}

// =========================================================================
// PROSES 2: TANDA TANGAN LANJUTAN (VALIDASI KETAT ROLE OPERATOR vs RPM)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'approve_ttd') {
    try {
        $kode_trx  = trim($_POST['kode_trx'] ?? '');
        $step      = (int)($_POST['step'] ?? 0);
        $ttd_nama  = trim($_POST['ttd_nama'] ?? $user_nama);
        $ttd_image = trim($_POST['ttd_image'] ?? '');

        if ($kode_trx === '' || $step < 2 || $step > 4) {
            throw new Exception("Parameter approval tidak valid.");
        }
        if ($ttd_image === '' || strpos($ttd_image, 'data:image/') !== 0) {
            throw new Exception("Tanda tangan digital wajib diisi (gores atau upload gambar) terlebih dahulu.");
        }

        $orderItems = $pmPk ? "ORDER BY `$pmPk` ASC" : "";
        $stItems = $pdo->prepare("SELECT * FROM peminjaman_material WHERE kode_trx = ? $orderItems");
        $stItems->execute([$kode_trx]);
        $rows = $stItems->fetchAll(PDO::FETCH_ASSOC);

        if (empty($rows)) {
            throw new Exception("Dokumen BAST tidak ditemukan.");
        }

        $head      = $rows[0];
        $jenisBast = $head['jenis_bast'] ?? 'peminjaman';
        $jenis     = $head['jenis_pinjam'];
        $gAsal     = strtoupper(trim($head['gudang_asal']));
        $gTuj      = strtoupper(trim($head['gudang_tujuan'] ?? ''));

        $pdo->beginTransaction();

        // -----------------------------------------------------------------
        // ALUR A: BAST ANTAR REGIONAL (4 TTD)
        // -----------------------------------------------------------------
        if ($jenis === 'regional') {
            if ($step === 2) {
                if ($head['status_approval'] !== 'Menunggu RPM Asal') {
                    throw new Exception("Status dokumen saat ini bukan Menunggu RPM Asal.");
                }
                if (!isAdminRole($user_role) && !isRpmRole($user_role)) {
                    throw new Exception("Akses ditolak: Tahap ini khusus tanda tangan RPM Gudang Asal (Operator tidak diperbolehkan).");
                }
                if (!hasGudangAccess($gAsal, $gudang_akses, $user_role)) {
                    throw new Exception("Akses ditolak: Anda bukan RPM untuk Gudang Asal ($gAsal).");
                }

                $upd = $pdo->prepare("UPDATE peminjaman_material SET ttd2_nama = ?, ttd2_image = ?, ttd2_at = NOW(), status_approval = 'Menunggu Operator Tujuan' WHERE kode_trx = ?");
                $upd->execute([$ttd_nama, $ttd_image, $kode_trx]);
                $flash_msg = "TTD RPM Gudang Asal berhasil disimpan untuk <strong>$kode_trx</strong>. Menunggu penerimaan Operator Gudang Tujuan ($gTuj).";

            } elseif ($step === 3) {
                if ($head['status_approval'] !== 'Menunggu Operator Tujuan') {
                    throw new Exception("Status dokumen saat ini bukan Menunggu Operator Tujuan.");
                }
                if (!isAdminRole($user_role) && !isOperatorRole($user_role)) {
                    throw new Exception("Akses ditolak: Tahap penerimaan ini khusus tanda tangan Operator Gudang Tujuan (RPM tidak diperbolehkan).");
                }
                if (!hasGudangAccess($gTuj, $gudang_akses, $user_role)) {
                    throw new Exception("Akses ditolak: Hanya Operator Gudang Tujuan ($gTuj) yang dapat menandatangani penerimaan.");
                }

                $upd = $pdo->prepare("UPDATE peminjaman_material SET ttd3_nama = ?, ttd3_image = ?, ttd3_at = NOW(), status_approval = 'Menunggu RPM Tujuan' WHERE kode_trx = ?");
                $upd->execute([$ttd_nama, $ttd_image, $kode_trx]);
                $flash_msg = "TTD Operator Gudang Tujuan ($gTuj) berhasil disimpan. Menunggu pengesahan akhir RPM Gudang Tujuan.";

            } elseif ($step === 4) {
                if ($head['status_approval'] !== 'Menunggu RPM Tujuan') {
                    throw new Exception("Status dokumen saat ini bukan Menunggu RPM Tujuan.");
                }
                if (!isAdminRole($user_role) && !isRpmRole($user_role)) {
                    throw new Exception("Akses ditolak: Tahap pengesahan akhir ini khusus tanda tangan RPM Gudang Tujuan (Operator tidak diperbolehkan).");
                }
                if (!hasGudangAccess($gTuj, $gudang_akses, $user_role)) {
                    throw new Exception("Akses ditolak: Anda bukan RPM untuk Gudang Tujuan ($gTuj).");
                }

                $prefixAuto   = ($jenisBast === 'transfer') ? 'TRX-IN-TRF-' : 'TRX-IN-PJM-';
                $kode_in_auto = $prefixAuto . date('Ymd-His') . '-' . rand(10, 99);
                $hasInStatus  = hasColumn($pdo, 'barang_masuk', 'status_approval');
                $hasInJam     = hasColumn($pdo, 'barang_masuk', 'jam_trx');
                $labelMutasi  = ($jenisBast === 'transfer') ? 'Transfer Regional' : 'Peminjaman Regional';
                $sumberMutasi = ($jenisBast === 'transfer') ? "Transfer Gudang $gAsal" : "Pinjam Gudang $gAsal";

                foreach ($rows as $it) {
                    $idB = (int)$it['id_barang'];
                    $qty = (int)$it['jumlah'];

                    // Cek stok Gudang Asal tanpa bergantung pada kolom id
                    $stCek = $pdo->prepare("SELECT stok FROM stok_gudang WHERE id_barang = ? AND id_gudang = ? LIMIT 1");
                    $stCek->execute([$idB, $gAsal]);
                    $stokAsal = $stCek->fetchColumn();

                    if ($stokAsal === false || (int)$stokAsal < $qty) {
                        throw new Exception("Gagal eksekusi stok: Stok Gudang Asal ($gAsal) tidak mencukupi untuk item ID #$idB.");
                    }

                    $pdo->prepare("UPDATE stok_gudang SET stok = stok - ? WHERE id_barang = ? AND id_gudang = ? LIMIT 1")->execute([$qty, $idB, $gAsal]);

                    // Tambah stok Gudang Tujuan tanpa bergantung pada kolom id
                    $stTuj = $pdo->prepare("SELECT stok FROM stok_gudang WHERE id_barang = ? AND id_gudang = ? LIMIT 1");
                    $stTuj->execute([$idB, $gTuj]);

                    if ($stTuj->fetchColumn() !== false) {
                        $pdo->prepare("UPDATE stok_gudang SET stok = stok + ? WHERE id_barang = ? AND id_gudang = ? LIMIT 1")->execute([$qty, $idB, $gTuj]);
                    } else {
                        $pdo->prepare("INSERT INTO stok_gudang (id_barang, id_gudang, stok) VALUES (?, ?, ?)")->execute([$idB, $gTuj, $qty]);
                    }

                    $ketMasuk = "$labelMutasi dari Gudang $gAsal" . (!empty($head['cluster_site']) ? " - {$head['cluster_site']}" : '') . " ({$head['kode_trx']})";
                    if ($hasInStatus && $hasInJam) {
                        $insIn = $pdo->prepare("INSERT INTO barang_masuk (kode_trx, id_gudang, tanggal, jam_trx, sumber, keterangan, id_barang, jumlah, status_approval) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Approved')");
                        $insIn->execute([$kode_in_auto, $gTuj, date('Y-m-d'), date('H:i'), $sumberMutasi, $ketMasuk, $idB, $qty]);
                    } elseif ($hasInStatus) {
                        $insIn = $pdo->prepare("INSERT INTO barang_masuk (kode_trx, id_gudang, tanggal, sumber, keterangan, id_barang, jumlah, status_approval) VALUES (?, ?, ?, ?, ?, ?, ?, 'Approved')");
                        $insIn->execute([$kode_in_auto, $gTuj, date('Y-m-d'), $sumberMutasi, $ketMasuk, $idB, $qty]);
                    } else {
                        $insIn = $pdo->prepare("INSERT INTO barang_masuk (kode_trx, id_gudang, tanggal, sumber, keterangan, id_barang, jumlah) VALUES (?, ?, ?, ?, ?, ?, ?)");
                        $insIn->execute([$kode_in_auto, $gTuj, date('Y-m-d'), $sumberMutasi, $ketMasuk, $idB, $qty]);
                    }

                    if ($jenisBast === 'transfer') {
                        try {
                            $pdo->prepare("INSERT INTO transfer_gudang (kode_trx, gudang_asal, gudang_tujuan, tanggal, id_barang, jumlah, keterangan, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                                ->execute([$kode_trx, $gAsal, $gTuj, date('Y-m-d'), $idB, $qty, $head['keperluan'] ?: $ketMasuk, $user_nama]);
                        } catch (Exception $e) {}
                    }
                }

                $upd = $pdo->prepare("UPDATE peminjaman_material SET ttd4_nama = ?, ttd4_image = ?, ttd4_at = NOW(), status_approval = 'Approved' WHERE kode_trx = ?");
                $upd->execute([$ttd_nama, $ttd_image, $kode_trx]);

                $flash_msg = "Pengesahan RPM Gudang Tujuan selesai! Material pada <strong>$kode_trx</strong> otomatis masuk ke <strong>Gudang $gTuj</strong> (Kode Masuk: $kode_in_auto).";
            }

        // -----------------------------------------------------------------
        // ALUR B: BAST ANTAR VENDOR (3 TTD)
        // -----------------------------------------------------------------
        } else {
            if ($step === 2) {
                if ($head['status_approval'] !== 'Menunggu RPM') {
                    throw new Exception("Status dokumen saat ini bukan Menunggu RPM.");
                }
                if (!isAdminRole($user_role) && !isRpmRole($user_role)) {
                    throw new Exception("Akses ditolak: Tahap ini khusus tanda tangan RPM (Operator tidak diperbolehkan).");
                }
                if (!hasGudangAccess($gAsal, $gudang_akses, $user_role)) {
                    throw new Exception("Akses ditolak: Anda bukan RPM untuk Gudang $gAsal.");
                }

                $upd = $pdo->prepare("UPDATE peminjaman_material SET ttd2_nama = ?, ttd2_image = ?, ttd2_at = NOW(), status_approval = 'Menunggu PM / PBMI' WHERE kode_trx = ?");
                $upd->execute([$ttd_nama, $ttd_image, $kode_trx]);
                $flash_msg = "TTD RPM berhasil disimpan untuk <strong>$kode_trx</strong>. Menunggu persetujuan akhir PM / PBMI.";

            } elseif ($step === 3) {
                if ($head['status_approval'] !== 'Menunggu PM / PBMI') {
                    throw new Exception("Status dokumen saat ini bukan Menunggu PM / PBMI.");
                }
                if (!isAdminRole($user_role) && !isPmRole($user_role)) {
                    throw new Exception("Akses ditolak: Tahap persetujuan akhir ini khusus akun PM / PBMI.");
                }

                $prefixAuto    = ($jenisBast === 'transfer') ? 'TRX-OUT-TRV-' : 'TRX-OUT-PJV-';
                $kode_out_auto = $prefixAuto . date('Ymd-His') . '-' . rand(10, 99);
                $hasOutStatus  = hasColumn($pdo, 'barang_keluar', 'status_approval');
                $hasOutJam     = hasColumn($pdo, 'barang_keluar', 'jam_trx');
                $labelMutasi   = ($jenisBast === 'transfer') ? 'Transfer Vendor' : 'Peminjaman Vendor';

                $idProfilVendor = null;
                try {
                    $stP = $pdo->prepare("SELECT `$profilPk` FROM profil_pemakai WHERE nama = ? LIMIT 1");
                    $stP->execute([$head['vendor_tujuan']]);
                    $idProfilVendor = $stP->fetchColumn();
                    if (!$idProfilVendor) {
                        $insP = $pdo->prepare("INSERT INTO profil_pemakai (nama, kategori, lokasi) VALUES (?, 'Vendor Pinjam', ?)");
                        $insP->execute([$head['vendor_tujuan'], $head['cluster_site'] ?: '-']);
                        $idProfilVendor = $pdo->lastInsertId();
                    }
                } catch (Exception $e) {
                    try {
                        $stAny = $pdo->query("SELECT `$profilPk` FROM profil_pemakai LIMIT 1");
                        $idProfilVendor = $stAny ? $stAny->fetchColumn() : null;
                    } catch (Exception $e2) {}
                }

                foreach ($rows as $it) {
                    $idB = (int)$it['id_barang'];
                    $qty = (int)$it['jumlah'];

                    $stCek = $pdo->prepare("SELECT stok FROM stok_gudang WHERE id_barang = ? AND id_gudang = ? LIMIT 1");
                    $stCek->execute([$idB, $gAsal]);
                    $stokAsal = $stCek->fetchColumn();

                    if ($stokAsal === false || (int)$stokAsal < $qty) {
                        throw new Exception("Gagal mengeluarkan barang: Stok Gudang Asal ($gAsal) tidak mencukupi untuk item ID #$idB.");
                    }

                    $pdo->prepare("UPDATE stok_gudang SET stok = stok - ? WHERE id_barang = ? AND id_gudang = ? LIMIT 1")->execute([$qty, $idB, $gAsal]);

                    $ketKeluar = "$labelMutasi: {$head['vendor_tujuan']}" . (!empty($head['cluster_site']) ? " - {$head['cluster_site']}" : '') . " ({$head['kode_trx']})";
                    if ($idProfilVendor) {
                        if ($hasOutStatus && $hasOutJam) {
                            $insOut = $pdo->prepare("INSERT INTO barang_keluar (kode_trx, id_gudang, tanggal, jam_trx, id_profil, catatan, id_barang, jumlah, status_approval) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Approved')");
                            $insOut->execute([$kode_out_auto, $gAsal, date('Y-m-d'), date('H:i'), $idProfilVendor, $ketKeluar, $idB, $qty]);
                        } elseif ($hasOutStatus) {
                            $insOut = $pdo->prepare("INSERT INTO barang_keluar (kode_trx, id_gudang, tanggal, id_profil, catatan, id_barang, jumlah, status_approval) VALUES (?, ?, ?, ?, ?, ?, ?, 'Approved')");
                            $insOut->execute([$kode_out_auto, $gAsal, date('Y-m-d'), $idProfilVendor, $ketKeluar, $idB, $qty]);
                        } else {
                            $insOut = $pdo->prepare("INSERT INTO barang_keluar (kode_trx, id_gudang, tanggal, id_profil, catatan, id_barang, jumlah) VALUES (?, ?, ?, ?, ?, ?, ?)");
                            $insOut->execute([$kode_out_auto, $gAsal, date('Y-m-d'), $idProfilVendor, $ketKeluar, $idB, $qty]);
                        }
                    }
                }

                $upd = $pdo->prepare("UPDATE peminjaman_material SET ttd3_nama = ?, ttd3_image = ?, ttd3_at = NOW(), status_approval = 'Approved' WHERE kode_trx = ?");
                $upd->execute([$ttd_nama, $ttd_image, $kode_trx]);

                $flash_msg = "Persetujuan PM / PBMI selesai! Material pada <strong>$kode_trx</strong> resmi dikeluarkan dari <strong>Gudang $gAsal</strong> (Kode Keluar: $kode_out_auto).";
            }
        }

        $pdo->commit();
        $flash_type = 'success';

    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $flash_msg  = $e->getMessage();
        $flash_type = 'danger';
    }
}

// =========================================================================
// AMBIL DAFTAR DOKUMEN BAST (DIKELOMPOKKAN PER KODE_TRX)
// =========================================================================
$orderParts = [];
if (hasColumn($pdo, 'peminjaman_material', 'created_at')) $orderParts[] = 'pm.created_at DESC';
if ($pmPk) $orderParts[] = "pm.`$pmPk` ASC";
if (empty($orderParts)) $orderParts[] = 'pm.tanggal DESC';
$orderClause = 'ORDER BY ' . implode(', ', $orderParts);

$stAll = $pdo->query("
    SELECT pm.*, mat.nama_barang, mat.satuan
    FROM peminjaman_material pm
    JOIN material mat ON pm.id_barang = mat.`$matPk`
    $orderClause
");
$allRows = $stAll ? $stAll->fetchAll(PDO::FETCH_ASSOC) : [];

$docsRegional = [];
$docsVendor   = [];

foreach ($allRows as $r) {
    $gA = strtoupper(trim($r['gudang_asal']));
    $gT = strtoupper(trim($r['gudang_tujuan'] ?? ''));

    if (!isAdminRole($user_role) && !isPmRole($user_role) && !hasGudangAccess($gA, $gudang_akses, $user_role) && !hasGudangAccess($gT, $gudang_akses, $user_role)) {
        continue;
    }

    $k = $r['kode_trx'];
    if ($r['jenis_pinjam'] === 'regional') {
        if (!isset($docsRegional[$k])) {
            $docsRegional[$k] = $r;
            $docsRegional[$k]['items'] = [];
        }
        $docsRegional[$k]['items'][] = $r;
    } else {
        if (!isset($docsVendor[$k])) {
            $docsVendor[$k] = $r;
            $docsVendor[$k]['items'] = [];
        }
        $docsVendor[$k]['items'][] = $r;
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>BAST Material (Peminjaman & Transfer — Regional & Vendor)</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <style>
        body { background-color: #f4f6f9; font-size: 0.92rem; }
        .sig-canvas {
            border: 2px dashed #94a3b8;
            border-radius: 6px;
            background: #ffffff;
            cursor: crosshair;
            touch-action: none;
            width: 100%;
            height: 150px;
        }
        .sig-preview-box {
            border: 2px dashed #94a3b8;
            border-radius: 6px;
            background: #ffffff;
            min-height: 120px;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 8px;
        }
        .sig-preview-box img {
            max-height: 130px;
            max-width: 100%;
            object-fit: contain;
        }
        .step-badge {
            font-size: 0.78rem;
            padding: 4px 8px;
            border-radius: 4px;
            display: inline-block;
            margin-bottom: 2px;
        }
    </style>
</head>
<body>

<nav class="navbar navbar-expand-lg navbar-dark bg-dark mb-4 shadow-sm">
    <div class="container-fluid px-4">
        <a class="navbar-brand fw-bold" href="index.php">
            <i class="bi bi-file-earmark-check me-2 text-warning"></i>MATERIAL CONTROL — BAST
        </a>
        <div class="d-flex align-items-center gap-2">
            <span class="badge bg-secondary text-uppercase me-1">Role: <?= htmlspecialchars($user_role) ?> (<?= htmlspecialchars(implode(', ', $gudang_akses)) ?>)</span>
            <a href="barang_masuk.php" class="btn btn-outline-light btn-sm"><i class="bi bi-box-arrow-in-down me-1"></i>Material In</a>
            <a href="barang_keluar.php" class="btn btn-outline-light btn-sm"><i class="bi bi-box-arrow-up me-1"></i>Material Out</a>
            <a href="index.php" class="btn btn-warning btn-sm fw-semibold"><i class="bi bi-house-door me-1"></i>Dashboard</a>
        </div>
    </div>
</nav>

<div class="container-fluid px-4 pb-5">

    <?php if ($flash_msg !== ''): ?>
        <div class="alert alert-<?= $flash_type ?> alert-dismissible fade show shadow-sm" role="alert">
            <?= $flash_msg ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h4 class="fw-bold mb-0">Form & Monitoring BAST Material</h4>
            <small class="text-muted">Peminjaman atau Transfer material antar regional (antar gudang) & antar vendor (PBMI)</small>
        </div>
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <div class="btn-group btn-group-sm" role="group" aria-label="Filter Jenis BAST">
                <button type="button" class="btn btn-dark active" onclick="filterJenisBast('all', this)">Semua</button>
                <button type="button" class="btn btn-outline-primary" onclick="filterJenisBast('peminjaman', this)">Peminjaman</button>
                <button type="button" class="btn btn-outline-info text-dark" onclick="filterJenisBast('transfer', this)">Transfer</button>
            </div>
            <?php if (isAdminRole($user_role) || isOperatorRole($user_role)): ?>
                <button class="btn btn-primary fw-semibold shadow-sm" data-bs-toggle="modal" data-bs-target="#modalBuatPinjam">
                    <i class="bi bi-plus-circle me-1"></i>Buat Form BAST
                </button>
            <?php else: ?>
                <span class="badge bg-light text-dark border py-2 px-3">
                    <i class="bi bi-shield-lock me-1 text-warning"></i>Pembuatan BAST & TTD 1 khusus Operator
                </span>
            <?php endif; ?>
        </div>
    </div>

    <!-- TAB NAVIGASI: ANTAR REGIONAL vs ANTAR VENDOR -->
    <ul class="nav nav-tabs mb-3 fw-semibold" id="pinjamTab" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active" id="tab-regional-btn" data-bs-toggle="tab" data-bs-target="#tab-regional" type="button">
                <i class="bi bi-building-gear me-1"></i>BAST Antar Regional (Gudang)
                <span class="badge bg-primary ms-1"><?= count($docsRegional) ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="tab-vendor-btn" data-bs-toggle="tab" data-bs-target="#tab-vendor" type="button">
                <i class="bi bi-truck me-1"></i>BAST Antar Vendor (PBMI)
                <span class="badge bg-warning text-dark ms-1"><?= count($docsVendor) ?></span>
            </button>
        </li>
    </ul>

    <div class="tab-content">
        <!-- =============================================================== -->
        <!-- TAB 1: BAST ANTAR REGIONAL (4 TTD)                              -->
        <!-- =============================================================== -->
        <div class="tab-pane fade show active" id="tab-regional" role="tabpanel">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center">
                    <span class="fw-bold text-primary"><i class="bi bi-arrow-left-right me-1"></i>Alur: Operator Asal → RPM Asal → Operator Tujuan → RPM Tujuan (Otomatis Masuk Stok Tujuan)</span>
                </div>
                <div class="card-body table-responsive">
                    <table class="table table-bordered table-hover align-middle">
                        <thead class="table-light text-center">
                            <tr>
                                <th width="16%">Kode, Jenis & Tanggal</th>
                                <th width="16%">Gudang Asal → Tujuan</th>
                                <th width="17%">Cluster / Keperluan</th>
                                <th width="21%">Daftar Material</th>
                                <th width="18%">Progres TTD (4 Tahap)</th>
                                <th width="12%">Aksi & Export</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($docsRegional)): ?>
                                <tr><td colspan="6" class="text-center text-muted py-4">Belum ada data BAST antar regional.</td></tr>
                            <?php else: foreach ($docsRegional as $doc):
                                $st           = $doc['status_approval'];
                                $jBast        = $doc['jenis_bast'] ?? 'peminjaman';
                                $gAsalKode    = strtoupper(trim($doc['gudang_asal'] ?? ''));
                                $gTujKode     = strtoupper(trim($doc['gudang_tujuan'] ?? ''));
                                $userTujLabel = !empty($gudangUserMap[$gTujKode]) ? 'User: ' . implode(', ', $gudangUserMap[$gTujKode]) : '';

                                $canTtdRpmAsal   = (isAdminRole($user_role) || isRpmRole($user_role)) && hasGudangAccess($gAsalKode, $gudang_akses, $user_role);
                                $canTtdOpTujuan  = (isAdminRole($user_role) || isOperatorRole($user_role)) && hasGudangAccess($gTujKode, $gudang_akses, $user_role);
                                $canTtdRpmTujuan = (isAdminRole($user_role) || isRpmRole($user_role)) && hasGudangAccess($gTujKode, $gudang_akses, $user_role);
                            ?>
                                <tr class="row-bast-item" data-jenis-bast="<?= htmlspecialchars($jBast) ?>">
                                    <td>
                                        <div class="fw-bold text-primary"><?= htmlspecialchars($doc['kode_trx']) ?></div>
                                        <div class="my-1">
                                            <?php if ($jBast === 'transfer'): ?>
                                                <span class="badge bg-info text-dark">TRANSFER</span>
                                            <?php else: ?>
                                                <span class="badge bg-primary">PEMINJAMAN</span>
                                            <?php endif; ?>
                                        </div>
                                        <small class="text-muted"><?= date('d/m/Y', strtotime($doc['tanggal'])) ?> <?= htmlspecialchars($doc['jam_trx'] ?? '') ?></small>
                                        <?php if ($jBast === 'peminjaman' && !empty($doc['estimasi_kembali'])): ?>
                                            <div><span class="badge bg-light text-dark border">Est. Kembali: <?= date('d/m/Y', strtotime($doc['estimasi_kembali'])) ?></span></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <span class="badge bg-secondary"><?= htmlspecialchars($doc['gudang_asal']) ?></span>
                                        <i class="bi bi-arrow-right mx-1"></i>
                                        <span class="badge bg-info text-dark"><?= htmlspecialchars($doc['gudang_tujuan']) ?></span>
                                        <?php if ($userTujLabel !== ''): ?>
                                            <small class="text-muted d-block mt-1"><?= htmlspecialchars($userTujLabel) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="fw-semibold"><?= htmlspecialchars($doc['cluster_site'] ?: '-') ?></div>
                                        <small class="text-muted"><?= htmlspecialchars($doc['keperluan'] ?: '-') ?></small>
                                    </td>
                                    <td>
                                        <ul class="mb-0 ps-3 small">
                                            <?php foreach ($doc['items'] as $it): ?>
                                                <li><?= htmlspecialchars($it['nama_barang']) ?>: <strong><?= number_format((int)$it['jumlah']) ?> <?= htmlspecialchars($it['satuan']) ?></strong></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    </td>
                                    <td>
                                        <div><span class="step-badge bg-success text-white"><i class="bi bi-check-circle me-1"></i>1. Op. Asal: <?= htmlspecialchars($doc['ttd1_nama']) ?></span></div>
                                        <div>
                                            <?php if (!empty($doc['ttd2_nama'])): ?>
                                                <span class="step-badge bg-success text-white"><i class="bi bi-check-circle me-1"></i>2. RPM Asal: <?= htmlspecialchars($doc['ttd2_nama']) ?></span>
                                            <?php else: ?>
                                                <span class="step-badge bg-light text-muted border">2. RPM Asal: Pending</span>
                                            <?php endif; ?>
                                        </div>
                                        <div>
                                            <?php if (!empty($doc['ttd3_nama'])): ?>
                                                <span class="step-badge bg-success text-white"><i class="bi bi-check-circle me-1"></i>3. Op. Tujuan: <?= htmlspecialchars($doc['ttd3_nama']) ?></span>
                                            <?php else: ?>
                                                <span class="step-badge bg-light text-muted border">3. Op. Tujuan: Pending</span>
                                            <?php endif; ?>
                                        </div>
                                        <div>
                                            <?php if (!empty($doc['ttd4_nama'])): ?>
                                                <span class="step-badge bg-success text-white"><i class="bi bi-check-circle me-1"></i>4. RPM Tujuan: <?= htmlspecialchars($doc['ttd4_nama']) ?></span>
                                            <?php else: ?>
                                                <span class="step-badge bg-light text-muted border">4. RPM Tujuan: Pending</span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($st === 'Menunggu RPM Asal'): ?>
                                            <?php if ($canTtdRpmAsal): ?>
                                                <button class="btn btn-warning btn-sm w-100 mb-1 fw-semibold"
                                                    onclick="openApproveModal('<?= htmlspecialchars($doc['kode_trx']) ?>', 2, 'TTD RPM Gudang Asal (<?= htmlspecialchars($doc['gudang_asal']) ?>)')">
                                                    <i class="bi bi-pen me-1"></i>TTD RPM Asal
                                                </button>
                                            <?php else: ?>
                                                <span class="badge bg-warning text-dark w-100 py-2 mb-1">Menunggu RPM Asal</span>
                                            <?php endif; ?>

                                        <?php elseif ($st === 'Menunggu Operator Tujuan'): ?>
                                            <?php if ($canTtdOpTujuan): ?>
                                                <button class="btn btn-info btn-sm w-100 mb-1 fw-semibold"
                                                    onclick="openApproveModal('<?= htmlspecialchars($doc['kode_trx']) ?>', 3, 'TTD Operator Gudang Tujuan (<?= htmlspecialchars($doc['gudang_tujuan']) ?>)')">
                                                    <i class="bi bi-pen me-1"></i>TTD Op. Tujuan
                                                </button>
                                            <?php else: ?>
                                                <span class="badge bg-info text-dark w-100 py-2 mb-1">Menunggu Op. Tujuan</span>
                                            <?php endif; ?>

                                        <?php elseif ($st === 'Menunggu RPM Tujuan'): ?>
                                            <?php if ($canTtdRpmTujuan): ?>
                                                <button class="btn btn-success btn-sm w-100 mb-1 fw-semibold"
                                                    onclick="openApproveModal('<?= htmlspecialchars($doc['kode_trx']) ?>', 4, 'TTD RPM Gudang Tujuan (<?= htmlspecialchars($doc['gudang_tujuan']) ?>) — Otomatis Masuk Stok')">
                                                    <i class="bi bi-check2-all me-1"></i>TTD RPM Tujuan
                                                </button>
                                            <?php else: ?>
                                                <span class="badge bg-primary w-100 py-2 mb-1">Menunggu RPM Tujuan</span>
                                            <?php endif; ?>

                                        <?php else: ?>
                                            <span class="badge bg-success w-100 py-2 mb-1"><i class="bi bi-check-circle me-1"></i>Selesai (Masuk Stok)</span>
                                        <?php endif; ?>

                                        <a href="export_peminjaman_word.php?kode_trx=<?= urlencode($doc['kode_trx']) ?>" class="btn btn-outline-primary btn-sm w-100">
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

        <!-- =============================================================== -->
        <!-- TAB 2: BAST ANTAR VENDOR (3 TTD)                                -->
        <!-- =============================================================== -->
        <div class="tab-pane fade" id="tab-vendor" role="tabpanel">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center">
                    <span class="fw-bold text-dark"><i class="bi bi-building me-1 text-warning"></i>Alur: Operator Gudang Asal → RPM → PM / PBMI (Otomatis Keluarkan Barang)</span>
                </div>
                <div class="card-body table-responsive">
                    <table class="table table-bordered table-hover align-middle">
                        <thead class="table-light text-center">
                            <tr>
                                <th width="16%">Kode, Jenis & Tanggal</th>
                                <th width="18%">Gudang Asal → Vendor</th>
                                <th width="17%">Cluster / Keperluan</th>
                                <th width="21%">Daftar Material</th>
                                <th width="16%">Progres TTD (3 Tahap)</th>
                                <th width="12%">Aksi & Export</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($docsVendor)): ?>
                                <tr><td colspan="6" class="text-center text-muted py-4">Belum ada data BAST antar vendor.</td></tr>
                            <?php else: foreach ($docsVendor as $doc):
                                $st        = $doc['status_approval'];
                                $jBast     = $doc['jenis_bast'] ?? 'peminjaman';
                                $gAsalKode = strtoupper(trim($doc['gudang_asal'] ?? ''));

                                $canTtdRpmVendor = (isAdminRole($user_role) || isRpmRole($user_role)) && hasGudangAccess($gAsalKode, $gudang_akses, $user_role);
                                $canTtdPmVendor  = (isAdminRole($user_role) || isPmRole($user_role));
                            ?>
                                <tr class="row-bast-item" data-jenis-bast="<?= htmlspecialchars($jBast) ?>">
                                    <td>
                                        <div class="fw-bold text-dark"><?= htmlspecialchars($doc['kode_trx']) ?></div>
                                        <div class="my-1">
                                            <?php if ($jBast === 'transfer'): ?>
                                                <span class="badge bg-info text-dark">TRANSFER</span>
                                            <?php else: ?>
                                                <span class="badge bg-primary">PEMINJAMAN</span>
                                            <?php endif; ?>
                                        </div>
                                        <small class="text-muted"><?= date('d/m/Y', strtotime($doc['tanggal'])) ?> <?= htmlspecialchars($doc['jam_trx'] ?? '') ?></small>
                                        <?php if ($jBast === 'peminjaman' && !empty($doc['estimasi_kembali'])): ?>
                                            <div><span class="badge bg-light text-dark border">Est. Kembali: <?= date('d/m/Y', strtotime($doc['estimasi_kembali'])) ?></span></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div><span class="badge bg-secondary">PBMI — <?= htmlspecialchars($doc['gudang_asal']) ?></span></div>
                                        <div class="mt-1 fw-bold text-primary"><i class="bi bi-arrow-return-right me-1"></i><?= htmlspecialchars($doc['vendor_tujuan']) ?></div>
                                        <?php if (!empty($doc['pic_vendor'])): ?>
                                            <small class="text-muted">PIC: <?= htmlspecialchars($doc['pic_vendor']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="fw-semibold"><?= htmlspecialchars($doc['cluster_site'] ?: '-') ?></div>
                                        <small class="text-muted"><?= htmlspecialchars($doc['keperluan'] ?: '-') ?></small>
                                    </td>
                                    <td>
                                        <ul class="mb-0 ps-3 small">
                                            <?php foreach ($doc['items'] as $it): ?>
                                                <li><?= htmlspecialchars($it['nama_barang']) ?>: <strong><?= number_format((int)$it['jumlah']) ?> <?= htmlspecialchars($it['satuan']) ?></strong></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    </td>
                                    <td>
                                        <div><span class="step-badge bg-success text-white"><i class="bi bi-check-circle me-1"></i>1. Operator: <?= htmlspecialchars($doc['ttd1_nama']) ?></span></div>
                                        <div>
                                            <?php if (!empty($doc['ttd2_nama'])): ?>
                                                <span class="step-badge bg-success text-white"><i class="bi bi-check-circle me-1"></i>2. RPM: <?= htmlspecialchars($doc['ttd2_nama']) ?></span>
                                            <?php else: ?>
                                                <span class="step-badge bg-light text-muted border">2. RPM: Pending</span>
                                            <?php endif; ?>
                                        </div>
                                        <div>
                                            <?php if (!empty($doc['ttd3_nama'])): ?>
                                                <span class="step-badge bg-success text-white"><i class="bi bi-check-circle me-1"></i>3. PM / PBMI: <?= htmlspecialchars($doc['ttd3_nama']) ?></span>
                                            <?php else: ?>
                                                <span class="step-badge bg-light text-muted border">3. PM / PBMI: Pending</span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($st === 'Menunggu RPM'): ?>
                                            <?php if ($canTtdRpmVendor): ?>
                                                <button class="btn btn-warning btn-sm w-100 mb-1 fw-semibold"
                                                    onclick="openApproveModal('<?= htmlspecialchars($doc['kode_trx']) ?>', 2, 'TTD RPM (BAST <?= ucfirst($jBast) ?> Antar Vendor)')">
                                                    <i class="bi bi-pen me-1"></i>TTD RPM
                                                </button>
                                            <?php else: ?>
                                                <span class="badge bg-warning text-dark w-100 py-2 mb-1">Menunggu TTD RPM</span>
                                            <?php endif; ?>

                                        <?php elseif ($st === 'Menunggu PM / PBMI'): ?>
                                            <?php if ($canTtdPmVendor): ?>
                                                <button class="btn btn-success btn-sm w-100 mb-1 fw-semibold"
                                                    onclick="openApproveModal('<?= htmlspecialchars($doc['kode_trx']) ?>', 3, 'TTD PM / PBMI — Otomatis Keluarkan Barang')">
                                                    <i class="bi bi-check2-all me-1"></i>TTD PM / PBMI
                                                </button>
                                            <?php else: ?>
                                                <span class="badge bg-primary w-100 py-2 mb-1">Menunggu PM / PBMI</span>
                                            <?php endif; ?>

                                        <?php else: ?>
                                            <span class="badge bg-success w-100 py-2 mb-1"><i class="bi bi-check-circle me-1"></i>Selesai (Barang Keluar)</span>
                                        <?php endif; ?>

                                        <a href="export_peminjaman_word.php?kode_trx=<?= urlencode($doc['kode_trx']) ?>" class="btn btn-outline-primary btn-sm w-100">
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
    </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL 1: BUAT FORM BAST BARU + TTD OPERATOR (GORES / UPLOAD GAMBAR)       -->
<!-- ========================================================================= -->
<div class="modal fade" id="modalBuatPinjam" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <form method="POST" class="modal-content" onsubmit="return submitFormBuat()">
            <input type="hidden" name="aksi" value="buat_peminjaman">
            <input type="hidden" name="ttd1_image" id="ttd1_image">

            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-file-earmark-plus me-2"></i>Buat Form BAST Material</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body">
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Jenis Transaksi BAST</label>
                        <select name="jenis_bast" id="jenis_bast" class="form-select border-primary fw-semibold" onchange="toggleJenisBast()">
                            <option value="peminjaman">Peminjaman Material (Sementara)</option>
                            <option value="transfer">Transfer Material (Mutasi Permanen)</option>
                        </select>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label fw-bold">Tujuan BAST (Regional / Vendor)</label>
                        <select name="jenis_pinjam" id="jenis_pinjam" class="form-select border-success fw-semibold" onchange="toggleJenisPinjam()">
                            <option value="regional">Antar Regional (Antar Gudang)</option>
                            <option value="vendor">Antar Vendor (PBMI ke Vendor)</option>
                        </select>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label fw-bold">Gudang Asal (Yang Mengeluarkan)</label>
                        <select name="gudang_asal" id="gudang_asal" class="form-select" required onchange="syncGudangTujuan()">
                            <?php foreach ($daftarGudang as $g): ?>
                                <?php if (hasGudangAccess($g, $gudang_akses, $user_role)):
                                    $uListAsal = !empty($gudangUserMap[$g]) ? ' (User: ' . implode(', ', $gudangUserMap[$g]) . ')' : '';
                                ?>
                                    <option value="<?= htmlspecialchars($g) ?>"><?= htmlspecialchars($g . $uListAsal) ?></option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-md-6" id="box_gudang_tujuan">
                        <label class="form-label fw-bold">Gudang Tujuan (Berdasarkan User Gudang)</label>
                        <select name="gudang_tujuan" id="gudang_tujuan" class="form-select">
                            <option value="">-- Pilih Gudang Tujuan --</option>
                            <?php foreach ($daftarGudang as $g):
                                $uList = !empty($gudangUserMap[$g]) ? ' (User: ' . implode(', ', $gudangUserMap[$g]) . ')' : '';
                            ?>
                                <option value="<?= htmlspecialchars($g) ?>"><?= htmlspecialchars($g . $uList) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-md-6 d-none" id="box_vendor_tujuan">
                        <label class="form-label fw-bold">Nama Vendor Tujuan</label>
                        <input type="text" name="vendor_tujuan" class="form-control" placeholder="Contoh: PT Fiber Mitra Nusantara">
                    </div>
                    <div class="col-md-6 d-none" id="box_pic_vendor">
                        <label class="form-label fw-bold">PIC / Penerima Vendor</label>
                        <input type="text" name="pic_vendor" class="form-control" placeholder="Nama PIC / No. HP Vendor">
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
                        <input type="text" name="cluster_site" class="form-control" placeholder="Contoh: SF DUSUN STASIUN SUKOMULYO">
                    </div>

                    <div class="col-md-6" id="box_estimasi_kembali">
                        <label class="form-label fw-bold">Estimasi Tanggal Pengembalian</label>
                        <input type="date" name="estimasi_kembali" class="form-control">
                    </div>

                    <div class="col-12">
                        <label class="form-label fw-bold">Keperluan / Keterangan BAST</label>
                        <input type="text" name="keperluan" class="form-control" placeholder="Contoh: Peminjaman / transfer material urgent rollout cluster...">
                    </div>
                </div>

                <div class="d-flex justify-content-between align-items-center mb-2">
                    <label class="fw-bold mb-0">Daftar Material BAST</label>
                    <button type="button" class="btn btn-sm btn-outline-success" onclick="tambahBarisMaterial()">
                        <i class="bi bi-plus-lg me-1"></i>Tambah Baris
                    </button>
                </div>
                <table class="table table-bordered table-sm" id="tabelItemPinjam">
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
                                    <?php foreach ($materials as $m): ?>
                                        <option value="<?= $m['id'] ?>"><?= htmlspecialchars($m['nama_barang']) ?> (<?= htmlspecialchars($m['satuan']) ?>)</option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td><input type="number" name="jumlah[]" class="form-control form-control-sm text-center" min="1" required></td>
                            <td><input type="text" name="keterangan_item[]" class="form-control form-control-sm" placeholder="Opsional"></td>
                            <td class="text-center"><button type="button" class="btn btn-sm btn-outline-danger" onclick="hapusBaris(this)"><i class="bi bi-trash"></i></button></td>
                        </tr>
                    </tbody>
                </table>

                <div class="border rounded p-3 bg-light mt-3">
                    <div class="row g-2 align-items-end mb-2">
                        <div class="col-md-6">
                            <label class="form-label fw-bold mb-1">Nama Operator Gudang Asal (TTD 1)</label>
                            <input type="text" name="ttd1_nama" class="form-control form-control-sm" value="<?= htmlspecialchars($user_nama) ?>" required>
                        </div>
                        <div class="col-md-6 text-md-end">
                            <div class="btn-group btn-group-sm" role="group">
                                <button type="button" id="btnModeDrawCreate" class="btn btn-primary active" onclick="sigCreate.setMode('draw')">
                                    <i class="bi bi-pen me-1"></i>Goreskan TTD
                                </button>
                                <button type="button" id="btnModeUploadCreate" class="btn btn-outline-primary" onclick="sigCreate.setMode('upload')">
                                    <i class="bi bi-upload me-1"></i>Upload Gambar TTD
                                </button>
                            </div>
                        </div>
                    </div>

                    <div id="boxDrawCreate">
                        <canvas id="canvasCreate" class="sig-canvas"></canvas>
                        <div class="d-flex justify-content-between align-items-center mt-1">
                            <small class="text-muted">Goreskan tanda tangan Operator Gudang Asal di atas.</small>
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="sigCreate.clear()">
                                <i class="bi bi-eraser me-1"></i>Bersihkan TTD
                            </button>
                        </div>
                    </div>

                    <div id="boxUploadCreate" class="d-none">
                        <input type="file" id="fileUploadCreate" class="form-control form-control-sm mb-2" accept="image/png, image/jpeg, image/webp" onchange="sigCreate.handleFile(this)">
                        <div class="sig-preview-box">
                            <span id="placeholderUploadCreate" class="text-muted small"><i class="bi bi-image me-1"></i>Belum ada gambar TTD dipilih (PNG / JPG)</span>
                            <img id="previewUploadCreate" src="" alt="Preview TTD" class="d-none">
                        </div>
                        <div class="d-flex justify-content-between align-items-center mt-1">
                            <small class="text-muted">Gunakan gambar tanda tangan berlatar putih/transparan.</small>
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="sigCreate.clear()">
                                <i class="bi bi-trash me-1"></i>Hapus Gambar
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary fw-bold"><i class="bi bi-save me-1"></i>Simpan & TTD Operator Asal</button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL 2: TANDA TANGAN APPROVAL LANJUTAN (BISA GORES / UPLOAD GAMBAR)      -->
<!-- ========================================================================= -->
<div class="modal fade" id="modalApproveTTD" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" class="modal-content" onsubmit="return submitFormApprove()">
            <input type="hidden" name="aksi" value="approve_ttd">
            <input type="hidden" name="kode_trx" id="app_kode_trx">
            <input type="hidden" name="step" id="app_step">
            <input type="hidden" name="ttd_image" id="app_ttd_image">

            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title fw-bold" id="app_modal_title">Pengesahan Tanda Tangan</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold">Nama Penandatangan</label>
                    <input type="text" name="ttd_nama" class="form-control" value="<?= htmlspecialchars($user_nama) ?>" required>
                </div>

                <div class="d-flex justify-content-between align-items-center mb-2">
                    <label class="form-label fw-bold mb-0">Tanda Tangan Digital</label>
                    <div class="btn-group btn-group-sm" role="group">
                        <button type="button" id="btnModeDrawApprove" class="btn btn-dark active" onclick="sigApprove.setMode('draw')">
                            <i class="bi bi-pen me-1"></i>Gores TTD
                        </button>
                        <button type="button" id="btnModeUploadApprove" class="btn btn-outline-dark" onclick="sigApprove.setMode('upload')">
                            <i class="bi bi-upload me-1"></i>Upload Gambar
                        </button>
                    </div>
                </div>

                <div id="boxDrawApprove">
                    <canvas id="canvasApprove" class="sig-canvas"></canvas>
                    <div class="text-end mt-1">
                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="sigApprove.clear()">
                            <i class="bi bi-eraser me-1"></i>Hapus TTD
                        </button>
                    </div>
                </div>

                <div id="boxUploadApprove" class="d-none">
                    <input type="file" id="fileUploadApprove" class="form-control form-control-sm mb-2" accept="image/png, image/jpeg, image/webp" onchange="sigApprove.handleFile(this)">
                    <div class="sig-preview-box">
                        <span id="placeholderUploadApprove" class="text-muted small"><i class="bi bi-image me-1"></i>Belum ada gambar TTD dipilih (PNG / JPG)</span>
                        <img id="previewUploadApprove" src="" alt="Preview TTD" class="d-none">
                    </div>
                    <div class="text-end mt-1">
                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="sigApprove.clear()">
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

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
function toggleJenisBast() {
    const jenisBast = document.getElementById('jenis_bast').value;
    document.getElementById('box_estimasi_kembali').classList.toggle('d-none', jenisBast !== 'peminjaman');
}

function toggleJenisPinjam() {
    const jenis = document.getElementById('jenis_pinjam').value;
    document.getElementById('box_gudang_tujuan').classList.toggle('d-none', jenis !== 'regional');
    document.getElementById('box_vendor_tujuan').classList.toggle('d-none', jenis !== 'vendor');
    document.getElementById('box_pic_vendor').classList.toggle('d-none', jenis !== 'vendor');
}

function syncGudangTujuan() {
    const asalSelect = document.getElementById('gudang_asal');
    const tujSelect  = document.getElementById('gudang_tujuan');
    if (!asalSelect || !tujSelect) return;

    const asalVal = asalSelect.value;
    Array.from(tujSelect.options).forEach(opt => {
        if (opt.value !== '' && opt.value === asalVal) {
            opt.disabled = true;
            if (tujSelect.value === asalVal) {
                tujSelect.value = '';
            }
        } else {
            opt.disabled = false;
        }
    });
}

function filterJenisBast(kategori, btn) {
    btn.parentElement.querySelectorAll('.btn').forEach(b => b.classList.remove('active'));
    btn.classList.add('active');
    document.querySelectorAll('.row-bast-item').forEach(row => {
        const jb = row.getAttribute('data-jenis-bast');
        row.style.display = (kategori === 'all' || jb === kategori) ? '' : 'none';
    });
}

function tambahBarisMaterial() {
    const tbody = document.querySelector('#tabelItemPinjam tbody');
    const firstRow = tbody.querySelector('tr');
    const clone = firstRow.cloneNode(true);
    clone.querySelector('select').value = '';
    clone.querySelector('input[type="number"]').value = '';
    clone.querySelector('input[type="text"]').value = '';
    tbody.appendChild(clone);
}

function hapusBaris(btn) {
    const tbody = document.querySelector('#tabelItemPinjam tbody');
    if (tbody.querySelectorAll('tr').length > 1) {
        btn.closest('tr').remove();
    }
}

function initSigManager(cfg) {
    const canvas      = document.getElementById(cfg.canvasId);
    const ctx         = canvas.getContext('2d');
    const boxDraw     = document.getElementById(cfg.boxDrawId);
    const boxUpload   = document.getElementById(cfg.boxUploadId);
    const btnDraw     = document.getElementById(cfg.btnDrawId);
    const btnUpload   = document.getElementById(cfg.btnUploadId);
    const fileInput   = document.getElementById(cfg.fileInputId);
    const previewImg  = document.getElementById(cfg.previewImgId);
    const placeholder = document.getElementById(cfg.placeholderId);

    let mode = 'draw';
    let drawing = false;
    let hasStroke = false;
    let uploadedDataUrl = '';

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
        const clientX = e.touches ? e.touches[0].clientX : e.clientX;
        const clientY = e.touches ? e.touches[0].clientY : e.clientY;
        return { x: clientX - rect.left, y: clientY - rect.top };
    }

    canvas.addEventListener('mousedown', e => { drawing = true; hasStroke = true; const p = getPos(e); ctx.beginPath(); ctx.moveTo(p.x, p.y); });
    canvas.addEventListener('mousemove', e => { if (!drawing) return; const p = getPos(e); ctx.lineTo(p.x, p.y); ctx.stroke(); });
    window.addEventListener('mouseup', () => { drawing = false; });

    canvas.addEventListener('touchstart', e => { e.preventDefault(); drawing = true; hasStroke = true; const p = getPos(e); ctx.beginPath(); ctx.moveTo(p.x, p.y); }, { passive: false });
    canvas.addEventListener('touchmove', e => { e.preventDefault(); if (!drawing) return; const p = getPos(e); ctx.lineTo(p.x, p.y); ctx.stroke(); }, { passive: false });
    canvas.addEventListener('touchend', () => { drawing = false; });

    function setMode(newMode) {
        mode = newMode;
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
        if (!file.type.startsWith('image/')) {
            alert('File harus berupa gambar (PNG, JPG, atau WEBP).');
            input.value = '';
            return;
        }
        const reader = new FileReader();
        reader.onload = function(evt) {
            const img = new Image();
            img.onload = function() {
                const maxW = 500, maxH = 220;
                let w = img.width, h = img.height;
                if (w > maxW || h > maxH) {
                    const ratio = Math.min(maxW / w, maxH / h);
                    w = Math.round(w * ratio);
                    h = Math.round(h * ratio);
                }
                const tmpCanvas = document.createElement('canvas');
                tmpCanvas.width = w;
                tmpCanvas.height = h;
                const tmpCtx = tmpCanvas.getContext('2d');
                tmpCtx.drawImage(img, 0, 0, w, h);

                uploadedDataUrl = tmpCanvas.toDataURL('image/png');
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
        if (previewImg) {
            previewImg.src = '';
            previewImg.classList.add('d-none');
        }
        if (placeholder) placeholder.classList.remove('d-none');
    }

    function isEmpty() {
        return mode === 'draw' ? !hasStroke : uploadedDataUrl === '';
    }

    function getDataURL() {
        return mode === 'draw' ? canvas.toDataURL('image/png') : uploadedDataUrl;
    }

    return { resize, setMode, handleFile, clear, isEmpty, getDataURL };
}

const sigCreate = initSigManager({
    canvasId: 'canvasCreate',
    boxDrawId: 'boxDrawCreate',
    boxUploadId: 'boxUploadCreate',
    btnDrawId: 'btnModeDrawCreate',
    btnUploadId: 'btnModeUploadCreate',
    fileInputId: 'fileUploadCreate',
    previewImgId: 'previewUploadCreate',
    placeholderId: 'placeholderUploadCreate',
    activeClass: 'btn-primary',
    outlineClass: 'btn-outline-primary'
});

const sigApprove = initSigManager({
    canvasId: 'canvasApprove',
    boxDrawId: 'boxDrawApprove',
    boxUploadId: 'boxUploadApprove',
    btnDrawId: 'btnModeDrawApprove',
    btnUploadId: 'btnModeUploadApprove',
    fileInputId: 'fileUploadApprove',
    previewImgId: 'previewUploadApprove',
    placeholderId: 'placeholderUploadApprove',
    activeClass: 'btn-dark',
    outlineClass: 'btn-outline-dark'
});

const modalBuatEl = document.getElementById('modalBuatPinjam');
if (modalBuatEl) {
    modalBuatEl.addEventListener('shown.bs.modal', () => {
        sigCreate.resize();
        syncGudangTujuan();
    });
}
document.getElementById('modalApproveTTD').addEventListener('shown.bs.modal', () => sigApprove.resize());

function submitFormBuat() {
    if (sigCreate.isEmpty()) {
        alert('Silakan bubuhkan tanda tangan atau upload gambar tanda tangan Operator Gudang Asal terlebih dahulu.');
        return false;
    }
    document.getElementById('ttd1_image').value = sigCreate.getDataURL();
    return true;
}

function openApproveModal(kode, step, title) {
    document.getElementById('app_kode_trx').value = kode;
    document.getElementById('app_step').value = step;
    document.getElementById('app_modal_title').innerText = title;
    sigApprove.clear();
    sigApprove.setMode('draw');
    new bootstrap.Modal(document.getElementById('modalApproveTTD')).show();
}

function submitFormApprove() {
    if (sigApprove.isEmpty()) {
        alert('Silakan bubuhkan tanda tangan digital atau upload gambar tanda tangan terlebih dahulu.');
        return false;
    }
    document.getElementById('app_ttd_image').value = sigApprove.getDataURL();
    return true;
}
</script>
</body>
</html>