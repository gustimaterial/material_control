<?php
ob_start();
session_start();
require 'koneksi.php';

if (!isset($_SESSION['user_id'])) {
    if (ob_get_length())
        ob_end_clean();
    http_response_code(401);
    exit;
}

$action = strtolower(trim($_GET['action'] ?? ''));
$user_id = (int) ($_SESSION['user_id'] ?? 0);
$user_username = $_SESSION['username'] ?? '';
$user_nama = $_SESSION['nama_lengkap'] ?? 'User';
$user_role = strtolower(trim($_SESSION['role'] ?? 'viewer'));
$user_gudang = $_SESSION['id_gudang'] ?? 'PROBOLINGGO';

// Sinkronisasi data user terbaru dari DB
if ($user_id > 0) {
    try {
        $stMe = $pdo->prepare("SELECT username, nama_lengkap, role, id_gudang FROM users WHERE id = ?");
        $stMe->execute([$user_id]);
        if ($me = $stMe->fetch(PDO::FETCH_ASSOC)) {
            $_SESSION['username'] = $user_username = $me['username'];
            $_SESSION['nama_lengkap'] = $user_nama = $me['nama_lengkap'];
            $_SESSION['role'] = $user_role = strtolower(trim($me['role']));
            $_SESSION['id_gudang'] = $user_gudang = $me['id_gudang'];
        }
    } catch (Exception $e) {
        
    }
}

function e($v): string {
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

function done(string $msg = 'OK'): void {
    if (ob_get_length())
        ob_clean();
    echo $msg;
    exit;
}

function isAdminRole(string $role): bool {
    return in_array(strtolower(trim($role)), ['admin', 'superadmin', 'super admin', 'administrator', 'kepala_gudang_pusat']);
}

function hasColumn(PDO $pdo, string $table, string $column): bool {
    try {
        $st = $pdo->query("SHOW COLUMNS FROM `$table` LIKE '$column'");
        return $st && $st->fetch(PDO::FETCH_ASSOC) !== false;
    } catch (Exception $e) {
        return false;
    }
}

function ensureAuditTables(PDO $pdo): void {
    static $checked = false;
    if ($checked)
        return;
    $checked = true;

    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `audit_gudang_lock` (
            `id_gudang` VARCHAR(50) NOT NULL PRIMARY KEY,
            `is_locked` TINYINT(1) NOT NULL DEFAULT 0,
            `keterangan` VARCHAR(255) NULL,
            `updated_by` VARCHAR(100) NULL,
            `updated_at` DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e) {
        
    }

    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `audit_log` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL DEFAULT 0,
            `username` VARCHAR(100) NOT NULL DEFAULT '-',
            `nama_lengkap` VARCHAR(150) NOT NULL DEFAULT 'User',
            `role` VARCHAR(50) NOT NULL DEFAULT '-',
            `id_gudang` VARCHAR(100) NOT NULL DEFAULT '-',
            `aksi` VARCHAR(30) NOT NULL,
            `modul` VARCHAR(50) NOT NULL,
            `referensi` VARCHAR(100) NOT NULL DEFAULT '-',
            `keterangan` TEXT NULL,
            `ip_address` VARCHAR(45) NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_gudang` (`id_gudang`),
            INDEX `idx_user` (`username`),
            INDEX `idx_created` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e) {
        
    }
}

// Migrasi skema otomatis 1x per sesi
if (empty($_SESSION['schema_v2'])) {
    ensureAuditTables($pdo);
    try {
        $pdo->exec("ALTER TABLE users MODIFY COLUMN role VARCHAR(50) NOT NULL DEFAULT 'operator'");
        if (!hasColumn($pdo, 'users', 'ttd_default'))
            $pdo->exec("ALTER TABLE users ADD COLUMN ttd_default LONGTEXT NULL");
        if (!hasColumn($pdo, 'material', 'kategori'))
            $pdo->exec("ALTER TABLE material ADD COLUMN kategori VARCHAR(100) NULL DEFAULT 'Umum'");
        if (!hasColumn($pdo, 'profil_pemakai', 'id_gudang')) {
            $pdo->exec("ALTER TABLE profil_pemakai ADD COLUMN id_gudang VARCHAR(50) NOT NULL DEFAULT 'PROBOLINGGO'");
            $pdo->exec("UPDATE profil_pemakai p SET p.id_gudang = COALESCE((SELECT k.id_gudang FROM barang_keluar k WHERE k.id_profil = p.id ORDER BY k.id DESC LIMIT 1), 'PROBOLINGGO')");
        }
        $cols = [
            'status_approval' => "VARCHAR(50) NOT NULL DEFAULT 'Pending Operator'",
            'jam_trx' => "VARCHAR(20) NULL",
            'created_by' => "VARCHAR(100) NULL",
            'ttd_waspang_nama' => "VARCHAR(100) NULL, ADD COLUMN ttd_waspang_image LONGTEXT NULL",
            'ttd_operator_nama' => "VARCHAR(100) NULL, ADD COLUMN ttd_operator_image LONGTEXT NULL",
            'ttd_mandor_nama' => "VARCHAR(100) NULL, ADD COLUMN ttd_mandor_image LONGTEXT NULL",
            'ttd1_nama' => "VARCHAR(100) NULL, ADD COLUMN ttd1_jabatan VARCHAR(100) NULL, ADD COLUMN ttd1_tanggal DATE NULL, ADD COLUMN ttd1_isi TEXT NULL, ADD COLUMN ttd1_image LONGTEXT NULL",
            'ttd2_nama' => "VARCHAR(100) NULL, ADD COLUMN ttd2_jabatan VARCHAR(100) NULL, ADD COLUMN ttd2_tanggal DATE NULL, ADD COLUMN ttd2_isi TEXT NULL, ADD COLUMN ttd2_image LONGTEXT NULL",
            'admin_verified_by' => "VARCHAR(100) NULL, ADD COLUMN admin_verified_at DATETIME NULL",
        ];
        foreach (['barang_masuk', 'barang_keluar'] as $tbl) {
            foreach ($cols as $c => $def) {
                if (!hasColumn($pdo, $tbl, $c))
                    $pdo->exec("ALTER TABLE `$tbl` ADD COLUMN $c $def");
            }
            $pdo->exec("UPDATE `$tbl` SET status_approval = 'Pending Operator' WHERE status_approval IS NULL OR TRIM(status_approval) IN ('', 'Pending', 'Pending Admin', 'Draft', 'Menunggu Operator')");
            $pdo->exec("UPDATE `$tbl` SET status_approval = 'Pending Kepala Gudang' WHERE status_approval LIKE 'Pending Kepala%' AND status_approval != 'Pending Kepala Gudang'");
        }
    } catch (Exception $e) {
        
    }
    $_SESSION['schema_v2'] = 1;
}

function logAudit(PDO $pdo, string $aksi, string $modul, string $ref = '-', string $ket = '', string $gdg = ''): void {
    global $user_id, $user_username, $user_nama, $user_role, $user_gudang;
    ensureAuditTables($pdo);
    try {
        $pdo->prepare("INSERT INTO audit_log (user_id, username, nama_lengkap, role, id_gudang, aksi, modul, referensi, keterangan, ip_address) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$user_id, $user_username ?: '-', $user_nama, $user_role, strtoupper($gdg ?: $user_gudang), strtoupper($aksi), $modul, $ref, $ket, $_SERVER['REMOTE_ADDR'] ?? '-']);
    } catch (Exception $e) {
        
    }
}

function getLockedGudangMap(PDO $pdo): array {
    ensureAuditTables($pdo);
    try {
        return $pdo->query("SELECT UPPER(id_gudang), is_locked FROM audit_gudang_lock WHERE is_locked = 1")->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (Exception $e) {
        return [];
    }
}

function checkGudangLocked(PDO $pdo, string $gdg, bool $isAdmin): void {
    if ($isAdmin)
        return;
    $locks = getLockedGudangMap($pdo);
    $g = strtoupper(trim($gdg));
    if (!empty($locks[$g]) || !empty($locks['ALL'])) {
        done("TRANSAKSI DITOLAK: Gudang $g sedang dikunci selama Audit Material HO Onsite.");
    }
}

function normalizeStatus(?string $raw, ?string $opImg = null): string {
    $st = trim((string) $raw);
    if ($st === '' || in_array(strtolower($st), ['pending', 'pending admin', 'draft', 'menunggu operator', 'pending operator'])) {
        return 'Pending Operator';
    }
    if (stripos($st, 'Pending Kepala') === 0)
        return 'Pending Kepala Gudang';
    if ($st === 'Pending PM')
        return 'Pending Diperiksa PM BMI';
    $skipOpCheck = ['Approved', 'Pending RPM', 'Pending Disetujui RPM', 'Pending Diperiksa PM BMI', 'Pending TTD Vendor'];
    if (!in_array($st, $skipOpCheck) && trim((string) $opImg) === '')
        return 'Pending Operator';
    return $st;
}

function getDaftarGudang(PDO $pdo): array {
    $list = ['PUSAT', 'PROBOLINGGO'];
    $queries = [
        "SELECT DISTINCT id_gudang AS g FROM stok_gudang WHERE id_gudang IS NOT NULL AND id_gudang != ''",
        "SELECT id_gudang AS g FROM users WHERE id_gudang IS NOT NULL AND id_gudang != ''",
        "SELECT DISTINCT id_gudang AS g FROM profil_pemakai WHERE id_gudang IS NOT NULL AND id_gudang != ''"
    ];
    foreach ($queries as $q) {
        try {
            foreach ($pdo->query($q)->fetchAll(PDO::FETCH_COLUMN) as $raw) {
                foreach (explode(',', (string) $raw) as $part) {
                    $g = strtoupper(trim($part));
                    if ($g !== '' && !in_array($g, $list))
                        $list[] = $g;
                }
            }
        } catch (Exception $e) {
            
        }
    }
    sort($list);
    return $list;
}

function getGudangAkses(PDO $pdo, string $role, string $idGudangStr): array {
    $r = strtolower(trim($role));
    $arr = array_values(array_unique(array_filter(array_map(fn($v) => strtoupper(trim($v)), explode(',', $idGudangStr)))));
    if (isAdminRole($r) || in_array($r, ['kepala_gudang', 'kepala gudang', 'kagud', 'pm', 'pm_bmi', 'project_manager']) || in_array('PUSAT', $arr)) {
        return getDaftarGudang($pdo);
    }
    return empty($arr) ? ['PROBOLINGGO'] : $arr;
}

function resolveSignerStage(string $role): string {
    $r = strtolower(trim($role));
    if (in_array($r, ['operator', 'operator_gudang', 'admin_gudang', 'admin_material']))
        return 'operator';
    if (in_array($r, ['rpm', 'rpm_bmi', 'korlap']))
        return 'rpm';
    if (in_array($r, ['pm', 'pm_bmi', 'project_manager']))
        return 'pm';
    if (isAdminRole($r) || in_array($r, ['kepala_gudang', 'kepala gudang', 'kagud']))
        return 'kepala_gudang';
    return 'none';
}

function processUploadedImage(string $field): ?string {
    if (!isset($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE)
        return null;
    if ($_FILES[$field]['error'] !== UPLOAD_ERR_OK)
        throw new Exception("Gagal upload gambar ($field).");
    if ($_FILES[$field]['size'] > 2 * 1024 * 1024)
        throw new Exception("Ukuran gambar maksimal 2 MB.");
    $info = @getimagesize($_FILES[$field]['tmp_name']);
    $mime = $info['mime'] ?? '';
    if (!$info || !in_array($mime, ['image/png', 'image/jpeg', 'image/webp'])) {
        throw new Exception("Format gambar harus PNG, JPG, atau WEBP.");
    }
    return 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($_FILES[$field]['tmp_name']));
}

function ensureEvidenceColumn(PDO $pdo): void {
    static $done = false;
    if ($done)
        return;
    $done = true;
    try {
        foreach (['barang_masuk', 'barang_keluar'] as $tbl) {
            if (!hasColumn($pdo, $tbl, 'evidence_image')) {
                $pdo->exec("ALTER TABLE `$tbl` ADD COLUMN `evidence_image` LONGTEXT NULL");
            }
        }
    } catch (Exception $e) {
        
    }
}

function processEvidenceUploads(string $field = 'evidence_files', int $maxFiles = 5): array {
    if (!isset($_FILES[$field]) || !is_array($_FILES[$field]['name'])) {
        return [];
    }
    $results = [];
    $total = count($_FILES[$field]['name']);
    for ($i = 0; $i < $total; $i++) {
        $err = $_FILES[$field]['error'][$i] ?? UPLOAD_ERR_NO_FILE;
        if ($err === UPLOAD_ERR_NO_FILE)
            continue;
        if ($err !== UPLOAD_ERR_OK) {
            throw new Exception("Gagal mengunggah foto evidence ke-" . ($i + 1) . ".");
        }
        if (count($results) >= $maxFiles) {
            throw new Exception("Maksimal $maxFiles foto evidence per transaksi.");
        }
        $tmp = $_FILES[$field]['tmp_name'][$i];
        $size = (int) ($_FILES[$field]['size'][$i] ?? 0);
        if ($size > 15 * 1024 * 1024) {
            throw new Exception("Ukuran file mentah maksimal 15 MB per foto.");
        }
        $info = @getimagesize($tmp);
        $mime = $info['mime'] ?? '';
        if (!$info || !in_array($mime, ['image/png', 'image/jpeg', 'image/webp'])) {
            throw new Exception("Format foto evidence harus JPG, PNG, atau WEBP.");
        }

        // Batasi resolusi sisi terpanjang maksimal 800px (proporsional/utuh) & kompres ke JPEG 72%
        $rawBytes = file_get_contents($tmp);
        if (function_exists('imagecreatefromstring')) {
            $src = @imagecreatefromstring($rawBytes);
            if ($src) {
                $w = imagesx($src);
                $h = imagesy($src);
                $maxDim = 800;
                if ($w > $maxDim || $h > $maxDim) {
                    if ($w >= $h) {
                        $newW = $maxDim;
                        $newH = max(1, (int) round($h * ($maxDim / $w)));
                    } else {
                        $newH = $maxDim;
                        $newW = max(1, (int) round($w * ($maxDim / $h)));
                    }
                    $dst = imagecreatetruecolor($newW, $newH);
                    $bg = imagecolorallocate($dst, 255, 255, 255);
                    imagefill($dst, 0, 0, $bg);
                    imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $w, $h);
                    imagedestroy($src);
                    $src = $dst;
                }
                ob_start();
                imagejpeg($src, null, 72);
                $compressed = ob_get_clean();
                imagedestroy($src);
                if ($compressed) {
                    $rawBytes = $compressed;
                    $mime = 'image/jpeg';
                }
            }
        }
        $results[] = 'data:' . $mime . ';base64,' . base64_encode($rawBytes);
    }
    return $results;
}

function renderEvidenceSection(array $evList, string $kode_trx, string $jenis_trx, bool $canUpload = true): string {
    $jsOpen = "var s=this.getAttribute('data-src');var d=document.createElement('div');d.style.cssText='position:fixed;inset:0;background:rgba(0,0,0,0.9);z-index:99999;display:flex;flex-direction:column;align-items:center;justify-content:center;padding:12px;cursor:zoom-out;';d.onclick=function(){d.remove();};var im=document.createElement('img');im.src=s;im.style.cssText='max-width:96vw;max-height:86vh;width:auto;height:auto;border-radius:8px;background:#fff;box-shadow:0 4px 25px rgba(0,0,0,0.6);object-fit:contain;';var bt=document.createElement('button');bt.type='button';bt.className='btn btn-light btn-sm fw-bold mt-3';bt.textContent='✕ Tutup Preview';d.appendChild(im);d.appendChild(bt);document.body.appendChild(d);";
    ob_start();
    ?>
    <div class="card border-0 shadow-sm mb-3">
        <div class="card-header bg-light fw-bold small d-flex justify-content-between align-items-center">
            <span><i class="bi bi-camera-fill text-primary me-1"></i>Foto Evidence Dokumentasi Material</span>
            <span class="badge bg-primary"><?= count($evList) ?> Foto</span>
        </div>
        <div class="card-body">
            <?php if (empty($evList)): ?>
                <div class="text-muted small fst-italic mb-2">Belum ada foto evidence yang dilampirkan pada transaksi ini.</div>
                <?php else: ?>
                <div class="row g-2 mb-3">
        <?php foreach ($evList as $idx => $imgSrc): ?>
                        <div class="col-6 col-sm-4 col-md-3">
                            <div class="border rounded p-1 bg-white text-center h-100 d-flex flex-column justify-content-between">
                                <div class="bg-light rounded d-flex align-items-center justify-content-center" style="height:160px; overflow:hidden;">
                                    <img src="<?= e($imgSrc) ?>"
                                         data-src="<?= e($imgSrc) ?>"
                                         onclick="<?= e($jsOpen) ?>"
                                         style="max-width:100%; max-height:100%; width:auto; height:auto; object-fit:contain; cursor:zoom-in;"
                                         title="Klik untuk melihat ukuran penuh">
                                </div>
                                <div class="small text-muted mt-1">
                                    Evidence #<?= $idx + 1 ?> ·
                                    <a href="javascript:void(0)" data-src="<?= e($imgSrc) ?>" onclick="<?= e($jsOpen) ?>" class="text-decoration-none fw-bold">Lihat Utuh</a>
                                </div>
                            </div>
                        </div>
                <?php endforeach; ?>
                </div>
            <?php endif; ?>

    <?php if ($canUpload && count($evList) < 5): ?>
                <form class="border-top pt-2 mt-1" enctype="multipart/form-data" onsubmit="return submitForm(this, 'upload_evidence')">
                    <input type="hidden" name="kode_trx" value="<?= e($kode_trx) ?>">
                    <input type="hidden" name="jenis_trx" value="<?= e($jenis_trx) ?>">
                    <label class="form-label small fw-bold mb-1"><i class="bi bi-plus-circle me-1"></i>Tambah Foto Evidence (Maks. 5 foto, otomatis resize 800px)</label>
                    <div class="input-group input-group-sm">
                        <input type="file" name="evidence_files[]" class="form-control" accept="image/*" multiple required onchange="compressEvidenceInput(this, 'preview_upload_susulan')">
                        <button type="submit" class="btn btn-primary fw-bold"><i class="bi bi-upload me-1"></i>Unggah</button>
                    </div>
                    <div id="preview_upload_susulan" class="d-flex flex-wrap gap-2 mt-2"></div>
                </form>
    <?php endif; ?>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

function badgeStatus(string $status): string {
    $st = normalizeStatus($status);
    return match ($st) {
        'Approved' => '<span class="badge bg-success"><i class="bi bi-check-circle-fill me-1"></i>Approved</span>',
        'Pending Kepala Gudang' => '<span class="badge bg-info text-dark"><i class="bi bi-pen-fill me-1"></i>Menunggu Ka. Gudang</span>',
        'Pending RPM', 'Pending Disetujui RPM' => '<span class="badge bg-warning text-dark"><i class="bi bi-pen me-1"></i>Menunggu RPM</span>',
        'Pending Diperiksa PM BMI' => '<span class="badge bg-primary"><i class="bi bi-pen-fill me-1"></i>Menunggu PM BMI</span>',
        'Pending TTD Vendor' => '<span class="badge bg-secondary"><i class="bi bi-pen me-1"></i>Menunggu TTD Vendor</span>',
        default => '<span class="badge bg-danger"><i class="bi bi-exclamation-circle me-1"></i>Menunggu Operator</span>',
    };
}

function btnExportTrx(string $kode_trx, bool $withLabel = false): string {
    $q = urlencode($kode_trx);
    if ($withLabel) {
        return '
        <div class="btn-group btn-group-sm shadow-sm">
            <a href="export_template.php?kode_trx=' . $q . '" class="btn btn-primary" title="Export Word"><i class="bi bi-file-earmark-word me-1"></i>Word</a>
            <a href="export_excel.php?kode_trx=' . $q . '" class="btn btn-success" title="Export Excel"><i class="bi bi-file-earmark-excel me-1"></i>Excel</a>
            <a href="export_pdf.php?kode_trx=' . $q . '" target="_blank" class="btn btn-danger" title="Export PDF"><i class="bi bi-file-earmark-pdf me-1"></i>PDF</a>
        </div>';
    }
    return '
    <a href="export_template.php?kode_trx=' . $q . '" class="btn btn-outline-primary btn-sm py-0 px-1" title="Export Word"><i class="bi bi-file-earmark-word"></i></a>
    <a href="export_excel.php?kode_trx=' . $q . '" class="btn btn-outline-success btn-sm py-0 px-1" title="Export Excel"><i class="bi bi-file-earmark-excel"></i></a>
    <a href="export_pdf.php?kode_trx=' . $q . '" target="_blank" class="btn btn-outline-danger btn-sm py-0 px-1" title="Export PDF"><i class="bi bi-file-earmark-pdf"></i></a>';
}

if (!function_exists('ensureEvidenceColumn')) {

    function ensureEvidenceColumn(PDO $pdo): void {
        static $done = false;
        if ($done)
            return;
        $done = true;
        try {
            foreach (['barang_masuk', 'barang_keluar'] as $tbl) {
                if (!hasColumn($pdo, $tbl, 'evidence_image')) {
                    $pdo->exec("ALTER TABLE `$tbl` ADD COLUMN `evidence_image` LONGTEXT NULL");
                }
            }
        } catch (Exception $e) {
            
        }
    }

}

if (!function_exists('processEvidenceUploads')) {

    function processEvidenceUploads(string $field = 'evidence_files', int $maxFiles = 5): array {
        if (!isset($_FILES[$field]) || !is_array($_FILES[$field]['name'])) {
            return [];
        }
        $results = [];
        $total = count($_FILES[$field]['name']);
        for ($i = 0; $i < $total; $i++) {
            $err = $_FILES[$field]['error'][$i] ?? UPLOAD_ERR_NO_FILE;
            if ($err === UPLOAD_ERR_NO_FILE)
                continue;
            if ($err !== UPLOAD_ERR_OK) {
                throw new Exception("Gagal mengunggah foto evidence ke-" . ($i + 1) . ".");
            }
            if (count($results) >= $maxFiles) {
                throw new Exception("Maksimal $maxFiles foto evidence per transaksi.");
            }
            $tmp = $_FILES[$field]['tmp_name'][$i];
            $size = (int) ($_FILES[$field]['size'][$i] ?? 0);
            if ($size > 15 * 1024 * 1024) {
                throw new Exception("Ukuran file mentah maksimal 15 MB per foto.");
            }
            $info = @getimagesize($tmp);
            $mime = $info['mime'] ?? '';
            if (!$info || !in_array($mime, ['image/png', 'image/jpeg', 'image/webp'])) {
                throw new Exception("Format foto evidence harus JPG, PNG, atau WEBP.");
            }

            $rawBytes = file_get_contents($tmp);
            if (function_exists('imagecreatefromstring')) {
                $src = @imagecreatefromstring($rawBytes);
                if ($src) {
                    $w = imagesx($src);
                    $h = imagesy($src);
                    $maxDim = 800;
                    if ($w > $maxDim || $h > $maxDim) {
                        if ($w >= $h) {
                            $newW = $maxDim;
                            $newH = max(1, (int) round($h * ($maxDim / $w)));
                        } else {
                            $newH = $maxDim;
                            $newW = max(1, (int) round($w * ($maxDim / $h)));
                        }
                        $dst = imagecreatetruecolor($newW, $newH);
                        $bg = imagecolorallocate($dst, 255, 255, 255);
                        imagefill($dst, 0, 0, $bg);
                        imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $w, $h);
                        imagedestroy($src);
                        $src = $dst;
                    }
                    ob_start();
                    imagejpeg($src, null, 72);
                    $compressed = ob_get_clean();
                    imagedestroy($src);
                    if ($compressed) {
                        $rawBytes = $compressed;
                        $mime = 'image/jpeg';
                    }
                }
            }
            $results[] = 'data:' . $mime . ';base64,' . base64_encode($rawBytes);
        }
        return $results;
    }

}

if (!function_exists('parseEvidenceList')) {

    function parseEvidenceList(?string $raw): array {
        $raw = trim((string) $raw);
        if ($raw === '')
            return [];
        if (strpos($raw, 'data:image/') === 0)
            return [$raw];
        $dec = json_decode($raw, true);
        if (is_array($dec)) {
            return array_values(array_filter($dec, fn($v) => is_string($v) && strpos($v, 'data:image/') === 0));
        }
        if (preg_match_all('/data:image\/[a-zA-Z0-9.+-]+;base64,[A-Za-z0-9+\/=]+/', $raw, $m)) {
            return $m[0];
        }
        return [];
    }

}

if (!function_exists('renderEvidenceSection')) {

    function renderEvidenceSection(array $evList, string $kode_trx, string $jenis_trx, bool $canUpload = true): string {
        $jsOpen = "var s=this.getAttribute('data-src');var d=document.createElement('div');d.style.cssText='position:fixed;inset:0;background:rgba(0,0,0,0.9);z-index:99999;display:flex;flex-direction:column;align-items:center;justify-content:center;padding:12px;cursor:zoom-out;';d.onclick=function(){d.remove();};var im=document.createElement('img');im.src=s;im.style.cssText='max-width:96vw;max-height:86vh;width:auto;height:auto;border-radius:8px;background:#fff;box-shadow:0 4px 25px rgba(0,0,0,0.6);object-fit:contain;';var bt=document.createElement('button');bt.type='button';bt.className='btn btn-light btn-sm fw-bold mt-3';bt.textContent='✕ Tutup Preview';d.appendChild(im);d.appendChild(bt);document.body.appendChild(d);";
        ob_start();
        ?>
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-header bg-light fw-bold small d-flex justify-content-between align-items-center">
                <span><i class="bi bi-camera-fill text-primary me-1"></i>Foto Evidence Dokumentasi Material</span>
                <span class="badge bg-primary"><?= count($evList) ?> Foto</span>
            </div>
            <div class="card-body">
        <?php if (empty($evList)): ?>
                    <div class="text-muted small fst-italic mb-2">Belum ada foto evidence yang dilampirkan pada transaksi ini.</div>
        <?php else: ?>
                    <div class="row g-2 mb-3">
                        <?php foreach ($evList as $idx => $imgSrc): ?>
                            <div class="col-6 col-sm-4 col-md-3">
                                <div class="border rounded p-1 bg-white text-center h-100 d-flex flex-column justify-content-between">
                                    <div class="bg-light rounded d-flex align-items-center justify-content-center" style="height:160px; overflow:hidden;">
                                        <img src="<?= e($imgSrc) ?>"
                                             data-src="<?= e($imgSrc) ?>"
                                             onclick="<?= e($jsOpen) ?>"
                                             style="max-width:100%; max-height:100%; width:auto; height:auto; object-fit:contain; cursor:zoom-in;"
                                             title="Klik untuk melihat ukuran penuh">
                                    </div>
                                    <div class="small text-muted mt-1">
                                        Evidence #<?= $idx + 1 ?> ·
                                        <a href="javascript:void(0)" data-src="<?= e($imgSrc) ?>" onclick="<?= e($jsOpen) ?>" class="text-decoration-none fw-bold">Lihat Utuh</a>
                                    </div>
                                </div>
                            </div>
                    <?php endforeach; ?>
                    </div>
        <?php endif; ?>

        <?php if ($canUpload && count($evList) < 5): ?>
                    <form class="border-top pt-2 mt-1" enctype="multipart/form-data" onsubmit="return submitForm(this, 'upload_evidence')">
                        <input type="hidden" name="kode_trx" value="<?= e($kode_trx) ?>">
                        <input type="hidden" name="jenis_trx" value="<?= e($jenis_trx) ?>">
                        <label class="form-label small fw-bold mb-1"><i class="bi bi-plus-circle me-1"></i>Tambah Foto Evidence (Maks. 5 foto, otomatis resize 800px)</label>
                        <div class="input-group input-group-sm">
                            <input type="file" name="evidence_files[]" class="form-control" accept="image/*" multiple required onchange="if(typeof compressEvidenceInput==='function') compressEvidenceInput(this, 'preview_upload_susulan')">
                            <button type="submit" class="btn btn-primary fw-bold"><i class="bi bi-upload me-1"></i>Unggah</button>
                        </div>
                        <div id="preview_upload_susulan" class="d-flex flex-wrap gap-2 mt-2"></div>
                    </form>
        <?php endif; ?>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

}

$is_admin = isAdminRole($user_role);
$is_kagud = in_array($user_role, ['kepala_gudang', 'kepala gudang', 'kagud']);
$gudang_akses = getGudangAkses($pdo, $user_role, $user_gudang);
$signer_stage = resolveSignerStage($user_role);
$all_gudang = getDaftarGudang($pdo);

// =========================================================================
// 1. DASHBOARD / STOK MATERIAL & NOTIFIKASI TTD
// =========================================================================
if ($action === 'dashboard') {
    $selected_gudang = strtoupper(trim($_GET['gudang'] ?? ''));
    if ($selected_gudang !== '' && !in_array($selected_gudang, $gudang_akses))
        $selected_gudang = $gudang_akses[0];
    $lockedMap = getLockedGudangMap($pdo);

    $stageMap = [
        'operator' => [['Pending Operator', '', 'Pending', 'Pending Admin', 'Draft', 'Menunggu Operator'], 'Transaksi Menunggu TTD Awal (Operator, Waspang & Mandor/Subcon)'],
        'rpm' => [['Pending RPM', 'Pending Disetujui RPM'], 'Transaksi Menunggu Pemeriksaan & TTD Anda (RPM)'],
        'pm' => [['Pending Diperiksa PM BMI', 'Pending PM'], 'Dokumen BAST Sudah Disetujui RPM — Menunggu Pemeriksaan & TTD Anda (PM BMI)'],
        'kepala_gudang' => [['Pending Kepala Gudang', 'Pending Kepala Gudan'], 'Transaksi Sudah Di-TTD RPM — Menunggu Persetujuan Akhir Kepala Gudang'],
    ];

    $notif_masuk = $notif_keluar = [];
    $target_statuses = [];
    $notif_label = '';

    if (isset($stageMap[$signer_stage])) {
        [$target_statuses, $notif_label] = $stageMap[$signer_stage];
        $st_ph = implode(',', array_fill(0, count($target_statuses), '?'));
        $gdg_ph = implode(',', array_fill(0, count($gudang_akses), '?'));
        $params = array_merge($target_statuses, $gudang_akses);
        $nullM = ($signer_stage === 'operator') ? " OR status_approval IS NULL" : "";
        $nullK = ($signer_stage === 'operator') ? " OR k.status_approval IS NULL" : "";

        $stM = $pdo->prepare("SELECT kode_trx, id_gudang, tanggal, sumber FROM barang_masuk WHERE (status_approval IN ($st_ph)$nullM) AND id_gudang IN ($gdg_ph) GROUP BY kode_trx, id_gudang, tanggal, sumber ORDER BY tanggal DESC, kode_trx DESC");
        $stM->execute($params);
        $notif_masuk = $stM->fetchAll(PDO::FETCH_ASSOC);

        $stK = $pdo->prepare("SELECT k.kode_trx, k.id_gudang, k.tanggal, COALESCE(p.nama, 'Mandor/Subcon') AS nama_mandor, k.catatan FROM barang_keluar k LEFT JOIN profil_pemakai p ON k.id_profil = p.id WHERE (k.status_approval IN ($st_ph)$nullK) AND k.id_gudang IN ($gdg_ph) GROUP BY k.kode_trx, k.id_gudang, k.tanggal, p.nama, k.catatan ORDER BY k.tanggal DESC, k.kode_trx DESC");
        $stK->execute($params);
        $notif_keluar = $stK->fetchAll(PDO::FETCH_ASSOC);
    }
    $total_notif = count($notif_masuk) + count($notif_keluar);
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h4 class="fw-bold text-dark m-0"><i class="bi bi-boxes text-primary me-2"></i><?= ($selected_gudang === '' && count($gudang_akses) > 1) ? 'Monitoring Stok & Antrean TTD Gudang' : 'Stok Material Gudang ' . e($selected_gudang ?: $gudang_akses[0]) ?></h4>
            <small class="text-muted">Akun aktif: <strong>@<?= e($user_username ?: $user_nama) ?></strong> (<?= e(strtoupper($user_role)) ?>)</small>
        </div>
        <div class="d-flex flex-wrap gap-1">
            <button class="btn btn-outline-secondary btn-sm shadow-sm" onclick="loadMenu('akun_saya')"><i class="bi bi-person-gear me-1"></i> Akun & Username</button>
            <button class="btn btn-outline-dark btn-sm shadow-sm" onclick="loadMenu('audit_log')"><i class="bi bi-clock-history me-1"></i> Audit Log</button>
    <?php if (in_array($signer_stage, ['operator', 'kepala_gudang']) || $is_admin): ?>
                <button class="btn btn-primary btn-sm shadow-sm" data-bs-toggle="modal" data-bs-target="#modalTambahMaterial"><i class="bi bi-plus-circle me-1"></i> Tambah Material</button>
                    <?php endif; ?>
        </div>
    </div>

    <?php if ($total_notif > 0): ?>
        <div class="alert alert-danger border-danger shadow-sm mb-3">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h6 class="fw-bold m-0 text-danger"><i class="bi bi-bell-fill me-1"></i>NOTIFIKASI TTD (<?= $total_notif ?> Dokumen)</h6>
                <span class="badge bg-danger"><?= e($target_statuses[0]) ?></span>
            </div>
            <p class="small mb-2"><?= e($notif_label) ?>:</p>
            <div class="table-responsive bg-white rounded border">
                <table class="table table-sm table-hover m-0 align-middle">
                    <thead class="table-light">
                        <tr><th>Jenis</th><th>Kode</th><th>Gudang</th><th>Tanggal</th><th>Subcon / Sumber</th><th class="text-end">Aksi</th></tr>
                    </thead>
                    <tbody>
        <?php foreach ($notif_keluar as $nk): ?>
                            <tr>
                                <td><span class="badge bg-warning text-dark">Keluar</span></td>
                                <td class="fw-bold text-nowrap"><?= e($nk['kode_trx']) ?></td>
                                <td><span class="badge bg-secondary"><?= e($nk['id_gudang']) ?></span></td>
                                <td class="text-nowrap"><?= e($nk['tanggal']) ?></td>
                                <td><?= e($nk['nama_mandor']) ?> <small class="text-muted">(<?= e($nk['catatan']) ?>)</small></td>
                                <td class="text-end"><button class="btn btn-danger btn-sm py-0 px-2" onclick="detailTrx('detail_keluar', '<?= e($nk['kode_trx']) ?>')"><i class="bi bi-pen-fill me-1"></i>TTD</button></td>
                            </tr>
        <?php endforeach; ?>
        <?php foreach ($notif_masuk as $nm): ?>
                            <tr>
                                <td><span class="badge bg-success">Masuk</span></td>
                                <td class="fw-bold text-nowrap"><?= e($nm['kode_trx']) ?></td>
                                <td><span class="badge bg-secondary"><?= e($nm['id_gudang']) ?></span></td>
                                <td class="text-nowrap"><?= e($nm['tanggal']) ?></td>
                                <td><?= e($nm['sumber']) ?></td>
                                <td class="text-end"><button class="btn btn-danger btn-sm py-0 px-2" onclick="detailTrx('detail_masuk', '<?= e($nm['kode_trx']) ?>')"><i class="bi bi-pen-fill me-1"></i>TTD</button></td>
                            </tr>
        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

        <?php
        if ($selected_gudang === '' && count($gudang_akses) > 1):
            $cntJenis = $pdo->query("SELECT UPPER(id_gudang), COUNT(*) FROM stok_gudang WHERE stok > 0 GROUP BY UPPER(id_gudang)")->fetchAll(PDO::FETCH_KEY_PAIR);
            $cntPend = $pdo->query("
            SELECT g, SUM(jml) FROM (
                SELECT UPPER(id_gudang) AS g, COUNT(DISTINCT kode_trx) AS jml FROM barang_masuk WHERE COALESCE(status_approval, '') != 'Approved' GROUP BY UPPER(id_gudang)
                UNION ALL
                SELECT UPPER(id_gudang) AS g, COUNT(DISTINCT kode_trx) AS jml FROM barang_keluar WHERE COALESCE(status_approval, '') != 'Approved' GROUP BY UPPER(id_gudang)
            ) t GROUP BY g
        ")->fetchAll(PDO::FETCH_KEY_PAIR);
            ?>
        <div class="row g-2 g-md-3">
        <?php
        foreach ($gudang_akses as $gdg):
            $jml_jenis = (int) ($cntJenis[$gdg] ?? 0);
            $jml_pending = (int) ($cntPend[$gdg] ?? 0);
            $isLockedGdg = !empty($lockedMap[$gdg]) || !empty($lockedMap['ALL']);
            ?>
                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card gudang-card border-0 shadow-sm h-100" onclick="loadMenu('dashboard', null, 'gudang=<?= urlencode($gdg) ?>')">
                        <div class="card-body">
                            <div class="d-flex flex-wrap justify-content-between align-items-start gap-1 mb-2">
                                <span class="badge bg-primary"><?= e($gdg) ?></span>
            <?php if ($isLockedGdg): ?>
                                    <span class="badge bg-warning text-dark"><i class="bi bi-lock-fill"></i> Audit</span>
            <?php else: ?>
                <?= $jml_pending > 0 ? "<span class='badge bg-danger'>{$jml_pending} Pending</span>" : "<span class='badge bg-success'>Approved</span>" ?>
            <?php endif; ?>
                            </div>
                            <h6 class="fw-bold mb-1">Gudang <?= e($gdg) ?></h6>
                            <p class="text-muted small mb-0"><?= $jml_jenis ?> Jenis Material</p>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
        </div>
        <?php
    else:
        $view_gdg = $selected_gudang ?: $gudang_akses[0];
        $stmtMat = $pdo->prepare("SELECT mat.id, mat.nama_barang, mat.satuan, mat.kategori, COALESCE(sg.stok, 0) AS stok FROM material mat LEFT JOIN stok_gudang sg ON mat.id = sg.id_barang AND sg.id_gudang = ? ORDER BY mat.nama_barang ASC");
        $stmtMat->execute([$view_gdg]);
        $materials = $stmtMat->fetchAll(PDO::FETCH_ASSOC);
        ?>
        <?php if (!empty($lockedMap[$view_gdg]) || !empty($lockedMap['ALL'])): ?>
            <div class="alert alert-warning py-2 small fw-bold"><i class="bi bi-lock-fill me-1"></i> Gudang <?= e($view_gdg) ?> sedang dikunci sementara untuk Audit Material HO Onsite.</div>
        <?php endif; ?>
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-2 gap-2">
            <div>
                            <?php if (count($gudang_akses) > 1): ?>
                    <button class="btn btn-outline-secondary btn-sm" onclick="loadMenu('dashboard')"><i class="bi bi-arrow-left me-1"></i> Semua Gudang</button>
        <?php endif; ?>
            </div>
            <div class="btn-group btn-group-sm">
                <a href="export_excel.php?jenis=stok&gudang=<?= urlencode($view_gdg) ?>" class="btn btn-success"><i class="bi bi-file-earmark-excel me-1"></i>Export Excel Stok</a>
                <a href="export_pdf.php?jenis=stok&gudang=<?= urlencode($view_gdg) ?>" target="_blank" class="btn btn-danger"><i class="bi bi-file-earmark-pdf me-1"></i>Export PDF Stok</a>
            </div>
        </div>
        <div class="card border-0 shadow-sm">
            <div class="card-body table-responsive p-2 p-md-3">
                <table class="table table-hover align-middle m-0">
                    <thead class="table-primary">
                        <tr>
                            <th width="5%">No</th><th>Nama Material</th><th class="d-none d-sm-table-cell">Kategori</th>
                            <th class="text-center">Stok (<?= e($view_gdg) ?>)</th><th class="text-center">Satuan</th>
        <?php if ($is_admin): ?><th class="text-end">Aksi</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $no = 1;
                        foreach ($materials as $m):
                            ?>
                            <tr>
                                <td><?= $no++ ?></td>
                                <td class="fw-bold"><?= e($m['nama_barang']) ?></td>
                                <td class="d-none d-sm-table-cell"><span class="badge bg-light text-dark border"><?= e($m['kategori'] ?: 'Umum') ?></span></td>
                                <td class="text-center fw-bold <?= $m['stok'] <= 5 ? 'text-danger' : 'text-success' ?>"><?= number_format((int) $m['stok']) ?></td>
                                <td class="text-center"><?= e($m['satuan']) ?></td>
            <?php if ($is_admin): ?>
                                    <td class="text-end text-nowrap">
                                        <button class="btn btn-outline-primary btn-sm py-0 px-2" onclick="loadMenu('edit_material', null, 'id=<?= $m['id'] ?>')"><i class="bi bi-pencil"></i></button>
                                        <button class="btn btn-outline-danger btn-sm py-0 px-2" onclick="deleteMaterial(<?= $m['id'] ?>)"><i class="bi bi-trash"></i></button>
                                    </td>
            <?php endif; ?>
                            </tr>
        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

    <div class="modal fade" id="modalTambahMaterial" tabindex="-1">
        <div class="modal-dialog">
            <form class="modal-content" onsubmit="return submitForm(this, 'save_material_baru')">
                <div class="modal-header bg-primary text-white">
                    <h6 class="modal-title fw-bold">Tambah Master Material Baru</h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-2"><label class="form-label small fw-bold">Nama Material</label><input type="text" name="nama_barang" class="form-control" required placeholder="Contoh: DEAD END / ADSS 24 Core"></div>
                    <div class="row g-2 mb-2">
                        <div class="col-6"><label class="form-label small fw-bold">Satuan</label><input type="text" name="satuan" class="form-control" required placeholder="pcs / meter / roll"></div>
                        <div class="col-6"><label class="form-label small fw-bold">Kategori</label><input type="text" name="kategori" class="form-control" value="Material FO"></div>
                    </div>
                    <div class="row g-2">
                        <div class="col-6">
                            <label class="form-label small fw-bold">Gudang Stok Awal</label>
                            <select name="id_gudang" class="form-select">
    <?php foreach ($gudang_akses as $g): ?><option value="<?= e($g) ?>" <?= $g === 'PROBOLINGGO' ? 'selected' : '' ?>><?= e($g) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6"><label class="form-label small fw-bold">Stok Awal</label><input type="number" name="stok_awal" class="form-control" value="0" min="0"></div>
                    </div>
                </div>
                <div class="modal-footer"><button type="submit" class="btn btn-primary btn-sm">Simpan Material</button></div>
            </form>
        </div>
    </div>
    <?php
    exit;
}

if ($action === 'save_material_baru') {
    $nama = trim($_POST['nama_barang'] ?? '');
    $satuan = trim($_POST['satuan'] ?? 'pcs');
    $kat = trim($_POST['kategori'] ?? 'Umum');
    $gudang = strtoupper(trim($_POST['id_gudang'] ?? 'PROBOLINGGO'));
    $stok = max(0, (int) ($_POST['stok_awal'] ?? 0));
    if ($nama === '')
        done("Nama material wajib diisi.");
    $pdo->prepare("INSERT INTO material (nama_barang, satuan, kategori) VALUES (?, ?, ?)")->execute([$nama, $satuan, $kat]);
    $newId = $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO stok_gudang (id_gudang, id_barang, stok) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE stok = ?")->execute([$gudang, $newId, $stok, $stok]);
    logAudit($pdo, 'TAMBAH', 'Master Material', "MAT#$newId", "Tambah material '$nama' ($satuan), stok awal: $stok", $gudang);
    done();
}

if ($action === 'edit_material') {
    if (!$is_admin) {
        echo '<div class="alert alert-danger">Hanya Admin yang dapat mengedit master material.</div>';
        exit;
    }
    $st = $pdo->prepare("SELECT * FROM material WHERE id = ?");
    $st->execute([(int) ($_GET['id'] ?? 0)]);
    $mat = $st->fetch(PDO::FETCH_ASSOC);
    if (!$mat)
        done("Material tidak ditemukan.");
    ?>
    <form class="card border-0 shadow-sm p-3" style="max-width:500px;" onsubmit="return submitForm(this, 'update_material')">
        <input type="hidden" name="id" value="<?= $mat['id'] ?>">
        <h6 class="fw-bold border-bottom pb-2 mb-3">Edit Master Material</h6>
        <div class="mb-2"><label class="form-label small fw-bold">Nama Material</label><input type="text" name="nama_barang" class="form-control form-control-sm" value="<?= e($mat['nama_barang']) ?>" required></div>
        <div class="mb-2"><label class="form-label small fw-bold">Satuan</label><input type="text" name="satuan" class="form-control form-control-sm" value="<?= e($mat['satuan']) ?>" required></div>
        <div class="mb-3"><label class="form-label small fw-bold">Kategori</label><input type="text" name="kategori" class="form-control form-control-sm" value="<?= e($mat['kategori'] ?? 'Umum') ?>"></div>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-secondary btn-sm" onclick="loadMenu('dashboard')">Batal</button>
            <button type="submit" class="btn btn-primary btn-sm">Simpan Perubahan</button>
        </div>
    </form>
    <?php
    exit;
}

if ($action === 'update_material' && $is_admin) {
    $id = (int) ($_POST['id'] ?? 0);
    $nama = trim($_POST['nama_barang'] ?? '');
    $sat = trim($_POST['satuan'] ?? 'pcs');
    $kat = trim($_POST['kategori'] ?? 'Umum');
    $pdo->prepare("UPDATE material SET nama_barang = ?, satuan = ?, kategori = ? WHERE id = ?")->execute([$nama, $sat, $kat, $id]);
    logAudit($pdo, 'EDIT', 'Master Material', "MAT#$id", "Ubah material menjadi '$nama' ($sat - $kat)");
    done();
}

if ($action === 'delete_material' && $is_admin) {
    $id = (int) ($_GET['id'] ?? 0);
    $st = $pdo->prepare("SELECT nama_barang FROM material WHERE id = ?");
    $st->execute([$id]);
    $nm = (string) $st->fetchColumn();
    $pdo->prepare("DELETE FROM stok_gudang WHERE id_barang = ?")->execute([$id]);
    $pdo->prepare("DELETE FROM material WHERE id = ?")->execute([$id]);
    logAudit($pdo, 'HAPUS', 'Master Material', "MAT#$id", "Hapus master material '$nm'");
    done();
}

// =========================================================================
// 2. MASTER PROFIL / MANDOR / SUBCON PER GUDANG
// =========================================================================
if ($action === 'profil_pemakai') {
    $selected_gudang = strtoupper(trim($_GET['gudang'] ?? ''));
    if ($selected_gudang === '' || !in_array($selected_gudang, $gudang_akses)) {
        $selected_gudang = in_array('PROBOLINGGO', $gudang_akses) ? 'PROBOLINGGO' : $gudang_akses[0];
    }
    $filter_cluster = trim($_GET['cluster'] ?? '');
    $filter_mandor = trim($_GET['mandor'] ?? '');
    $filter_aktivitas = trim($_GET['aktivitas'] ?? 'semua');

    $countPerGudang = $pdo->query("SELECT UPPER(id_gudang), COUNT(*) FROM profil_pemakai GROUP BY UPPER(id_gudang)")->fetchAll(PDO::FETCH_KEY_PAIR);

    $stProf = $pdo->prepare("SELECT * FROM profil_pemakai WHERE id_gudang = ? ORDER BY nama ASC, id ASC");
    $stProf->execute([$selected_gudang]);
    $allProfiles = $stProf->fetchAll(PDO::FETCH_ASSOC);

    $jobsByProf = [];
    $clusterList = [];
    $stAllJobs = $pdo->prepare("SELECT id_profil, catatan, COUNT(DISTINCT kode_trx) AS jml_trx, MAX(tanggal) AS tgl_terakhir FROM barang_keluar WHERE id_gudang = ? GROUP BY id_profil, catatan ORDER BY tgl_terakhir DESC");
    $stAllJobs->execute([$selected_gudang]);
    foreach ($stAllJobs->fetchAll(PDO::FETCH_ASSOC) as $jb) {
        $jobsByProf[(int) $jb['id_profil']][] = $jb;
        $cRaw = trim((string) ($jb['catatan'] ?? ''));
        if ($cRaw !== '' && !in_array($cRaw, $clusterList))
            $clusterList[] = $cRaw;
    }

    $matByProf = [];
    $sqlBatchMat = "
        SELECT t.id_profil, mat.nama_barang, mat.satuan, SUM(t.ambil) AS qty_ambil, SUM(t.retur) AS qty_retur
        FROM (
            SELECT id_profil, id_barang, SUM(jumlah) AS ambil, 0 AS retur FROM barang_keluar WHERE id_gudang = ? " . ($filter_cluster !== '' ? "AND catatan LIKE ? " : "") . "GROUP BY id_profil, id_barang
            UNION ALL
            SELECT id_profil, id_barang, 0 AS ambil, SUM(jumlah) AS retur FROM barang_return WHERE id_gudang = ? GROUP BY id_profil, id_barang
        ) t
        JOIN material mat ON mat.id = t.id_barang
        GROUP BY t.id_profil, mat.id, mat.nama_barang, mat.satuan
        HAVING qty_ambil > 0 OR qty_retur > 0
        ORDER BY mat.nama_barang ASC
    ";
    $pBatch = ($filter_cluster !== '') ? [$selected_gudang, '%' . $filter_cluster . '%', $selected_gudang] : [$selected_gudang, $selected_gudang];
    $stBatchMat = $pdo->prepare($sqlBatchMat);
    $stBatchMat->execute($pBatch);
    foreach ($stBatchMat->fetchAll(PDO::FETCH_ASSOC) as $rm) {
        $rm['qty_ambil'] = (int) $rm['qty_ambil'];
        $rm['qty_retur'] = (int) $rm['qty_retur'];
        $rm['sisa_bawa'] = $rm['qty_ambil'] - $rm['qty_retur'];
        $matByProf[(int) $rm['id_profil']][] = $rm;
    }

    $mandorNames = [];
    $filteredProfiles = [];
    $rekapClusterMat = [];

    foreach ($allProfiles as $p) {
        $pid = (int) $p['id'];
        $pNama = trim((string) ($p['nama'] ?? ''));
        $pLokasi = trim((string) ($p['lokasi'] ?? ''));
        if ($pNama !== '' && !in_array($pNama, $mandorNames))
            $mandorNames[] = $pNama;
        if ($pLokasi !== '' && $pLokasi !== '-' && !in_array($pLokasi, $clusterList))
            $clusterList[] = $pLokasi;

        if ($filter_mandor !== '' && strcasecmp($pNama, $filter_mandor) !== 0)
            continue;

        $jobs = $jobsByProf[$pid] ?? [];
        if ($filter_cluster !== '') {
            $match = stripos($pLokasi, $filter_cluster) !== false || stripos((string) ($p['kategori'] ?? ''), $filter_cluster) !== false;
            if (!$match) {
                foreach ($jobs as $jb) {
                    if (stripos((string) ($jb['catatan'] ?? ''), $filter_cluster) !== false) {
                        $match = true;
                        break;
                    }
                }
            }
            if (!$match)
                continue;
        }

        $matList = $matByProf[$pid] ?? [];
        $totalAmbil = $totalRetur = $totalSisa = 0;
        foreach ($matList as $ml) {
            $totalAmbil += $ml['qty_ambil'];
            $totalRetur += $ml['qty_retur'];
            $totalSisa += max(0, $ml['sisa_bawa']);

            $bKey = $ml['nama_barang'] . '||' . $ml['satuan'];
            if (!isset($rekapClusterMat[$bKey])) {
                $rekapClusterMat[$bKey] = ['nama_barang' => $ml['nama_barang'], 'satuan' => $ml['satuan'], 'ambil' => 0, 'retur' => 0, 'sisa' => 0];
            }
            $rekapClusterMat[$bKey]['ambil'] += $ml['qty_ambil'];
            $rekapClusterMat[$bKey]['retur'] += $ml['qty_retur'];
            $rekapClusterMat[$bKey]['sisa'] += max(0, $ml['sisa_bawa']);
        }

        if ($filter_aktivitas === 'membawa' && $totalSisa <= 0)
            continue;
        if ($filter_aktivitas === 'pinjam' && $totalAmbil <= 0)
            continue;
        if ($filter_aktivitas === 'retur' && $totalRetur <= 0)
            continue;
        if ($filter_aktivitas === 'selesai' && ($totalAmbil <= 0 || $totalSisa > 0))
            continue;

        $p += ['jobs' => $jobs, 'materials' => $matList, 'total_ambil' => $totalAmbil, 'total_retur' => $totalRetur, 'total_sisa' => $totalSisa];
        $filteredProfiles[] = $p;
    }
    sort($clusterList);
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h4 class="fw-bold m-0"><i class="bi bi-person-badge-fill text-primary me-1"></i>Master Profil — <span class="badge bg-primary"><?= e($selected_gudang) ?></span></h4>
            <small class="text-muted">Pantau material dibawa, site pekerjaan & filter per Cluster.</small>
        </div>
        <button class="btn btn-primary btn-sm shadow-sm" data-bs-toggle="modal" data-bs-target="#modalTambahProfil"><i class="bi bi-person-plus-fill me-1"></i> Tambah Profile</button>
    </div>

    <?php if (count($gudang_akses) > 1): ?>
        <div class="d-flex flex-wrap gap-1 mb-3">
                            <?php foreach ($gudang_akses as $gd): $actG = ($gd === $selected_gudang); ?>
                <button type="button" class="btn btn-sm <?= $actG ? 'btn-primary fw-bold shadow-sm' : 'btn-outline-primary bg-white' ?>" onclick="loadMenu('profil_pemakai', null, 'gudang=<?= urlencode($gd) ?>')">
            <?= e($gd) ?> <span class="badge <?= $actG ? 'bg-light text-primary' : 'bg-primary text-white' ?> ms-1"><?= (int) ($countPerGudang[$gd] ?? 0) ?></span>
                </button>
        <?php endforeach; ?>
        </div>
                        <?php endif; ?>

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body py-2 px-3">
            <form class="row g-2 align-items-end" onsubmit="event.preventDefault(); applyFilterProfil();">
                <input type="hidden" id="filter_gudang" value="<?= e($selected_gudang) ?>">
                <div class="col-12 col-md-4">
                    <label class="form-label small fw-bold mb-1"><i class="bi bi-geo-alt-fill text-danger me-1"></i>Cluster / Site</label>
                    <select id="filter_cluster" class="form-select form-select-sm" onchange="applyFilterProfil()">
                        <option value="">-- Semua Cluster (<?= e($selected_gudang) ?>) --</option>
    <?php foreach ($clusterList as $cl): ?><option value="<?= e($cl) ?>" <?= $filter_cluster === $cl ? 'selected' : '' ?>><?= e($cl) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-3">
                    <label class="form-label small fw-bold mb-1"><i class="bi bi-person-fill text-primary me-1"></i>Mandor / Subcon</label>
                    <select id="filter_mandor" class="form-select form-select-sm" onchange="applyFilterProfil()">
                        <option value="">-- Semua (<?= count($allProfiles) ?>) --</option>
    <?php foreach ($mandorNames as $mn): ?><option value="<?= e($mn) ?>" <?= strcasecmp($filter_mandor, $mn) === 0 ? 'selected' : '' ?>><?= e($mn) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-3">
                    <label class="form-label small fw-bold mb-1"><i class="bi bi-funnel-fill text-success me-1"></i>Aktivitas</label>
                    <select id="filter_aktivitas" class="form-select form-select-sm" onchange="applyFilterProfil()">
                        <option value="semua" <?= $filter_aktivitas === 'semua' ? 'selected' : '' ?>>Semua Aktivitas</option>
                        <option value="membawa" <?= $filter_aktivitas === 'membawa' ? 'selected' : '' ?>>Membawa Material (Sisa > 0)</option>
                        <option value="pinjam" <?= $filter_aktivitas === 'pinjam' ? 'selected' : '' ?>>Pernah Ambil / Pinjam</option>
                        <option value="retur" <?= $filter_aktivitas === 'retur' ? 'selected' : '' ?>>Ada Retur</option>
                        <option value="selesai" <?= $filter_aktivitas === 'selesai' ? 'selected' : '' ?>>Sudah Retur Semua</option>
                    </select>
                </div>
                <div class="col-12 col-md-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm w-100" onclick="loadMenu('profil_pemakai', null, 'gudang=<?= urlencode($selected_gudang) ?>')"><i class="bi bi-arrow-counterclockwise me-1"></i> Reset</button>
                </div>
            </form>
        </div>
    </div>
    <script>
        function applyFilterProfil() {
            var g = encodeURIComponent(document.getElementById('filter_gudang').value),
                    c = encodeURIComponent(document.getElementById('filter_cluster').value),
                    m = encodeURIComponent(document.getElementById('filter_mandor').value),
                    a = encodeURIComponent(document.getElementById('filter_aktivitas').value);
            loadMenu('profil_pemakai', null, 'gudang=' + g + '&cluster=' + c + '&mandor=' + m + '&aktivitas=' + a);
        }
    </script>

                    <?php if ($filter_cluster !== '' && !empty($rekapClusterMat)): ?>
        <div class="card border-primary shadow-sm mb-3">
            <div class="card-header bg-primary text-white fw-bold small d-flex justify-content-between align-items-center">
                <span><i class="bi bi-diagram-3-fill me-1"></i> Rekap Cluster: <?= e($filter_cluster) ?></span>
                <span class="badge bg-light text-primary"><?= count($filteredProfiles) ?> Mandor</span>
            </div>
            <div class="card-body p-2 table-responsive">
                <table class="table table-sm table-bordered m-0 small">
                    <thead class="table-light"><tr><th>Material</th><th class="text-center">Ambil</th><th class="text-center">Retur</th><th class="text-center">Sisa</th></tr></thead>
                    <tbody>
        <?php foreach ($rekapClusterMat as $rcm): ?>
                            <tr>
                                <td class="fw-bold"><?= e($rcm['nama_barang']) ?></td>
                                <td class="text-center text-primary fw-bold"><?= number_format($rcm['ambil']) ?> <?= e($rcm['satuan']) ?></td>
                                <td class="text-center text-success"><?= number_format($rcm['retur']) ?> <?= e($rcm['satuan']) ?></td>
                                <td class="text-center fw-bold text-danger"><?= number_format($rcm['sisa']) ?> <?= e($rcm['satuan']) ?></td>
                            </tr>
        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
                        <?php endif; ?>

    <?php if (empty($filteredProfiles)): ?>
        <div class="alert alert-info shadow-sm d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>Belum ada profil mandor/subcon di <strong>Gudang <?= e($selected_gudang) ?></strong>.</span>
            <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#modalTambahProfil"><i class="bi bi-plus-circle me-1"></i> Tambah Profile</button>
        </div>
    <?php else: ?>
        <div class="row g-2 g-md-3">
        <?php foreach ($filteredProfiles as $fp): $pid = (int) $fp['id']; ?>
                <div class="col-12">
                    <div class="card border-0 shadow-sm">
                        <div class="card-header bg-white py-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div>
                                <span class="badge bg-dark me-1"><?= e($fp['id_gudang'] ?? $selected_gudang) ?></span>
                                <span class="fw-bold text-dark"><i class="bi bi-person-workspace text-primary me-1"></i><?= e($fp['nama']) ?></span>
                                    <?php if (!empty($fp['kategori'])): ?><span class="badge bg-info text-dark ms-1"><?= e($fp['kategori']) ?></span><?php endif; ?>
                                    <?php if (!empty($fp['lokasi'])): ?><span class="badge bg-secondary ms-1"><i class="bi bi-geo-alt me-1"></i><?= e($fp['lokasi']) ?></span><?php endif; ?>
                            </div>
                            <div class="d-flex flex-wrap gap-1">
                                <button class="btn btn-warning btn-sm py-0 px-2 fw-bold" onclick="loadMenu('input_keluar', null, 'id_profil=<?= $pid ?>&gudang=<?= urlencode($selected_gudang) ?>')"><i class="bi bi-box-arrow-up me-1"></i>Ambil</button>
                                <button class="btn btn-success btn-sm py-0 px-2" onclick="loadMenu('form_return_direct', null, 'id=<?= $pid ?>')"><i class="bi bi-arrow-return-left me-1"></i>Retur</button>
                                <button class="btn btn-primary btn-sm py-0 px-2" onclick="loadMenu('detail_subcon', null, 'id=<?= $pid ?>')"><i class="bi bi-list-ul"></i></button>
                                <button class="btn btn-outline-secondary btn-sm py-0 px-2" onclick="loadMenu('edit_profil', null, 'id=<?= $pid ?>')"><i class="bi bi-pencil"></i></button>
                                <button class="btn btn-outline-danger btn-sm py-0 px-2" onclick="deleteProfil(<?= $pid ?>)"><i class="bi bi-trash"></i></button>
                            </div>
                        </div>
                        <div class="card-body py-2">
                            <div class="row g-2 g-md-3">
                                <div class="col-12 col-md-5">
                                    <div class="small fw-bold text-uppercase text-muted mb-1"><i class="bi bi-hammer me-1"></i>Pekerjaan / Site:</div>
                                        <?php if (empty($fp['jobs'])): ?>
                                        <div class="text-muted small fst-italic">Belum ada catatan pekerjaan di gudang ini.</div>
                                        <?php else: ?>
                                        <ul class="list-group list-group-flush small border rounded">
                                        <?php foreach ($fp['jobs'] as $jb): ?>
                                                <li class="list-group-item py-1 px-2 d-flex justify-content-between align-items-center">
                                                    <div><div class="fw-bold text-dark"><?= e($jb['catatan'] ?: 'Pekerjaan Umum') ?></div><small class="text-muted"><?= e($jb['tgl_terakhir']) ?></small></div>
                                                    <span class="badge bg-primary rounded-pill"><?= (int) $jb['jml_trx'] ?>x</span>
                                                </li>
                <?php endforeach; ?>
                                        </ul>
                                                <?php endif; ?>
                                </div>
                                <div class="col-12 col-md-7">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <span class="small fw-bold text-uppercase text-muted"><i class="bi bi-box-seam me-1"></i>Material Dibawa:</span>
            <?php if ($fp['total_sisa'] > 0): ?><span class="badge bg-warning text-dark"><?= count($fp['materials']) ?> Jenis</span>
                                                <?php elseif ($fp['total_ambil'] > 0): ?><span class="badge bg-success">Retur Semua</span>
                                                <?php else: ?><span class="badge bg-light text-muted border">Kosong</span><?php endif; ?>
                                    </div>
            <?php if (empty($fp['materials'])): ?>
                                        <div class="text-muted small fst-italic border rounded p-2 bg-light">Belum membawa material dari Gudang <?= e($selected_gudang) ?>.</div>
                                    <?php else: ?>
                                        <div class="table-responsive border rounded">
                                            <table class="table table-sm table-hover m-0 small align-middle">
                                                <thead class="table-light"><tr><th>Material</th><th class="text-center">Ambil</th><th class="text-center">Retur</th><th class="text-center">Sisa</th></tr></thead>
                                                <tbody>
                    <?php foreach ($fp['materials'] as $mItem): ?>
                                                        <tr>
                                                            <td class="fw-bold"><?= e($mItem['nama_barang']) ?></td>
                                                            <td class="text-center text-primary"><?= number_format($mItem['qty_ambil']) ?> <?= e($mItem['satuan']) ?></td>
                                                            <td class="text-center text-success"><?= number_format($mItem['qty_retur']) ?> <?= e($mItem['satuan']) ?></td>
                                                            <td class="text-center fw-bold <?= $mItem['sisa_bawa'] > 0 ? 'text-danger' : 'text-muted' ?>"><?= number_format($mItem['sisa_bawa']) ?> <?= e($mItem['satuan']) ?></td>
                                                        </tr>
                <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
            <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
        <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="modal fade" id="modalTambahProfil" tabindex="-1">
        <div class="modal-dialog">
            <form class="modal-content" onsubmit="return submitForm(this, 'save_profil')">
                <div class="modal-header bg-primary text-white">
                    <h6 class="modal-title fw-bold"><i class="bi bi-person-plus-fill me-1"></i>Tambah Profile Mandor / Subcon</h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Gudang Pemilik Profile</label>
                        <select name="id_gudang" class="form-select form-select-sm fw-bold" required>
    <?php foreach ($gudang_akses as $gd): ?><option value="<?= e($gd) ?>" <?= $gd === $selected_gudang ? 'selected' : '' ?>>Gudang <?= e($gd) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-2"><label class="form-label small fw-bold">Nama Mandor / Subcon</label><input type="text" name="nama" class="form-control form-control-sm" required placeholder="Contoh: ADHI / EVANTAMA"></div>
                    <div class="mb-2"><label class="form-label small fw-bold">Cluster / Area Site</label><input type="text" name="lokasi" class="form-control form-control-sm" required placeholder="Contoh: Cluster Sukomulyo / Probolinggo"></div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Kategori / Jenis Tim</label>
                        <select name="kategori" class="form-select form-select-sm">
                            <option value="Subcont">Subcont</option><option value="Mandor Internal">Mandor Internal</option>
                            <option value="Tim Subfeeder">Tim Subfeeder</option><option value="Tim Cluster">Tim Cluster</option><option value="Tim Maintenance">Tim Maintenance</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary btn-sm fw-bold">Simpan Profile</button>
                </div>
            </form>
        </div>
    </div>
    <?php
    exit;
}

if ($action === 'edit_profil') {
    $st = $pdo->prepare("SELECT * FROM profil_pemakai WHERE id = ?");
    $st->execute([(int) ($_GET['id'] ?? 0)]);
    $prf = $st->fetch(PDO::FETCH_ASSOC);
    if (!$prf)
        done("Profil mandor tidak ditemukan.");
    $prfGdg = strtoupper(trim($prf['id_gudang'] ?? $gudang_akses[0]));
    ?>
    <form class="card border-0 shadow-sm p-3" style="max-width:520px;" onsubmit="return submitForm(this, 'update_profil')">
        <input type="hidden" name="id" value="<?= $prf['id'] ?>">
        <h6 class="fw-bold border-bottom pb-2 mb-3"><i class="bi bi-pencil-square text-primary me-1"></i>Edit Profile Mandor / Subcon</h6>
        <div class="mb-2">
            <label class="form-label small fw-bold">Gudang Pemilik Profile</label>
            <select name="id_gudang" class="form-select form-select-sm" required>
    <?php foreach ($gudang_akses as $gd): ?><option value="<?= e($gd) ?>" <?= $gd === $prfGdg ? 'selected' : '' ?>>Gudang <?= e($gd) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="mb-2"><label class="form-label small fw-bold">Nama Mandor / Subcon</label><input type="text" name="nama" class="form-control form-control-sm" value="<?= e($prf['nama']) ?>" required></div>
        <div class="mb-2"><label class="form-label small fw-bold">Cluster / Area Lokasi</label><input type="text" name="lokasi" class="form-control form-control-sm" value="<?= e($prf['lokasi'] ?? '') ?>"></div>
        <div class="mb-3"><label class="form-label small fw-bold">Kategori / Pekerjaan</label><input type="text" name="kategori" class="form-control form-control-sm" value="<?= e($prf['kategori'] ?? '') ?>"></div>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-secondary btn-sm" onclick="loadMenu('profil_pemakai', null, 'gudang=<?= urlencode($prfGdg) ?>')">Batal</button>
            <button type="submit" class="btn btn-primary btn-sm fw-bold">Simpan Perubahan</button>
        </div>
    </form>
    <?php
    exit;
}

if ($action === 'save_profil' || $action === 'update_profil') {
    $gdg = strtoupper(trim($_POST['id_gudang'] ?? $gudang_akses[0]));
    $nama = trim($_POST['nama'] ?? '');
    $lok = trim($_POST['lokasi'] ?? '');
    $kat = trim($_POST['kategori'] ?? 'Subcont');
    if ($nama === '')
        done("Nama wajib diisi.");
    if (!in_array($gdg, $gudang_akses))
        done("Akses ditolak untuk gudang $gdg.");
    if ($action === 'save_profil') {
        $pdo->prepare("INSERT INTO profil_pemakai (id_gudang, nama, kategori, lokasi) VALUES (?, ?, ?, ?)")->execute([$gdg, $nama, $kat, $lok]);
        $pid = $pdo->lastInsertId();
        logAudit($pdo, 'TAMBAH', 'Profil Mandor', "PRF#$pid", "Tambah profil '$nama' ($kat - $lok)", $gdg);
    } else {
        $pid = (int) ($_POST['id'] ?? 0);
        $pdo->prepare("UPDATE profil_pemakai SET id_gudang = ?, nama = ?, lokasi = ?, kategori = ? WHERE id = ?")->execute([$gdg, $nama, $lok, $kat, $pid]);
        logAudit($pdo, 'EDIT', 'Profil Mandor', "PRF#$pid", "Edit profil '$nama' ($kat - $lok)", $gdg);
    }
    done();
}

if ($action === 'delete_profil') {
    $id = (int) ($_GET['id'] ?? 0);
    $st = $pdo->prepare("SELECT nama, id_gudang FROM profil_pemakai WHERE id = ?");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $pdo->prepare("DELETE FROM profil_pemakai WHERE id = ?")->execute([$id]);
    if ($row)
        logAudit($pdo, 'HAPUS', 'Profil Mandor', "PRF#$id", "Hapus profil '{$row['nama']}'", $row['id_gudang'] ?? '');
    done();
}

if ($action === 'detail_subcon') {
    $id = (int) ($_GET['id'] ?? 0);
    $stP = $pdo->prepare("SELECT * FROM profil_pemakai WHERE id = ?");
    $stP->execute([$id]);
    $subcon = $stP->fetch(PDO::FETCH_ASSOC);
    if (!$subcon) {
        echo '<div class="alert alert-danger">Data Mandor/Subcon tidak ditemukan.</div>';
        exit;
    }
    $subGdg = strtoupper(trim($subcon['id_gudang'] ?? $gudang_akses[0]));

    $stK = $pdo->prepare("SELECT kode_trx, id_gudang, tanggal, catatan, status_approval, ttd_operator_image FROM barang_keluar WHERE id_profil = ? GROUP BY kode_trx, id_gudang, tanggal, catatan, status_approval, ttd_operator_image ORDER BY tanggal DESC, kode_trx DESC");
    $stK->execute([$id]);
    $histKeluar = $stK->fetchAll(PDO::FETCH_ASSOC);

    $stR = $pdo->prepare("SELECT kode_trx, id_gudang, tanggal, alasan FROM barang_return WHERE id_profil = ? GROUP BY kode_trx, id_gudang, tanggal, alasan ORDER BY tanggal DESC, kode_trx DESC");
    $stR->execute([$id]);
    $histRetur = $stR->fetchAll(PDO::FETCH_ASSOC);
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <button class="btn btn-outline-secondary btn-sm me-2" onclick="loadMenu('profil_pemakai', null, 'gudang=<?= urlencode($subGdg) ?>')"><i class="bi bi-arrow-left"></i> Kembali</button>
            <span class="h5 fw-bold align-middle m-0"><?= e($subcon['nama']) ?></span>
    <?php if (!empty($subcon['lokasi'])): ?><span class="badge bg-secondary ms-1"><?= e($subcon['lokasi']) ?></span><?php endif; ?>
        </div>
        <button class="btn btn-success btn-sm" onclick="loadMenu('form_return_direct', null, 'id=<?= $subcon['id'] ?>')"><i class="bi bi-arrow-return-left me-1"></i> Input Retur</button>
    </div>
    <div class="card border-0 shadow-sm mb-3">
        <div class="card-header bg-white fw-bold small">Riwayat Pengambilan / Peminjaman Material</div>
        <div class="card-body table-responsive p-2">
            <table class="table table-sm table-hover align-middle m-0">
                <thead class="table-light"><tr><th>Kode</th><th>Gudang</th><th>Tanggal</th><th>Site</th><th>Status</th><th class="text-end">Aksi</th></tr></thead>
                <tbody>
    <?php if (empty($histKeluar)): ?><tr><td colspan="6" class="text-center text-muted py-3">Belum ada dokumen pengambilan.</td></tr><?php endif; ?>
    <?php foreach ($histKeluar as $hk): ?>
                        <tr>
                            <td class="fw-bold text-nowrap"><?= e($hk['kode_trx']) ?></td>
                            <td><span class="badge bg-secondary"><?= e($hk['id_gudang']) ?></span></td>
                            <td class="text-nowrap"><?= e($hk['tanggal']) ?></td>
                            <td><?= e($hk['catatan']) ?></td>
                            <td><?= badgeStatus(normalizeStatus($hk['status_approval'] ?? '', $hk['ttd_operator_image'] ?? '')) ?></td>
                            <td class="text-end text-nowrap">
                                <button class="btn btn-primary btn-sm py-0 px-2" onclick="detailTrx('detail_keluar', '<?= e($hk['kode_trx']) ?>')">TTD</button>
        <?= btnExportTrx($hk['kode_trx']) ?>
                            </td>
                        </tr>
    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white fw-bold small">Riwayat Pengembalian (Retur) Material</div>
        <div class="card-body table-responsive p-2">
            <table class="table table-sm table-hover align-middle m-0">
                <thead class="table-light"><tr><th>Kode Retur</th><th>Gudang</th><th>Tanggal</th><th>Site Asal / Alasan</th><th class="text-end">Export</th></tr></thead>
                <tbody>
    <?php if (empty($histRetur)): ?><tr><td colspan="5" class="text-center text-muted py-3">Belum ada riwayat retur material.</td></tr><?php endif; ?>
    <?php foreach ($histRetur as $hr): ?>
                        <tr>
                            <td class="fw-bold text-nowrap"><?= e($hr['kode_trx']) ?></td>
                            <td><span class="badge bg-secondary"><?= e($hr['id_gudang']) ?></span></td>
                            <td class="text-nowrap"><?= e($hr['tanggal']) ?></td>
                            <td><?= e($hr['alasan']) ?></td>
                            <td class="text-end text-nowrap"><?= btnExportTrx($hr['kode_trx']) ?></td>
                        </tr>
    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
    exit;
}

if ($action === 'form_return_direct') {
    $id_profil = (int) ($_GET['id'] ?? 0);
    $stP = $pdo->prepare("SELECT * FROM profil_pemakai WHERE id = ?");
    $stP->execute([$id_profil]);
    $subcon = $stP->fetch(PDO::FETCH_ASSOC);
    $subGdg = strtoupper(trim($subcon['id_gudang'] ?? $gudang_akses[0]));
    $materials = $pdo->query("SELECT id, nama_barang, satuan FROM material ORDER BY nama_barang ASC")->fetchAll(PDO::FETCH_ASSOC);
    ?>
    <form class="card border-0 shadow-sm p-3" onsubmit="return submitForm(this, 'save_return')">
        <input type="hidden" name="id_profil" value="<?= $id_profil ?>">
        <h5 class="fw-bold border-bottom pb-2 mb-3"><i class="bi bi-arrow-return-left text-success me-1"></i>Retur Material — <?= e($subcon['nama'] ?? 'Mandor/Subcon') ?></h5>
        <div class="row g-2 mb-3">
            <div class="col-6 col-md-4">
                <label class="form-label small fw-bold">Gudang Penerima</label>
                <select name="id_gudang" class="form-select form-select-sm" required>
    <?php foreach ($gudang_akses as $g): ?><option value="<?= e($g) ?>" <?= $g === $subGdg ? 'selected' : '' ?>><?= e($g) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-4"><label class="form-label small fw-bold">Tanggal Retur</label><input type="date" name="tanggal" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" required></div>
            <div class="col-12 col-md-4"><label class="form-label small fw-bold">Cluster / Site Asal</label><input type="text" name="alasan" class="form-control form-control-sm" value="<?= e($subcon['lokasi'] ?? '') ?>" required></div>
        </div>
        <div id="dynamic-items">
            <div class="row g-2 mb-2 item-row">
                <div class="col-12 col-md-7">
                    <select name="id_barang[]" class="form-select form-select-sm" required>
                        <option value="">-- Pilih Material yang Diretur --</option>
    <?php foreach ($materials as $m): ?><option value="<?= $m['id'] ?>"><?= e($m['nama_barang']) ?> (<?= e($m['satuan']) ?>)</option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-8 col-md-3"><input type="number" name="jumlah[]" class="form-control form-control-sm" min="1" placeholder="Qty Retur" required></div>
                <div class="col-4 col-md-2"><button type="button" class="btn btn-danger btn-sm w-100 disabled"><i class="bi bi-trash"></i></button></div>
            </div>
        </div>
        <div class="mt-2 d-flex flex-wrap justify-content-between gap-2">
            <button type="button" class="btn btn-outline-primary btn-sm" onclick="addRow()">+ Baris</button>
            <button type="submit" class="btn btn-success btn-sm fw-bold">Simpan Retur</button>
        </div>
    </form>
    <?php
    exit;
}

if ($action === 'save_return') {
    $id_profil = (int) ($_POST['id_profil'] ?? 0);
    $id_gudang = strtoupper(trim($_POST['id_gudang'] ?? 'PROBOLINGGO'));
    checkGudangLocked($pdo, $id_gudang, $is_admin);
    $tanggal = trim($_POST['tanggal'] ?? date('Y-m-d'));
    $alasan = trim($_POST['alasan'] ?? '');
    $kode_trx = 'TRX-RET-' . date('Ymd-His');
    try {
        $pdo->beginTransaction();
        $jmlJenis = 0;
        foreach (($_POST['id_barang'] ?? []) as $i => $id_b) {
            $id_b = (int) $id_b;
            $qty = (int) ($_POST['jumlah'][$i] ?? 0);
            if ($id_b <= 0 || $qty <= 0)
                continue;
            $pdo->prepare("INSERT INTO stok_gudang (id_gudang, id_barang, stok) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE stok = stok + ?")->execute([$id_gudang, $id_b, $qty, $qty]);
            $pdo->prepare("INSERT INTO barang_return (kode_trx, id_gudang, id_profil, id_barang, jumlah, tanggal, alasan) VALUES (?, ?, ?, ?, ?, ?, ?)")->execute([$kode_trx, $id_gudang, $id_profil, $id_b, $qty, $tanggal, $alasan]);
            $jmlJenis++;
        }
        $pdo->commit();
        logAudit($pdo, 'RETUR', 'Barang Retur', $kode_trx, "Retur $jmlJenis jenis material dari profil #$id_profil ($alasan)", $id_gudang);
        done();
    } catch (Exception $e) {
        if ($pdo->inTransaction())
            $pdo->rollBack();
        done("Gagal menyimpan retur: " . $e->getMessage());
    }
}

// =========================================================================
// 3. INPUT BARANG MASUK & KELUAR
// =========================================================================
if ($action === 'input_masuk' || $action === 'input_keluar') {
    $is_keluar = ($action === 'input_keluar');
    $preselect_prof = (int) ($_GET['id_profil'] ?? 0);
    $preselect_gdg = strtoupper(trim($_GET['gudang'] ?? ''));

    if ($is_keluar && $preselect_prof > 0 && $preselect_gdg === '') {
        $stG = $pdo->prepare("SELECT id_gudang FROM profil_pemakai WHERE id = ?");
        $stG->execute([$preselect_prof]);
        $preselect_gdg = strtoupper(trim((string) $stG->fetchColumn()));
    }
    if ($preselect_gdg === '' || !in_array($preselect_gdg, $gudang_akses)) {
        $preselect_gdg = in_array('PROBOLINGGO', $gudang_akses) ? 'PROBOLINGGO' : $gudang_akses[0];
    }

    $materials = $pdo->query("SELECT id, nama_barang, satuan, kategori FROM material ORDER BY nama_barang ASC")->fetchAll(PDO::FETCH_ASSOC);
    $stokMap = [];
    foreach ($pdo->query("SELECT UPPER(id_gudang) AS g, id_barang, stok FROM stok_gudang")->fetchAll(PDO::FETCH_ASSOC) as $rs) {
        $stokMap[(int) $rs['id_barang']][$rs['g']] = (int) $rs['stok'];
    }

    $profils = [];
    if ($is_keluar) {
        $gdg_ph = implode(',', array_fill(0, count($gudang_akses), '?'));
        $stPrf = $pdo->prepare("SELECT id, id_gudang, nama, kategori, lokasi FROM profil_pemakai WHERE id_gudang IN ($gdg_ph) ORDER BY nama ASC, id ASC");
        $stPrf->execute($gudang_akses);
        $profils = $stPrf->fetchAll(PDO::FETCH_ASSOC);
    }
    $kode_auto = ($is_keluar ? 'TRX-OUT-' : 'TRX-IN-') . date('Ymd-His');
    ?>
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-2 py-md-3">
            <h5 class="fw-bold m-0 text-<?= $is_keluar ? 'warning text-dark' : 'success' ?>">
                <i class="bi bi-box-arrow-<?= $is_keluar ? 'up' : 'in-down' ?> me-1"></i>
            <?= $is_keluar ? 'Input Pengambilan / Barang Keluar' : 'Input Penerimaan / Barang Masuk' ?>
            </h5>
        </div>
        <form class="card-body" enctype="multipart/form-data" onsubmit="return submitForm(this, '<?= $is_keluar ? 'save_keluar' : 'save_masuk' ?>')">
            <div class="row g-2 g-md-3 mb-3">
                <div class="col-6 col-md-3"><label class="form-label small fw-bold">No. Transaksi</label><input type="text" name="kode_trx" class="form-control bg-light fw-bold" value="<?= $kode_auto ?>" readonly></div>
                <div class="col-6 col-md-3">
                    <label class="form-label small fw-bold">Gudang</label>
                    <select name="id_gudang" id="select_gudang_trx" class="form-select" required onchange="updateFormByGudang()">
                        <?php foreach ($gudang_akses as $g): ?><option value="<?= e($g) ?>" <?= $g === $preselect_gdg ? 'selected' : '' ?>><?= e($g) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-3"><label class="form-label small fw-bold">Tanggal</label><input type="date" name="tanggal" class="form-control" value="<?= date('Y-m-d') ?>" required></div>
                <div class="col-6 col-md-3"><label class="form-label small fw-bold">Jam (Time)</label><input type="time" name="jam_trx" class="form-control" value="<?= date('H:i') ?>" required></div>
            </div>

    <?php if ($is_keluar): ?>
                <div class="row g-2 g-md-3 mb-3">
                    <div class="col-12 col-md-4">
                        <label class="form-label small fw-bold">Mandor / Subcont Name</label>
                        <select name="id_profil" id="select_profil_keluar" class="form-select" required>
                            <option value="">-- Pilih Mandor / Subcont --</option>
        <?php
        foreach ($profils as $p):
            $pGdg = strtoupper(trim($p['id_gudang'] ?? 'PROBOLINGGO'));
            $desc = implode(' - ', array_filter([$p['kategori'] ?? '', $p['lokasi'] ?? ''], fn($v) => trim($v) !== '' && trim($v) !== '-'));
            ?>
                                <option value="<?= $p['id'] ?>" data-gudang="<?= e($pGdg) ?>" <?= $preselect_prof === (int) $p['id'] ? 'selected' : '' ?>>
            <?= e($p['nama'] . ($desc ? " ($desc)" : '')) ?>
                                </option>
                <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 col-md-4"><label class="form-label small fw-bold">Lokasi / Site / Cluster</label><input type="text" name="site_lokasi" class="form-control" required placeholder="Contoh: SF DUSUN STASIUN SUKOMULYO"></div>
                    <div class="col-12 col-md-4">
                        <label class="form-label small fw-bold">Jenis Pekerjaan</label>
                        <select name="jenis_pekerjaan" class="form-select" required>
                            <option value="Subfeeder">Subfeeder</option><option value="Cluster">Cluster</option><option value="Backbone">Backbone</option><option value="Maintenance">Maintenance</option>
                        </select>
                    </div>
                </div>
    <?php else: ?>
                <div class="row g-2 g-md-3 mb-3">
                    <div class="col-12 col-md-6"><label class="form-label small fw-bold">Sumber / Vendor / Supplier</label><input type="text" name="sumber" class="form-control" required placeholder="Contoh: PT ZTT / Gudang Pusat"></div>
                    <div class="col-12 col-md-6"><label class="form-label small fw-bold">Keterangan / No. Surat Jalan</label><input type="text" name="keterangan" class="form-control" placeholder="Opsional"></div>
                </div>
    <?php endif; ?>
    <?php if (!$is_keluar): ?>
                <div class="p-2 p-md-3 mb-3 border border-primary rounded bg-primary bg-opacity-10">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <label class="form-label small fw-bold text-primary m-0">
                            <i class="bi bi-qr-code-scan me-1"></i>Scan Surat Jalan (Otomatis Isi Daftar Item Masuk)
                        </label>
                        <span class="badge bg-primary">Khusus Barang Masuk</span>
                    </div>
                    <div class="input-group input-group-sm">
                        <input type="file" id="scan_sj_input" class="form-control" accept="image/*" capture="environment">
                        <button type="button" id="btn_scan_sj" class="btn btn-primary fw-bold" onclick="prosesScanItemMasuk()">
                            <i class="bi bi-magic me-1"></i>Scan Item Masuk
                        </button>
                    </div>
                    <small class="text-muted d-block mt-1">Foto daftar barang pada Surat Jalan agar otomatis masuk ke rincian material di bawah.</small>
                    <div id="scan_sj_status" class="mt-2 d-none"></div>
                </div>

                <script>
                    async function prosesScanItemMasuk() {
                        var fileInp = document.getElementById('scan_sj_input');
                        var statusBox = document.getElementById('scan_sj_status');
                        var btn = document.getElementById('btn_scan_sj');
                        if (!fileInp || !fileInp.files || !fileInp.files[0]) {
                            alert('Pilih atau foto gambar Surat Jalan terlebih dahulu.');
                            return;
                        }

                        btn.disabled = true;
                        statusBox.className = 'alert alert-info py-2 px-3 small mt-2 mb-0';
                        statusBox.innerHTML = '<i class="bi bi-hourglass-split me-1"></i>Membaca daftar barang masuk dari Surat Jalan...';

                        try {
                            var fd = new FormData();
                            fd.append('sj_file', fileInp.files[0]);

                            var resp = await fetch('ajax_handler.php?action=scan_surat_jalan', { method: 'POST', body: fd });
                            var json = await resp.json();

                            if (json.status === 'error') {
                                throw new Error(json.message || 'Gagal memproses gambar.');
                            }

                            var items = [];
                            if (json.status === 'ok') {
                                items = json.items || [];
                            } else if (json.status === 'fallback_ocr') {
                                statusBox.innerHTML = '<i class="bi bi-cpu me-1"></i>Memindai baris item Surat Jalan dengan OCR (mohon tunggu)...';
                                items = await ocrItemSuratJalan(fileInp.files[0], json.master || []);
                            }

                            isiBarisItemMasuk(items);

                            // Otomatis ikutkan foto SJ ke kolom evidence jika masih kosong
                            var evInp = document.getElementById('input_evidence_files');
                            if (evInp && (!evInp.files || evInp.files.length === 0)) {
                                try {
                                    var dt = new DataTransfer();
                                    dt.items.add(fileInp.files[0]);
                                    evInp.files = dt.files;
                                    if (typeof compressEvidenceInput === 'function') {
                                        compressEvidenceInput(evInp, 'preview_evidence_box');
                                    }
                                } catch (e) {}
                            }
                        } catch (err) {
                            statusBox.className = 'alert alert-danger py-2 px-3 small mt-2 mb-0';
                            statusBox.innerHTML = '<i class="bi bi-exclamation-triangle-fill me-1"></i>' + err.message;
                        } finally {
                            btn.disabled = false;
                        }
                    }

                    function ocrItemSuratJalan(file, masterList) {
                        return new Promise(function (resolve, reject) {
                            function runTesseract() {
                                Tesseract.recognize(file, 'ind+eng').then(function (res) {
                                    var text = (res && res.data && res.data.text) ? res.data.text : '';
                                    var lines = text.split(/\r?\n/).map(l => l.trim()).filter(Boolean);
                                    var detected = [];

                                    lines.forEach(function (line) {
                                        var upperLine = line.toUpperCase();
                                        var bestMat = null;
                                        var bestScore = 0;

                                        masterList.forEach(function (mat) {
                                            var tokens = mat.nama_barang.toUpperCase().split(/[\s\-\/(),]+/).filter(t => t.length >= 3);
                                            if (!tokens.length) return;
                                            var hit = 0;
                                            tokens.forEach(function (tk) {
                                                if (upperLine.indexOf(tk) !== -1) hit++;
                                            });
                                            var score = hit / tokens.length;
                                            if (score >= 0.5 && score > bestScore) {
                                                bestScore = score;
                                                bestMat = mat;
                                            }
                                        });

                                        if (bestMat) {
                                            // Prioritaskan angka yang diikuti satuan (pcs/roll/meter/m/box/unit/batang) atau angka terakhir
                                            var qty = 1;
                                            var mUnit = line.match(/(\d+(?:[.,]\d+)?)\s*(?:PCS|ROLL|ROL|METER|MTR|M|BOX|UNIT|BTG|BATANG|SET|PACK)\b/i);
                                            if (mUnit) {
                                                qty = parseInt(mUnit[1].replace(/[.,]/g, ''), 10) || 1;
                                            } else {
                                                var nums = line.match(/\b\d+(?:[.,]\d+)?\b/g);
                                                if (nums && nums.length > 0) {
                                                    var candidate = parseInt(nums[nums.length - 1].replace(/[.,]/g, ''), 10);
                                                    if (candidate > 0 && candidate < 1000000) qty = candidate;
                                                }
                                            }
                                            detected.push({
                                                id_barang: parseInt(bestMat.id, 10),
                                                nama_sj: line,
                                                qty: qty
                                            });
                                        }
                                    });

                                    resolve(detected);
                                }).catch(reject);
                            }

                            if (window.Tesseract) {
                                runTesseract();
                            } else {
                                var sc = document.createElement('script');
                                sc.src = 'https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js';
                                sc.onload = runTesseract;
                                sc.onerror = function () { reject(new Error('Gagal memuat library OCR dari CDN.')); };
                                document.head.appendChild(sc);
                            }
                        });
                    }

                    function isiBarisItemMasuk(items) {
                        var statusBox = document.getElementById('scan_sj_status');
                        var itemsBox = document.getElementById('dynamic-items');
                        if (!itemsBox) return;

                        if (!Array.isArray(items) || items.length === 0) {
                            statusBox.className = 'alert alert-warning py-2 px-3 small mt-2 mb-0';
                            statusBox.innerHTML = '<i class="bi bi-info-circle-fill me-1"></i>Item barang tidak terdeteksi otomatis. Pastikan foto daftar barang jelas atau pilih material secara manual.';
                            return;
                        }

                        // Reset baris material menjadi 1 baris awal
                        var existingRows = itemsBox.querySelectorAll('.item-row');
                        for (var r = existingRows.length - 1; r >= 1; r--) {
                            existingRows[r].remove();
                        }

                        var unmatched = [];
                        items.forEach(function (it, idx) {
                            if (idx > 0 && typeof addRow === 'function') {
                                addRow();
                            }
                            var rowsNow = itemsBox.querySelectorAll('.item-row');
                            var row = rowsNow[rowsNow.length - 1];
                            var sel = row.querySelector('select[name="id_barang[]"]');
                            var qtyInp = row.querySelector('input[name="jumlah[]"]');

                            if (sel) {
                                sel.value = it.id_barang ? String(it.id_barang) : '';
                                if (!sel.value) {
                                    sel.classList.add('border-danger');
                                    unmatched.push((it.nama_sj || 'Item tidak dikenal') + ' (Qty: ' + (it.qty || 1) + ')');
                                } else {
                                    sel.classList.remove('border-danger');
                                }
                            }
                            if (qtyInp && it.qty) {
                                qtyInp.value = parseInt(it.qty, 10) || 1;
                            }
                        });

                        if (typeof updateFormByGudang === 'function') {
                            updateFormByGudang();
                        }

                        var htmlMsg = '<strong><i class="bi bi-check-circle-fill me-1"></i>' + items.length + ' item barang masuk berhasil diisikan!</strong> Periksa kembali kesesuaian jumlah (Qty) sebelum simpan.';
                        if (unmatched.length > 0) {
                            htmlMsg += '<div class="mt-1 text-danger"><strong>Item berikut belum ada di Master Material (pilih manual pada baris merah):</strong><ul class="mb-0 ps-3">'
                                     + unmatched.map(u => '<li>' + u + '</li>').join('') + '</ul></div>';
                        }
                        statusBox.className = 'alert alert-success py-2 px-3 small mt-2 mb-0';
                        statusBox.innerHTML = htmlMsg;
                    }
                </script>
    <?php endif; ?>
            <h6 class="fw-bold border-bottom pb-2 mt-3 mb-2">
                Daftar Rincian Material <small id="label-gudang-material" class="text-primary fw-normal">(Stok Gudang <?= e($preselect_gdg) ?>)</small>
            </h6>
            <div class="mb-3 p-2 p-md-3 border rounded bg-light">
                <label class="form-label small fw-bold mb-1">
                    <i class="bi bi-camera-fill text-primary me-1"></i>Foto Evidence <?= $is_keluar ? 'Pengambilan / Barang Keluar' : 'Penerimaan / Barang Masuk' ?>
                    <span class="text-danger">*</span>
                </label>
                <input type="file" name="evidence_files[]" id="input_evidence_files" class="form-control form-control-sm" accept="image/*" multiple required onchange="compressEvidenceInput(this, 'preview_evidence_box')">
                <small class="text-muted d-block mt-1">Maksimal 5 foto (resolusi otomatis dibatasi maks. 800px agar gambar utuh & ringan).</small>
                <div id="preview_evidence_box" class="d-flex flex-wrap gap-2 mt-2"></div>
            </div>
            <script>
                function compressEvidenceInput(inp, previewId) {
                    var box = document.getElementById(previewId);
                    var files = Array.from(inp.files || []).slice(0, 5);
                    if (!files.length) {
                        if (box) box.innerHTML = '';
                        return;
                    }
                    if (box) box.innerHTML = '<span class="small text-primary"><i class="bi bi-hourglass-split me-1"></i>Menyesuaikan resolusi foto...</span>';

                    var form = inp.closest('form');
                    var btnSub = form ? form.querySelector('button[type="submit"]') : null;
                    if (btnSub) btnSub.disabled = true;

                    var maxDim = 800;
                    var promises = files.map(function (file, idx) {
                        return new Promise(function (resolve) {
                            var reader = new FileReader();
                            reader.onload = function (ev) {
                                var img = new Image();
                                img.onload = function () {
                                    var w = img.width, h = img.height;
                                    if (w > maxDim || h > maxDim) {
                                        if (w >= h) {
                                            h = Math.round(h * (maxDim / w));
                                            w = maxDim;
                                        } else {
                                            w = Math.round(w * (maxDim / h));
                                            h = maxDim;
                                        }
                                    }
                                    var canvas = document.createElement('canvas');
                                    canvas.width = w;
                                    canvas.height = h;
                                    var ctx = canvas.getContext('2d');
                                    ctx.fillStyle = '#ffffff';
                                    ctx.fillRect(0, 0, w, h);
                                    ctx.drawImage(img, 0, 0, w, h);

                                    var dataUrl = canvas.toDataURL('image/jpeg', 0.75);
                                    canvas.toBlob(function (blob) {
                                        var outFile = blob
                                            ? new File([blob], 'evidence_' + (idx + 1) + '.jpg', { type: 'image/jpeg' })
                                            : file;
                                        resolve({ file: outFile, dataUrl: dataUrl, w: w, h: h });
                                    }, 'image/jpeg', 0.75);
                                };
                                img.onerror = function () {
                                    resolve({ file: file, dataUrl: ev.target.result, w: 0, h: 0 });
                                };
                                img.src = ev.target.result;
                            };
                            reader.readAsDataURL(file);
                        });
                    });

                    Promise.all(promises).then(function (items) {
                        try {
                            var dt = new DataTransfer();
                            items.forEach(function (it) { dt.items.add(it.file); });
                            inp.files = dt.files;
                        } catch (e) {}

                        if (box) {
                            box.innerHTML = '';
                            items.forEach(function (it) {
                                var wrap = document.createElement('div');
                                wrap.className = 'border rounded bg-white p-1 text-center';
                                wrap.style.width = '100px';

                                var im = document.createElement('img');
                                im.src = it.dataUrl;
                                im.style.cssText = 'width:90px;height:90px;object-fit:contain;display:block;margin:0 auto;';

                                var cap = document.createElement('div');
                                cap.className = 'text-muted';
                                cap.style.fontSize = '10px';
                                cap.textContent = it.w ? (it.w + '×' + it.h + 'px') : 'Siap';

                                wrap.appendChild(im);
                                wrap.appendChild(cap);
                                box.appendChild(wrap);
                            });
                        }
                        if (btnSub) btnSub.disabled = false;
                    });
                }
            </script>
            <div id="dynamic-items" data-mode="<?= $is_keluar ? 'keluar' : 'masuk' ?>">
                <div class="row g-2 mb-2 item-row">
                    <div class="col-12 col-md-7">
                        <select name="id_barang[]" class="form-select select-material-gudang" required>
                            <option value="">-- Pilih Material --</option>
    <?php
    foreach ($materials as $mat):
        $mId = (int) $mat['id'];
        $mKat = trim((string) ($mat['kategori'] ?? 'Umum'));
        $sAwal = (int) ($stokMap[$mId][$preselect_gdg] ?? 0);
        ?>
                                <option value="<?= $mId ?>" data-nama="<?= e($mat['nama_barang']) ?>" data-satuan="<?= e($mat['satuan']) ?>" data-kategori="<?= e($mKat) ?>" data-stok-map="<?= e(json_encode((object) ($stokMap[$mId] ?? []))) ?>">
        <?= e($mat['nama_barang']) ?> (<?= e($mat['satuan']) ?>) — <?= e($mKat) ?> | Stok <?= e($preselect_gdg) ?>: <?= number_format($sAwal) ?>
                                </option>
    <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-8 col-md-3"><input type="number" name="jumlah[]" class="form-control" placeholder="Qty" min="1" required></div>
                    <div class="col-4 col-md-2"><button type="button" class="btn btn-danger w-100 disabled"><i class="bi bi-trash"></i></button></div>
                </div>
            </div>

            <script>
                function updateFormByGudang() {
                    var gdgSel = document.getElementById('select_gudang_trx');
                    var itemsBox = document.getElementById('dynamic-items');
                    if (!gdgSel || !itemsBox)
                        return;
                    var activeGdg = gdgSel.value.toUpperCase(), mode = itemsBox.getAttribute('data-mode') || 'masuk';

                    var prfSel = document.getElementById('select_profil_keluar');
                    if (prfSel) {
                        var valid = false;
                        Array.from(prfSel.options).forEach(function (opt) {
                            if (!opt.value)
                                return;
                            var match = ((opt.getAttribute('data-gudang') || '').toUpperCase() === activeGdg);
                            opt.hidden = opt.disabled = !match;
                            if (match && opt.value === prfSel.value)
                                valid = true;
                        });
                        if (!valid)
                            prfSel.value = '';
                    }

                    var lbl = document.getElementById('label-gudang-material');
                    if (lbl)
                        lbl.textContent = '(Stok Gudang ' + activeGdg + ')';

                    itemsBox.querySelectorAll('select.select-material-gudang').forEach(function (sel) {
                        var reset = false;
                        Array.from(sel.options).forEach(function (opt) {
                            if (!opt.value)
                                return;
                            var sMap = {};
                            try {
                                sMap = JSON.parse(opt.getAttribute('data-stok-map') || '{}');
                            } catch (e) {
                            }
                            var stok = parseInt(sMap[activeGdg] || 0, 10), sat = opt.getAttribute('data-satuan') || '';
                            opt.textContent = (opt.getAttribute('data-nama') || '') + ' (' + sat + ') — ' + (opt.getAttribute('data-kategori') || 'Umum') + ' | ' +
                                    ((mode === 'keluar' && stok <= 0) ? 'Stok ' + activeGdg + ': 0 (Kosong)' : 'Stok ' + activeGdg + ': ' + stok.toLocaleString('id-ID') + ' ' + sat);
                            opt.disabled = (mode === 'keluar' && stok <= 0);
                            if (opt.disabled && opt.value === sel.value)
                                reset = true;
                        });
                        if (reset)
                            sel.value = '';
                    });
                }
                updateFormByGudang();
                new MutationObserver(function () {
                    updateFormByGudang();
                }).observe(document.getElementById('dynamic-items'), {childList: true});
            </script>

            <button type="button" class="btn btn-outline-primary btn-sm mt-1 mb-3" onclick="addRow()"><i class="bi bi-plus-circle me-1"></i> Tambah Baris</button>
            <div class="border-top pt-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <small class="text-muted"><i class="bi bi-info-circle me-1"></i>Lanjut ke <strong>TTD Tahap 1</strong> setelah disimpan.</small>
                <button type="submit" class="btn btn-success btn-sm px-3 fw-bold"><i class="bi bi-save me-1"></i> Simpan & Lanjut TTD</button>
            </div>
        </form>
    </div>
    <?php
    exit;
}

if ($action === 'save_masuk' || $action === 'save_keluar') {
    ensureEvidenceColumn($pdo);
    $is_keluar = ($action === 'save_keluar');
    $kode_trx = trim($_POST['kode_trx'] ?? '');
    $id_gudang = strtoupper(trim($_POST['id_gudang'] ?? 'PROBOLINGGO'));
    checkGudangLocked($pdo, $id_gudang, $is_admin);
    $tanggal = trim($_POST['tanggal'] ?? date('Y-m-d'));
    $jam_trx = trim($_POST['jam_trx'] ?? date('H:i'));
    $barangArr = $_POST['id_barang'] ?? [];
    $qtyArr = $_POST['jumlah'] ?? [];
    $creator = $user_username ?: $user_nama;

    if (!in_array($id_gudang, $gudang_akses))
        done("Akses ditolak untuk gudang $id_gudang.");
    if (empty($barangArr))
        done("Minimal 1 material harus dipilih.");

    try {
        $evList = processEvidenceUploads('evidence_files', 5);
        if (empty($evList)) {
            throw new Exception("Minimal 1 foto evidence wajib diunggah.");
        }
        $evJson = json_encode($evList);

        $pdo->beginTransaction();
        $jmlJenis = 0;
        if ($is_keluar) {
            $id_profil = (int) ($_POST['id_profil'] ?? 0);
            $catatan = trim($_POST['site_lokasi'] ?? '') . (($p = trim($_POST['jenis_pekerjaan'] ?? '')) !== '' ? " ($p)" : '');
            if ($id_profil <= 0)
                throw new Exception("Mandor/Subcont wajib dipilih.");

            foreach ($barangArr as $i => $id_b) {
                $id_b = (int) $id_b;
                $qty = (int) ($qtyArr[$i] ?? 0);
                if ($id_b <= 0 || $qty <= 0)
                    continue;
                $stCek = $pdo->prepare("SELECT stok FROM stok_gudang WHERE id_gudang = ? AND id_barang = ? FOR UPDATE");
                $stCek->execute([$id_gudang, $id_b]);
                $stokNow = (int) $stCek->fetchColumn();
                if ($stokNow < $qty)
                    throw new Exception("Stok tidak mencukupi di Gudang $id_gudang (Tersedia: $stokNow, Diminta: $qty).");

                $pdo->prepare("UPDATE stok_gudang SET stok = stok - ? WHERE id_gudang = ? AND id_barang = ?")->execute([$qty, $id_gudang, $id_b]);
                $pdo->prepare("INSERT INTO barang_keluar (kode_trx, id_gudang, id_profil, id_barang, jumlah, tanggal, jam_trx, catatan, status_approval, created_by, evidence_image) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Pending Operator', ?, ?)")
                        ->execute([$kode_trx, $id_gudang, $id_profil, $id_b, $qty, $tanggal, $jam_trx, $catatan, $creator, $evJson]);
                $jmlJenis++;
            }
            $pdo->commit();
            logAudit($pdo, 'TAMBAH', 'Barang Keluar', $kode_trx, "Input pengambilan $jmlJenis jenis material + " . count($evList) . " foto evidence untuk profil #$id_profil ($catatan)", $id_gudang);
            done("OK|detail_keluar|" . $kode_trx);
        } else {
            $sumber = trim($_POST['sumber'] ?? '');
            if ($sumber === '')
                throw new Exception("Sumber / Vendor wajib diisi.");
            foreach ($barangArr as $i => $id_b) {
                $id_b = (int) $id_b;
                $qty = (int) ($qtyArr[$i] ?? 0);
                if ($id_b <= 0 || $qty <= 0)
                    continue;
                $pdo->prepare("INSERT INTO stok_gudang (id_gudang, id_barang, stok) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE stok = stok + ?")->execute([$id_gudang, $id_b, $qty, $qty]);
                $pdo->prepare("INSERT INTO barang_masuk (kode_trx, id_gudang, id_barang, jumlah, sumber, tanggal, jam_trx, keterangan, status_approval, created_by, evidence_image) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Pending Operator', ?, ?)")
                        ->execute([$kode_trx, $id_gudang, $id_b, $qty, $sumber, $tanggal, $jam_trx, trim($_POST['keterangan'] ?? ''), $creator, $evJson]);
                $jmlJenis++;
            }
            $pdo->commit();
            logAudit($pdo, 'TAMBAH', 'Barang Masuk', $kode_trx, "Input penerimaan $jmlJenis jenis material + " . count($evList) . " foto evidence dari '$sumber'", $id_gudang);
            done("OK|detail_masuk|" . $kode_trx);
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction())
            $pdo->rollBack();
        done("Gagal menyimpan: " . $e->getMessage());
    }
}

// =========================================================================
// 4. HISTORI MASUK & KELUAR
// =========================================================================
if ($action === 'histori_masuk' || $action === 'histori_keluar') {
    $is_keluar = ($action === 'histori_keluar');
    $in_ph = implode(',', array_fill(0, count($gudang_akses), '?'));
    $sql = $is_keluar ? "SELECT k.kode_trx, k.id_gudang, k.tanggal, k.jam_trx, k.catatan, k.status_approval, k.ttd_operator_image, k.created_by, COALESCE(p.nama, 'Mandor/Subcon') AS nama_mandor, COUNT(*) AS jml_item FROM barang_keluar k LEFT JOIN profil_pemakai p ON k.id_profil = p.id WHERE k.id_gudang IN ($in_ph) GROUP BY k.kode_trx, k.id_gudang, k.tanggal, k.jam_trx, k.catatan, k.status_approval, k.ttd_operator_image, k.created_by, p.nama ORDER BY k.tanggal DESC, k.kode_trx DESC" : "SELECT kode_trx, id_gudang, tanggal, jam_trx, sumber, status_approval, ttd_operator_image, created_by, COUNT(*) AS jml_item FROM barang_masuk WHERE id_gudang IN ($in_ph) GROUP BY kode_trx, id_gudang, tanggal, jam_trx, sumber, status_approval, ttd_operator_image, created_by ORDER BY tanggal DESC, kode_trx DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($gudang_akses);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <h4 class="fw-bold m-0"><i class="bi bi-journal-text text-primary me-1"></i><?= $is_keluar ? 'Histori Pengambilan / Keluar' : 'Histori Penerimaan / Masuk' ?></h4>
        <div class="btn-group btn-group-sm">
            <a href="export_excel.php?jenis=<?= $is_keluar ? 'keluar' : 'masuk' ?>" class="btn btn-success"><i class="bi bi-file-earmark-excel me-1"></i>Rekap Excel</a>
            <a href="export_pdf.php?jenis=<?= $is_keluar ? 'keluar' : 'masuk' ?>" target="_blank" class="btn btn-danger"><i class="bi bi-file-earmark-pdf me-1"></i>Rekap PDF</a>
        </div>
    </div>
    <div class="card border-0 shadow-sm">
        <div class="card-body table-responsive p-2 p-md-3">
            <table class="table table-hover align-middle m-0">
                <thead class="table-light">
                    <tr><th>Kode</th><th>Gudang</th><th>Tanggal</th><th><?= $is_keluar ? 'Subcon / Site' : 'Sumber' ?></th><th class="text-center d-none d-sm-table-cell">Item</th><th>Status</th><th class="text-end">Aksi</th></tr>
                </thead>
                <tbody>
    <?php if (empty($rows)): ?><tr><td colspan="7" class="text-center text-muted py-4">Belum ada data transaksi.</td></tr><?php endif; ?>
                            <?php foreach ($rows as $r): ?>
                        <tr>
                            <td class="fw-bold text-nowrap">
                                <?= e($r['kode_trx']) ?>
                                <?php $cntEv = count(parseEvidenceList($r['evidence_image'] ?? '')); ?>
        <?php if ($cntEv > 0): ?>
                                    <span class="badge bg-info text-dark ms-1" title="Ada <?= $cntEv ?> foto evidence"><i class="bi bi-camera-fill"></i> <?= $cntEv ?></span>
                        <?php endif; ?>
        <?php if (!empty($r['created_by'])): ?><div class="small fw-normal text-muted">@<?= e($r['created_by']) ?></div><?php endif; ?>
                            </td>
                            <td><span class="badge bg-secondary"><?= e($r['id_gudang']) ?></span></td>
                            <td class="text-nowrap"><?= e($r['tanggal']) ?> <small class="text-muted d-block d-md-inline"><?= e($r['jam_trx'] ?? '') ?></small></td>
                            <td><?= $is_keluar ? '<strong>' . e($r['nama_mandor']) . '</strong><br><small class="text-muted">' . e($r['catatan']) . '</small>' : '<strong>' . e($r['sumber']) . '</strong>' ?></td>
                            <td class="text-center d-none d-sm-table-cell"><?= $r['jml_item'] ?></td>
                            <td><?= badgeStatus(normalizeStatus($r['status_approval'] ?? '', $r['ttd_operator_image'] ?? '')) ?></td>
                            <td class="text-end text-nowrap">
                                <button class="btn btn-primary btn-sm py-0 px-2" onclick="detailTrx('<?= $is_keluar ? 'detail_keluar' : 'detail_masuk' ?>', '<?= e($r['kode_trx']) ?>')"><i class="bi bi-pen"></i> TTD</button>
        <?= btnExportTrx($r['kode_trx']) ?>
        <?php if (in_array($signer_stage, ['operator', 'kepala_gudang']) || $is_admin): ?>
                                    <button class="btn btn-outline-danger btn-sm py-0 px-2" onclick="deleteTrx('<?= $is_keluar ? 'delete_keluar' : 'delete_masuk' ?>', '<?= e($r['kode_trx']) ?>', '<?= e($r['id_gudang']) ?>')"><i class="bi bi-trash"></i></button>
        <?php endif; ?>
                            </td>
                        </tr>
    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
    exit;
}

// =========================================================================
// 5. DETAIL TRANSAKSI & TTD BERJENJANG KHUSUS BARANG MASUK
// =========================================================================
if ($action === 'detail_masuk') {
    $kode_trx = trim($_GET['kode_trx'] ?? '');
    $stmt = $pdo->prepare("SELECT m.*, mat.nama_barang, mat.satuan FROM barang_masuk m JOIN material mat ON m.id_barang = mat.id WHERE m.kode_trx = ?");
    $stmt->execute([$kode_trx]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($items)) {
        echo '<div class="alert alert-danger">Data transaksi tidak ditemukan.</div>';
        exit;
    }

    $head = $items[0];
    $status_app = normalizeStatus($head['status_approval'] ?? '', $head['ttd_operator_image'] ?? '');
    $stUserTtd = $pdo->prepare("SELECT ttd_default FROM users WHERE id = ?");
    $stUserTtd->execute([$user_id]);
    $saved_ttd = (string) $stUserTtd->fetchColumn();
    $has_saved_ttd = strpos($saved_ttd, 'data:image/') === 0;
    $has_waspang = strpos((string) ($head['ttd_waspang_image'] ?? ''), 'data:image/') === 0;
    $has_mandor = strpos((string) ($head['ttd_mandor_image'] ?? ''), 'data:image/') === 0;

    $can_op = ($status_app === 'Pending Operator' && ($signer_stage === 'operator' || $is_admin));
    $can_rpm = ($status_app === 'Pending RPM' && ($signer_stage === 'rpm' || $is_admin));
    $can_kag = ($status_app === 'Pending Kepala Gudang' && ($signer_stage === 'kepala_gudang' || $is_admin));
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <button class="btn btn-outline-secondary btn-sm me-1" onclick="loadMenu('histori_masuk')"><i class="bi bi-arrow-left"></i></button>
            <span class="h5 fw-bold align-middle m-0"><?= e($kode_trx) ?></span> <span class="ms-1"><?= badgeStatus($status_app) ?></span>
        </div>
                        <?= btnExportTrx($kode_trx, true) ?>
    </div>

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body">
            <div class="row g-2 mb-3 small">
                <div class="col-6 col-md-3"><strong>Gudang:</strong> <?= e($head['id_gudang']) ?></div>
                <div class="col-6 col-md-3"><strong>Tanggal:</strong> <?= e($head['tanggal']) ?> (<?= e($head['jam_trx'] ?? '-') ?>)</div>
                <div class="col-12 col-md-6">
                    <strong>Sumber / Ket:</strong> <?= e($head['sumber']) ?> — <?= e($head['keterangan'] ?: '-') ?>
    <?php if (!empty($head['created_by'])): ?><div class="text-muted">Input oleh: <strong>@<?= e($head['created_by']) ?></strong></div><?php endif; ?>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-bordered m-0">
                    <thead class="table-light"><tr><th width="6%">No</th><th>Nama Material</th><th width="25%" class="text-center">Jumlah</th></tr></thead>
                    <tbody>
    <?php
    $no = 1;
    foreach ($items as $it):
        ?>
                            <tr><td class="text-center"><?= $no++ ?></td><td class="fw-bold"><?= e($it['nama_barang']) ?></td><td class="text-center"><?= number_format((int) $it['jumlah']) . ' ' . e($it['satuan']) ?></td></tr>
    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
                            <?= renderEvidenceSection(parseEvidenceList($head['evidence_image'] ?? ''), $kode_trx, 'masuk', in_array(strtoupper($head['id_gudang']), $gudang_akses) || $is_admin) ?>

                        <?php if ($can_op): ?>
        <form class="card border-primary shadow-sm mb-3" enctype="multipart/form-data" onsubmit="return submitForm(this, 'save_assesmen_ttd')">
            <input type="hidden" name="kode_trx" value="<?= e($kode_trx) ?>">
            <input type="hidden" name="jenis_trx" value="masuk">
            <input type="hidden" name="tahap_ttd" value="operator">
            <input type="hidden" id="has_saved_ttd" value="<?= $has_saved_ttd ? '1' : '0' ?>">
            <div class="card-header bg-primary text-white fw-bold"><i class="bi bi-pen-fill me-1"></i>Tahap 1: TTD Operator, Waspang & Pengirim/Subcon</div>
            <div class="card-body">
                <div class="row g-2 g-md-3">
                    <div class="col-12 col-md-4">
                        <div class="border rounded p-2 bg-light h-100">
                            <label class="form-label small fw-bold text-primary">1. Admin Material (Operator)</label>
                            <input type="text" name="ttd_operator_nama" class="form-control form-control-sm mb-2" value="<?= e($head['ttd_operator_nama'] ?: $user_nama) ?>" required>
                            <div class="ttd-preview-box mb-2" id="ttd-preview-container">
        <?= $has_saved_ttd ? '<img src="' . e($saved_ttd) . '">' : '<span class="text-muted small">Belum ada TTD tersimpan</span>' ?>
                            </div>
                            <?php if ($has_saved_ttd): ?><button type="button" class="btn btn-outline-secondary btn-sm w-100 mb-1" onclick="toggleGantiTTD()">Ganti Gambar TTD</button><?php endif; ?>
                            <div id="box-upload-ttd" class="<?= $has_saved_ttd ? 'd-none' : '' ?>"><input type="file" id="ttd_file_input" name="ttd_file" class="form-control form-control-sm" accept="image/*" onchange="previewUploadTTD(this)"></div>
                        </div>
                    </div>
                    <div class="col-12 col-md-4">
                        <div class="border rounded p-2 bg-light h-100">
                            <label class="form-label small fw-bold text-dark">2. TTD Waspang (Dibuat Oleh)</label>
                            <input type="text" name="ttd_waspang_nama" class="form-control form-control-sm mb-2" value="<?= e($head['ttd_waspang_nama'] ?? '') ?>" placeholder="Nama Lengkap Waspang" required>
        <?php if ($has_waspang): ?><div class="ttd-preview-box mb-2"><img src="<?= e($head['ttd_waspang_image']) ?>"></div><?php endif; ?>
                            <input type="file" name="ttd_waspang_file" class="form-control form-control-sm" accept="image/*" <?= $has_waspang ? '' : 'required' ?>>
                        </div>
                    </div>
                    <div class="col-12 col-md-4">
                        <div class="border rounded p-2 bg-light h-100">
                            <label class="form-label small fw-bold text-dark">3. TTD Pengirim / Subcon</label>
                            <input type="text" name="ttd_mandor_nama" class="form-control form-control-sm mb-2" value="<?= e($head['ttd_mandor_nama'] ?: ($head['sumber'] ?? '')) ?>" required>
        <?php if ($has_mandor): ?><div class="ttd-preview-box mb-2"><img src="<?= e($head['ttd_mandor_image']) ?>"></div><?php endif; ?>
                            <input type="file" name="ttd_mandor_file" class="form-control form-control-sm" accept="image/*" <?= $has_mandor ? '' : 'required' ?>>
                        </div>
                    </div>
                </div>
                <div class="mt-3 text-end"><button type="submit" class="btn btn-primary btn-sm fw-bold px-3"><i class="bi bi-send-check me-1"></i> Simpan TTD Awal & Kirim ke RPM</button></div>
            </div>
        </form>
    <?php endif; ?>

    <?php
    if ($can_rpm || $can_kag):
        [$tCode, $tTitle, $jabDef, $btnNext] = $can_rpm ? ['rpm', 'Tahap 2: Pemeriksaan & TTD RPM', 'Regional Project Manager', 'Simpan TTD RPM & Kirim ke Ka. Gudang'] : ['kepala_gudang', 'Tahap 3 (Akhir): Persetujuan Kepala Gudang', 'Kepala Gudang', 'Simpan TTD & Selesaikan (Approved)'];
        ?>
        <form class="card border-success shadow-sm mb-3" enctype="multipart/form-data" onsubmit="return submitForm(this, 'save_assesmen_ttd')">
            <input type="hidden" name="kode_trx" value="<?= e($kode_trx) ?>">
            <input type="hidden" name="jenis_trx" value="masuk">
            <input type="hidden" name="tahap_ttd" value="<?= $tCode ?>">
            <input type="hidden" id="has_saved_ttd" value="<?= $has_saved_ttd ? '1' : '0' ?>">
            <div class="card-header bg-success text-white fw-bold"><i class="bi bi-patch-check-fill me-1"></i><?= $tTitle ?></div>
            <div class="card-body">
                <div class="row g-2 g-md-3">
                    <div class="col-12 col-md-6">
                        <div class="mb-2"><label class="form-label small fw-bold">Nama Penandatangan</label><input type="text" name="ttd_nama" class="form-control form-control-sm" value="<?= e($user_nama) ?>" required></div>
                        <div class="row g-2 mb-2">
                            <div class="col-7"><label class="form-label small fw-bold">Jabatan</label><input type="text" name="ttd_jabatan" class="form-control form-control-sm" value="<?= $jabDef ?>" required></div>
                            <div class="col-5"><label class="form-label small fw-bold">Tanggal TTD</label><input type="date" name="ttd_tanggal" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" required></div>
                        </div>
                        <div><label class="form-label small fw-bold">Catatan Assesmen</label><textarea name="ttd_isi" class="form-control form-control-sm" rows="2" placeholder="Opsional..."></textarea></div>
                    </div>
                    <div class="col-12 col-md-6">
                        <label class="form-label small fw-bold">Tanda Tangan Digital</label>
                        <div class="ttd-preview-box mb-2" id="ttd-preview-container">
                    <?= $has_saved_ttd ? '<img src="' . e($saved_ttd) . '">' : '<span class="text-muted small">Belum ada gambar TTD tersimpan</span>' ?>
                        </div>
                    <?php if ($has_saved_ttd): ?><button type="button" class="btn btn-outline-secondary btn-sm w-100 mb-1" onclick="toggleGantiTTD()">Ganti Gambar TTD</button><?php endif; ?>
                        <div id="box-upload-ttd" class="<?= $has_saved_ttd ? 'd-none' : '' ?>"><input type="file" id="ttd_file_input" name="ttd_file" class="form-control form-control-sm" accept="image/*" onchange="previewUploadTTD(this)"></div>
                    </div>
                </div>
                <div class="mt-3 text-end"><button type="submit" class="btn btn-success btn-sm fw-bold px-3"><i class="bi bi-check-circle me-1"></i> <?= $btnNext ?></button></div>
            </div>
        </form>
    <?php endif; ?>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-light fw-bold small">Status 5 Kolom Pengesahan Dokumen</div>
        <div class="card-body">
            <div class="row row-cols-2 row-cols-sm-3 row-cols-md-5 g-2 text-center small">
                <?php
                $boxes = [
                    ['1. Dibuat', 'Waspang', $head['ttd_waspang_image'] ?? '', $head['ttd_waspang_nama'] ?? 'ACC'],
                    ['2. Diperiksa', 'RPM', $head['ttd1_image'] ?? '', $head['ttd1_nama'] ?? 'ACC'],
                    ['3. Disetujui', 'Ka. Gudang', $head['ttd2_image'] ?? '', $head['ttd2_nama'] ?? 'ACC'],
                    ['4. Diterima', 'Operator', $head['ttd_operator_image'] ?? '', $head['ttd_operator_nama'] ?? 'ACC'],
                    ['5. Diserahkan', 'Subcon', $head['ttd_mandor_image'] ?? '', $head['ttd_mandor_nama'] ?? 'ACC'],
                ];
                foreach ($boxes as [$lbl, $sub, $img, $nm]):
                    ?>
                    <div class="col">
                        <div class="border rounded p-2 h-100">
                            <div class="fw-bold mb-1"><?= $lbl ?><br><span class="text-muted fw-normal">(<?= $sub ?>)</span></div>
        <?= !empty($img) ? '<img src="' . e($img) . '" style="max-height:48px;"><br><span class="badge bg-success mt-1">' . e($nm) . '</span>' : '<span class="badge bg-secondary">Belum TTD</span>' ?>
                        </div>
                    </div>
    <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php
    exit;
}

if ($action === 'save_assesmen_ttd') {
    $kode_trx = trim($_POST['kode_trx'] ?? '');
    $tahap = trim($_POST['tahap_ttd'] ?? '');
    $table = ($_POST['jenis_trx'] ?? 'keluar') === 'masuk' ? 'barang_masuk' : 'barang_keluar';

    try {
        $stGdg = $pdo->prepare("SELECT id_gudang FROM `$table` WHERE kode_trx = ? LIMIT 1");
        $stGdg->execute([$kode_trx]);
        $trxGdg = (string) $stGdg->fetchColumn();

        $stU = $pdo->prepare("SELECT ttd_default FROM users WHERE id = ?");
        $stU->execute([$user_id]);
        $ttd_img = (string) $stU->fetchColumn();
        if (($up = processUploadedImage('ttd_file')) !== null) {
            $ttd_img = $up;
            $pdo->prepare("UPDATE users SET ttd_default = ? WHERE id = ?")->execute([$ttd_img, $user_id]);
        }
        if (strpos($ttd_img, 'data:image/') !== 0)
            throw new Exception("Gambar tanda tangan Anda wajib diunggah.");

        if ($tahap === 'operator') {
            $stEx = $pdo->prepare("SELECT ttd_waspang_image, ttd_mandor_image FROM `$table` WHERE kode_trx = ? LIMIT 1");
            $stEx->execute([$kode_trx]);
            $ex = $stEx->fetch(PDO::FETCH_ASSOC) ?: [];
            $wasp_img = processUploadedImage('ttd_waspang_file') ?? ($ex['ttd_waspang_image'] ?? null);
            $mand_img = processUploadedImage('ttd_mandor_file') ?? ($ex['ttd_mandor_image'] ?? null);
            if (empty($wasp_img) || empty($mand_img))
                throw new Exception("Gambar TTD Waspang dan TTD Mandor/Subcon wajib diunggah.");

            $opNm = trim($_POST['ttd_operator_nama'] ?? $user_nama);
            $wsNm = trim($_POST['ttd_waspang_nama'] ?? '');
            $mnNm = trim($_POST['ttd_mandor_nama'] ?? '');
            $pdo->prepare("UPDATE `$table` SET ttd_operator_nama=?, ttd_operator_image=?, ttd_waspang_nama=?, ttd_waspang_image=?, ttd_mandor_nama=?, ttd_mandor_image=?, status_approval='Pending RPM' WHERE kode_trx=?")
                    ->execute([$opNm, $ttd_img, $wsNm, $wasp_img, $mnNm, $mand_img, $kode_trx]);
            logAudit($pdo, 'TTD', 'Pengesahan Tahap 1', $kode_trx, "TTD Operator ($opNm), Waspang ($wsNm) & Subcon ($mnNm)", $trxGdg);
        } elseif ($tahap === 'rpm') {
            $nm = trim($_POST['ttd_nama'] ?? $user_nama);
            $pdo->prepare("UPDATE `$table` SET ttd1_nama=?, ttd1_jabatan=?, ttd1_tanggal=?, ttd1_isi=?, ttd1_image=?, status_approval='Pending Kepala Gudang' WHERE kode_trx=?")
                    ->execute([$nm, trim($_POST['ttd_jabatan'] ?? 'Regional Project Manager'), trim($_POST['ttd_tanggal'] ?? date('Y-m-d')), trim($_POST['ttd_isi'] ?? ''), $ttd_img, $kode_trx]);
            logAudit($pdo, 'TTD', 'Pengesahan RPM', $kode_trx, "TTD Pemeriksaan RPM oleh $nm", $trxGdg);
        } elseif ($tahap === 'kepala_gudang') {
            $nm = trim($_POST['ttd_nama'] ?? $user_nama);
            $verifBy = $user_username ? "$nm (@$user_username)" : $nm;
            $pdo->prepare("UPDATE `$table` SET ttd2_nama=?, ttd2_jabatan=?, ttd2_tanggal=?, ttd2_isi=?, ttd2_image=?, admin_verified_by=?, admin_verified_at=NOW(), status_approval='Approved' WHERE kode_trx=?")
                    ->execute([$nm, trim($_POST['ttd_jabatan'] ?? 'Kepala Gudang'), trim($_POST['ttd_tanggal'] ?? date('Y-m-d')), trim($_POST['ttd_isi'] ?? ''), $ttd_img, $verifBy, $kode_trx]);
            logAudit($pdo, 'TTD', 'Approval Akhir', $kode_trx, "Dokumen Approved oleh Kepala Gudang $verifBy", $trxGdg);
        } else {
            throw new Exception("Tahap tanda tangan tidak dikenali.");
        }
        done("OK|dashboard");
    } catch (Exception $e) {
        done("Gagal menyimpan TTD: " . $e->getMessage());
    }
}

if ($action === 'delete_masuk' || $action === 'delete_keluar') {
    $is_keluar = ($action === 'delete_keluar');
    $kode_trx = trim($_GET['kode_trx'] ?? '');
    $table = $is_keluar ? 'barang_keluar' : 'barang_masuk';
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare("SELECT id_gudang, id_barang, jumlah FROM `$table` WHERE kode_trx = ?");
        $st->execute([$kode_trx]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $gdgDel = $rows[0]['id_gudang'] ?? '';
        checkGudangLocked($pdo, $gdgDel, $is_admin);
        foreach ($rows as $r) {
            $sqlStok = $is_keluar ? "UPDATE stok_gudang SET stok = stok + ? WHERE id_gudang = ? AND id_barang = ?" : "UPDATE stok_gudang SET stok = GREATEST(0, stok - ?) WHERE id_gudang = ? AND id_barang = ?";
            $pdo->prepare($sqlStok)->execute([(int) $r['jumlah'], $r['id_gudang'], (int) $r['id_barang']]);
        }
        $pdo->prepare("DELETE FROM `$table` WHERE kode_trx = ?")->execute([$kode_trx]);
        $pdo->commit();
        logAudit($pdo, 'HAPUS', $is_keluar ? 'Barang Keluar' : 'Barang Masuk', $kode_trx, "Hapus transaksi (" . count($rows) . " item) & kembalikan stok", $gdgDel);
        done();
    } catch (Exception $e) {
        if ($pdo->inTransaction())
            $pdo->rollBack();
        done("Gagal menghapus: " . $e->getMessage());
    }
}

// =========================================================================
// 7. AUDIT LOG AKTIVITAS USER (TERBUKA UNTUK SEMUA ROLE)
// =========================================================================
if (in_array($action, ['audit_log', 'audit', 'log_audit', 'riwayat_audit'])) {
    ensureAuditTables($pdo);

    $fGdg = strtoupper(trim($_GET['gudang'] ?? ''));
    $fUser = trim($_GET['username'] ?? '');
    $fAksi = strtoupper(trim($_GET['aksi'] ?? ''));

    if (!$is_admin && $fGdg !== '' && !in_array($fGdg, $gudang_akses)) {
        $fGdg = $gudang_akses[0];
    }

    $where = [];
    $params = [];

    if (!$is_admin) {
        $gdgConds = ["username = ?"];
        $params[] = $user_username;
        foreach ($gudang_akses as $ga) {
            $gdgConds[] = "id_gudang LIKE ?";
            $params[] = '%' . $ga . '%';
        }
        $where[] = '(' . implode(' OR ', $gdgConds) . ')';
    }

    if ($fGdg !== '') {
        $where[] = "id_gudang LIKE ?";
        $params[] = '%' . $fGdg . '%';
    }
    if ($fUser !== '') {
        $where[] = "username = ?";
        $params[] = $fUser;
    }
    if ($fAksi !== '') {
        $where[] = "aksi = ?";
        $params[] = $fAksi;
    }

    $sqlLog = "SELECT * FROM audit_log" . ($where ? " WHERE " . implode(" AND ", $where) : "") . " ORDER BY id DESC LIMIT 200";
    $stLog = $pdo->prepare($sqlLog);
    $stLog->execute($params);
    $logs = $stLog->fetchAll(PDO::FETCH_ASSOC);

    $userList = $pdo->query("SELECT DISTINCT username FROM audit_log WHERE username != '' AND username != '-' ORDER BY username ASC")->fetchAll(PDO::FETCH_COLUMN);
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h4 class="fw-bold m-0"><i class="bi bi-clock-history text-primary me-1"></i>Audit Log & Aktivitas User</h4>
            <small class="text-muted">Jejak perubahan stok, transaksi, TTD & akun berdasarkan <code>@username</code><?= !$is_admin ? ' (Gudang: ' . e(implode(', ', $gudang_akses)) . ')' : '' ?>.</small>
        </div>
    <?php if ($is_admin): ?>
            <button class="btn btn-outline-danger btn-sm" onclick="if (confirm('Hapus log audit yang lebih lama dari 90 hari?'))
                                        loadMenu('clear_audit_log')"><i class="bi bi-trash me-1"></i> Bersihkan >90 Hari</button>
                        <?php endif; ?>
    </div>

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body py-2 px-3">
            <div class="row g-2 align-items-end">
                <div class="col-6 col-md-3">
                    <label class="form-label small fw-bold mb-1">Gudang</label>
                    <select id="audit_gdg" class="form-select form-select-sm" onchange="filterAudit()">
                        <option value="">-- Semua Gudang Akses --</option>
                        <?php foreach ($gudang_akses as $g): ?><option value="<?= e($g) ?>" <?= $fGdg === $g ? 'selected' : '' ?>><?= e($g) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-3">
                    <label class="form-label small fw-bold mb-1">User Name</label>
                    <select id="audit_user" class="form-select form-select-sm" onchange="filterAudit()">
                        <option value="">-- Semua User --</option>
    <?php foreach ($userList as $un): ?><option value="<?= e($un) ?>" <?= $fUser === $un ? 'selected' : '' ?>>@<?= e($un) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-3">
                    <label class="form-label small fw-bold mb-1">Jenis Aksi</label>
                    <select id="audit_aksi" class="form-select form-select-sm" onchange="filterAudit()">
                        <option value="">-- Semua Aksi --</option>
    <?php foreach (['TAMBAH', 'EDIT', 'HAPUS', 'TTD', 'RETUR', 'TRANSFER', 'LOCK'] as $ak): ?>
                            <option value="<?= $ak ?>" <?= $fAksi === $ak ? 'selected' : '' ?>><?= $ak ?></option>
    <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-3">
                    <button type="button" class="btn btn-outline-secondary btn-sm w-100" onclick="loadMenu('audit_log')"><i class="bi bi-arrow-counterclockwise me-1"></i> Reset Filter</button>
                </div>
            </div>
        </div>
    </div>
    <script>
        function filterAudit() {
            var g = encodeURIComponent(document.getElementById('audit_gdg').value),
                    u = encodeURIComponent(document.getElementById('audit_user').value),
                    a = encodeURIComponent(document.getElementById('audit_aksi').value);
            loadMenu('audit_log', null, 'gudang=' + g + '&username=' + u + '&aksi=' + a);
        }
    </script>

    <div class="card border-0 shadow-sm">
        <div class="card-body table-responsive p-2 p-md-3">
            <table class="table table-sm table-hover align-middle m-0 small">
                <thead class="table-light">
                    <tr><th>Waktu</th><th>User Name</th><th>Gudang</th><th>Aksi</th><th>Modul / Ref</th><th>Keterangan</th></tr>
                </thead>
                <tbody>
    <?php if (empty($logs)): ?><tr><td colspan="6" class="text-center text-muted py-4">Belum ada catatan audit aktivitas.</td></tr><?php endif; ?>
    <?php
    foreach ($logs as $lg):
        $bCol = match ($lg['aksi']) {
            'HAPUS' => 'danger',
            'TAMBAH' => 'success',
            'EDIT' => 'warning text-dark',
            'TTD' => 'primary',
            'TRANSFER' => 'info text-dark',
            'LOCK' => 'dark',
            default => 'secondary',
        };
        ?>
                        <tr>
                            <td class="text-nowrap text-muted"><?= e($lg['created_at']) ?></td>
                            <td class="text-nowrap">
                                <span class="badge bg-dark">@<?= e($lg['username']) ?></span>
                                <div class="fw-bold"><?= e($lg['nama_lengkap']) ?> <small class="text-muted text-uppercase">(<?= e($lg['role']) ?>)</small></div>
                            </td>
                            <td><span class="badge bg-secondary"><?= e($lg['id_gudang']) ?></span></td>
                            <td><span class="badge bg-<?= $bCol ?>"><?= e($lg['aksi']) ?></span></td>
                            <td class="text-nowrap"><strong><?= e($lg['modul']) ?></strong><br><code class="small"><?= e($lg['referensi']) ?></code></td>
                            <td><?= e($lg['keterangan']) ?></td>
                        </tr>
    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
    exit;
}

if ($action === 'clear_audit_log' && $is_admin) {
    ensureAuditTables($pdo);
    $pdo->exec("DELETE FROM audit_log WHERE created_at < DATE_SUB(NOW(), INTERVAL 90 DAY)");
    logAudit($pdo, 'HAPUS', 'Audit Log', 'CLEANUP', 'Membersihkan log audit > 90 hari');
    header("Location: ajax_handler.php?action=audit_log");
    exit;
}

// =========================================================================
// 8. AUDIT & KUNCI GUDANG (audit_material & toggle_audit_lock)
// =========================================================================
if ($action === 'audit_material') {
    ensureAuditTables($pdo);
    $can_lock = ($is_admin || $is_kagud);
    $lockRows = [];
    try {
        foreach ($pdo->query("SELECT * FROM audit_gudang_lock")->fetchAll(PDO::FETCH_ASSOC) as $lr) {
            $lockRows[strtoupper($lr['id_gudang'])] = $lr;
        }
    } catch (Exception $e) {
        
    }
    $allLocked = !empty($lockRows['ALL']['is_locked']);
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h4 class="fw-bold m-0"><i class="bi bi-shield-lock-fill text-warning me-1"></i>Audit & Kunci Transaksi Gudang</h4>
            <small class="text-muted">Kunci input/hapus transaksi sementara selama proses Audit Material HO Onsite berlangsung.</small>
        </div>
    <?php if ($can_lock): ?>
            <div>
                        <?php if ($allLocked): ?>
                    <button class="btn btn-success btn-sm fw-bold" onclick="toggleAuditLock('ALL', 0, 'Audit Selesai')"><i class="bi bi-unlock-fill me-1"></i> Buka Kunci Semua Gudang</button>
                        <?php else: ?>
                    <button class="btn btn-danger btn-sm fw-bold" onclick="toggleAuditLock('ALL', 1, 'Audit Material HO Onsite')"><i class="bi bi-lock-fill me-1"></i> Kunci Semua Gudang</button>
                        <?php endif; ?>
            </div>
    <?php endif; ?>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-body table-responsive p-2 p-md-3">
            <table class="table table-hover align-middle m-0">
                <thead class="table-light">
                    <tr><th>Gudang</th><th>Status</th><th>Keterangan</th><th>Diperbarui Oleh</th><?php if ($can_lock): ?><th class="text-end">Aksi</th><?php endif; ?></tr>
                </thead>
                <tbody>
                            <?php
                            foreach ($gudang_akses as $g):
                                $info = $lockRows[$g] ?? [];
                                $locked = !empty($info['is_locked']) || $allLocked;
                                ?>
                        <tr>
                            <td class="fw-bold"><span class="badge bg-primary"><?= e($g) ?></span></td>
                            <td>
                        <?=
                        $locked ? '<span class="badge bg-danger"><i class="bi bi-lock-fill me-1"></i>TERKUNCI (AUDIT)</span>' : '<span class="badge bg-success"><i class="bi bi-unlock-fill me-1"></i>AKTIF (NORMAL)</span>'
                        ?>
                            </td>
                            <td><small class="text-muted"><?= e($allLocked ? ($lockRows['ALL']['keterangan'] ?? 'Semua gudang dikunci') : ($info['keterangan'] ?? '-')) ?></small></td>
                            <td><small><?= e($info['updated_by'] ?? '-') ?> <?= !empty($info['updated_at']) ? '(' . e($info['updated_at']) . ')' : '' ?></small></td>
        <?php if ($can_lock): ?>
                                <td class="text-end">
            <?php if (!empty($info['is_locked'])): ?>
                                        <button class="btn btn-outline-success btn-sm py-0 px-2" onclick="toggleAuditLock('<?= e($g) ?>', 0, 'Buka kunci gudang')"><i class="bi bi-unlock"></i> Buka</button>
            <?php else: ?>
                                        <button class="btn btn-outline-danger btn-sm py-0 px-2" onclick="toggleAuditLock('<?= e($g) ?>', 1, 'Audit Material Onsite')"><i class="bi bi-lock"></i> Kunci</button>
            <?php endif; ?>
                                </td>
        <?php endif; ?>
                        </tr>
    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
    exit;
}

if ($action === 'toggle_audit_lock') {
    if (!$is_admin && !$is_kagud)
        done("Akses ditolak: Hanya Admin atau Kepala Gudang yang dapat mengunci gudang.");
    ensureAuditTables($pdo);

    $gdg = strtoupper(trim($_POST['id_gudang'] ?? ''));
    $lock = (int) ($_POST['is_locked'] ?? 0) === 1 ? 1 : 0;
    $ket = trim($_POST['keterangan'] ?? ($lock ? 'Audit Material Onsite' : 'Buka Kunci'));
    $by = ($user_username ? "@$user_username" : $user_nama);

    if ($gdg === '')
        done("Gudang tidak valid.");
    try {
        $pdo->prepare("INSERT INTO audit_gudang_lock (id_gudang, is_locked, keterangan, updated_by, updated_at) VALUES (?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE is_locked = VALUES(is_locked), keterangan = VALUES(keterangan), updated_by = VALUES(updated_by), updated_at = NOW()")
                ->execute([$gdg, $lock, $ket, $by]);

        logAudit($pdo, 'LOCK', 'Audit Gudang', $gdg, ($lock ? "Mengunci transaksi gudang $gdg ($ket)" : "Membuka kunci gudang $gdg"), $gdg);
        done();
    } catch (Exception $e) {
        done("Gagal memperbarui kunci gudang: " . $e->getMessage());
    }
}

// =========================================================================
// HELPER LOCK GUDANG AUDIT (MENCEGAH ERROR UNDEFINED FUNCTION)
// =========================================================================
if (!function_exists('getLockedGudangMap')) {

    function getLockedGudangMap(PDO $pdo): array {
        if (function_exists('ensureAuditTables')) {
            ensureAuditTables($pdo);
        }
        try {
            return $pdo->query("SELECT UPPER(id_gudang), is_locked FROM audit_gudang_lock WHERE is_locked = 1")->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (Exception $e) {
            return [];
        }
    }

}

if (!function_exists('checkGudangLocked')) {

    function checkGudangLocked(PDO $pdo, string $gdg, bool $isAdmin): void {
        if ($isAdmin) {
            return;
        }
        $locks = getLockedGudangMap($pdo);
        $g = strtoupper(trim($gdg));
        if (!empty($locks[$g]) || !empty($locks['ALL'])) {
            done("TRANSAKSI DITOLAK: Gudang $g sedang dikunci selama Audit Material HO Onsite.");
        }
    }

}

// =========================================================================
// DETAIL & TTD BARANG KELUAR (KODE TRX = ADA WASPANG | KODE BAST = TANPA WASPANG)
// =========================================================================
if ($action === 'detail_keluar') {
    try {
        $colsKeluar = [
            'jam_trx' => "VARCHAR(20) NULL",
            'status_approval' => "VARCHAR(50) NOT NULL DEFAULT 'Pending Operator'",
            'ttd_operator_nama' => "VARCHAR(100) NULL",
            'ttd_operator_image' => "LONGTEXT NULL",
            'ttd_waspang_nama' => "VARCHAR(100) NULL",
            'ttd_waspang_image' => "LONGTEXT NULL",
            'ttd_subcon_nama' => "VARCHAR(100) NULL",
            'ttd_subcon_image' => "LONGTEXT NULL",
            'ttd_mandor_nama' => "VARCHAR(100) NULL",
            'ttd_mandor_image' => "LONGTEXT NULL",
            'ttd_rpm_nama' => "VARCHAR(100) NULL",
            'ttd_rpm_image' => "LONGTEXT NULL",
            'ttd_pm_nama' => "VARCHAR(100) NULL",
            'ttd_pm_image' => "LONGTEXT NULL",
            'ttd_kagud_nama' => "VARCHAR(100) NULL",
            'ttd_kagud_image' => "LONGTEXT NULL",
            'ttd1_nama' => "VARCHAR(100) NULL",
            'ttd1_image' => "LONGTEXT NULL",
            'ttd2_nama' => "VARCHAR(100) NULL",
            'ttd2_image' => "LONGTEXT NULL",
        ];
        foreach ($colsKeluar as $c => $def) {
            if (!hasColumn($pdo, 'barang_keluar', $c)) {
                $pdo->exec("ALTER TABLE `barang_keluar` ADD COLUMN `$c` $def");
            }
        }
    } catch (Exception $e) {
        
    }

    $kode_trx = trim($_GET['kode_trx'] ?? '');
    $stmt = $pdo->prepare("
        SELECT k.*, m.nama_barang, m.satuan, COALESCE(p.nama, 'VENDOR / PEMAKAI') AS nama_pihak
        FROM barang_keluar k
        JOIN material m ON k.id_barang = m.id
        LEFT JOIN profil_pemakai p ON k.id_profil = p.id
        WHERE k.kode_trx = ?
    ");
    $stmt->execute([$kode_trx]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($items)) {
        echo '<div class="alert alert-danger">Data Transaksi tidak ditemukan.</div>';
        exit;
    }

    $head = $items[0];
    $kodeUp = strtoupper($kode_trx);
    $ketRaw = (string) ($head['catatan'] ?? '');

    // Penentuan Jalur: BAST* = Tanpa Waspang | TRX* = Dengan Waspang
    if (strpos($kodeUp, 'BAST') === 0) {
        $isBast = true;
    } elseif (strpos($kodeUp, 'TRX') === 0) {
        $isBast = false;
    } else {
        $isBast = (stripos($ketRaw, '[Peminjaman Vendor]') !== false) || (stripos($ketRaw, '[Transfer Vendor]') !== false);
    }

    $stU = $pdo->prepare("SELECT role, ttd_default FROM users WHERE id = ?");
    $stU->execute([$user_id]);
    $uRow = $stU->fetch(PDO::FETCH_ASSOC) ?: [];
    $roleLogin = strtolower(trim((string) ($uRow['role'] ?? ($user_role ?? ''))));
    $saved_ttd = (string) ($uRow['ttd_default'] ?? '');
    $has_saved_ttd = strpos($saved_ttd, 'data:image/') === 0;

    $gdgAsalUp = strtoupper(trim($head['id_gudang']));
    $aksesGdg = in_array($gdgAsalUp, $gudang_akses) || $is_admin;
    $isRoleRpm = in_array($roleLogin, ['rpm', 'rpm_bmi']) || $is_admin;
    $isRolePm = in_array($roleLogin, ['pm', 'pm_bmi', 'project_manager']) || $is_admin;

    // PM BMI memiliki akses pengesahan lintas banyak gudang (tidak dibatasi 1 gudang asal)
    if ($isRolePm) {
        $aksesGdg = true;
    }

    // =====================================================================
    // JALUR 1: KHUSUS KODE BAST (TANPA WASPANG)
    // URUTAN: 1. MC Regional BMI -> 2. RPM BMI -> 3. PM BMI -> 4. VENDOR
    // =====================================================================
    if ($isBast) {
        $metaBast = null;
        if (preg_match('/^\[(.*?)\]\s*(?:(.*?)\s*\|\s*)?ASAL\s*\((.*?)\s*-\s*(.*?)\):\s*Alamat:\s*(.*?),\s*PIC:\s*(.*?)\s*\((.*?)\)\s*\|\s*PENERIMA(?:\s*VENDOR)?\s*\((.*?)\s*-\s*(.*?)\):\s*Alamat:\s*(.*?),\s*PIC:\s*(.*?)\s*\((.*?)\)$/s', $ketRaw, $m)) {
            $metaBast = [
                'jenis' => $m[1], 'keperluan' => $m[2],
                'gdg_asal' => $m[3], 'vendor_asal' => $m[4], 'alamat_asal' => $m[5], 'pic_asal' => $m[6], 'hp_asal' => $m[7],
                'vendor_tujuan' => $m[8], 'gdg_tujuan' => $m[9], 'alamat_tujuan' => $m[10], 'pic_tujuan' => $m[11], 'hp_tujuan' => $m[12],
            ];
        }

        $rpmImg = !empty($head['ttd_rpm_image']) ? $head['ttd_rpm_image'] : ($head['ttd1_image'] ?? '');
        $rpmNm = !empty($head['ttd_rpm_nama']) ? $head['ttd_rpm_nama'] : ($head['ttd1_nama'] ?? '');
        $vndImg = !empty($head['ttd_subcon_image']) ? $head['ttd_subcon_image'] : ($head['ttd_mandor_image'] ?? '');
        $vndNm = !empty($head['ttd_subcon_nama']) ? $head['ttd_subcon_nama'] : ($head['ttd_mandor_nama'] ?? '');

        $has1 = strpos((string) ($head['ttd_operator_image'] ?? ''), 'data:image/') === 0;
        $has2 = strpos((string) $rpmImg, 'data:image/') === 0;
        $has3 = strpos((string) ($head['ttd_pm_image'] ?? ''), 'data:image/') === 0;
        $has4 = strpos((string) $vndImg, 'data:image/') === 0;

        $nextTahap = '';
        $judulTtd = '';
        $namaDef = $user_nama;
        $infoTunggu = '';

        if (!$has1) {
            if ($aksesGdg) {
                $nextTahap = 'operator';
                $judulTtd = 'Tahap 1 — Dibuat Oleh (MC Regional BMI - ' . $gdgAsalUp . ')';
                $namaDef = $metaBast['pic_asal'] ?? $user_nama;
            } else {
                $infoTunggu = "Menunggu TTD Tahap 1 oleh MC Regional BMI ($gdgAsalUp).";
            }
        } elseif ($has1 && !$has2) {
            if ($isRoleRpm && $aksesGdg) {
                $nextTahap = 'rpm';
                $judulTtd = 'Tahap 2 — Disetujui Oleh (RPM BMI - ' . $gdgAsalUp . ')';
                $namaDef = $user_nama;
            } else {
                $infoTunggu = "Menunggu pengesahan Tahap 2 (Disetujui Oleh) oleh user role <strong>RPM</strong> ($gdgAsalUp).";
            }
        } elseif ($has1 && $has2 && !$has3) {
            if ($isRolePm) {
                $nextTahap = 'pm';
                $judulTtd = 'Tahap 3 — Diperiksa Oleh (PM BMI - ' . $gdgAsalUp . ')';
                $namaDef = $user_nama;
            } else {
                $infoTunggu = "Menunggu pengesahan Tahap 3 (Diperiksa Oleh) oleh user role <strong>PM BMI</strong>.";
            }
        } elseif ($has1 && $has2 && $has3 && !$has4) {
            if ($aksesGdg) {
                $nextTahap = 'subcon';
                $judulTtd = 'Tahap 4 — Diserahkan / Diterima Oleh (PIC VENDOR)';
                $namaDef = $metaBast['pic_tujuan'] ?? '';
            } else {
                $infoTunggu = "Menunggu TTD Tahap 4 oleh PIC Vendor.";
            }
        }

        $status_app = $has4 ? 'Approved' : ($has3 ? 'Pending TTD Vendor' : ($has2 ? 'Pending Diperiksa PM BMI' : ($has1 ? 'Pending Disetujui RPM' : 'Pending MC BMI')));
        ?>
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
            <div>
                <button class="btn btn-outline-secondary btn-sm me-1" onclick="loadMenu('histori_bast')"><i class="bi bi-arrow-left"></i></button>
                <span class="h5 fw-bold align-middle m-0"><?= e($kode_trx) ?></span>
                <span class="badge <?= $status_app === 'Approved' ? 'bg-success' : 'bg-warning text-dark' ?> ms-1"><?= e($status_app) ?></span>
            </div>
            <div class="btn-group btn-group-sm">
                <a href="export_bast_regional.php?kode_trx=<?= urlencode($kode_trx) ?>&mode=word" target="_blank" class="btn btn-primary fw-bold"><i class="bi bi-file-earmark-word me-1"></i> Word</a>
                <a href="export_bast_regional.php?kode_trx=<?= urlencode($kode_trx) ?>&mode=pdf" target="_blank" class="btn btn-danger fw-bold"><i class="bi bi-file-earmark-pdf me-1"></i> PDF</a>
                <a href="export_bast_regional.php?kode_trx=<?= urlencode($kode_trx) ?>&mode=excel" target="_blank" class="btn btn-success fw-bold"><i class="bi bi-file-earmark-excel me-1"></i> Excel</a>
            </div>
        </div>

        <div class="card border-0 shadow-sm mb-3">
            <div class="card-body">
        <?php if ($metaBast): ?>
                    <div class="row g-2 mb-3 small">
                        <div class="col-12 col-md-6">
                            <div class="border rounded p-2 bg-light h-100">
                                <div class="fw-bold text-danger border-bottom pb-1 mb-1">PIHAK PERTAMA (Vendor Asal: <?= e($metaBast['gdg_asal']) ?>)</div>
                                <div><strong>Nama:</strong> <?= e($metaBast['vendor_asal']) ?></div>
                                <div><strong>Alamat:</strong> <?= e($metaBast['alamat_asal']) ?></div>
                                <div><strong>PIC / No.HP:</strong> <?= e($metaBast['pic_asal']) ?> / <?= e($metaBast['hp_asal']) ?></div>
                            </div>
                        </div>
                        <div class="col-12 col-md-6">
                            <div class="border rounded p-2 bg-light h-100">
                                <div class="fw-bold text-warning text-dark border-bottom pb-1 mb-1">PIHAK KEDUA (Vendor Tujuan: <?= e($metaBast['gdg_tujuan']) ?>)</div>
                                <div><strong>Nama:</strong> <?= e($metaBast['vendor_tujuan']) ?></div>
                                <div><strong>Alamat:</strong> <?= e($metaBast['alamat_tujuan']) ?></div>
                                <div><strong>PIC / No.HP:</strong> <?= e($metaBast['pic_tujuan']) ?> / <?= e($metaBast['hp_tujuan']) ?></div>
                            </div>
                        </div>
                    </div>
        <?php endif; ?>

                <div class="table-responsive">
                    <table class="table table-sm table-bordered m-0">
                        <thead class="table-light">
                            <tr>
                                <th width="6%" class="text-center">NO</th>
                                <th>MATERIAL DESCRIPTION</th>
                                <th width="16%" class="text-center">JUMLAH BARANG</th>
                                <th width="14%" class="text-center">SATUAN</th>
                                <th width="22%">REMARK</th>
                            </tr>
                        </thead>
                        <tbody>
        <?php $no = 1;
        foreach ($items as $it):
            ?>
                                <tr>
                                    <td class="text-center"><?= $no++ ?></td>
                                    <td class="fw-bold"><?= e($it['nama_barang']) ?></td>
                                    <td class="text-center"><?= number_format((int) $it['jumlah']) ?></td>
                                    <td class="text-center"><?= e($it['satuan']) ?></td>
                                    <td><?= e($metaBast['keperluan'] ?? '') ?></td>
                                </tr>
        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?= renderEvidenceSection(parseEvidenceList($head['evidence_image'] ?? ''), $kode_trx, 'keluar', $aksesGdg) ?>

        <?php if ($infoTunggu !== ''): ?>
            <div class="alert alert-info py-2 small mb-3"><i class="bi bi-hourglass-split me-1"></i><?= $infoTunggu ?></div>
                            <?php endif; ?>

                        <?php if ($nextTahap !== ''): ?>
            <form class="card border-primary shadow-sm mb-3" enctype="multipart/form-data" onsubmit="return submitForm(this, 'save_ttd_keluar')">
                <input type="hidden" name="kode_trx" value="<?= e($kode_trx) ?>">
                <input type="hidden" name="tahap" value="<?= $nextTahap ?>">
                <input type="hidden" id="has_saved_ttd" value="<?= ($nextTahap !== 'subcon' && $has_saved_ttd) ? '1' : '0' ?>">
                <div class="card-header bg-primary text-white fw-bold"><i class="bi bi-pen-fill me-1"></i><?= e($judulTtd) ?></div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-12 col-md-6">
                            <label class="form-label small fw-bold">Nama Penandatangan</label>
                            <input type="text" name="ttd_nama" class="form-control form-control-sm mb-2" value="<?= e($namaDef) ?>" required>
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label small fw-bold">Tanda Tangan Digital</label>
                            <div class="ttd-preview-box mb-2" id="ttd-preview-container">
            <?= ($nextTahap !== 'subcon' && $has_saved_ttd) ? '<img src="' . e($saved_ttd) . '">' : '<span class="text-muted small">Silakan unggah gambar TTD</span>' ?>
                            </div>
            <?php if ($nextTahap !== 'subcon' && $has_saved_ttd): ?>
                                <button type="button" class="btn btn-outline-secondary btn-sm w-100 mb-1" onclick="toggleGantiTTD()">Ganti Gambar TTD</button>
            <?php endif; ?>
                            <div id="box-upload-ttd" class="<?= ($nextTahap !== 'subcon' && $has_saved_ttd) ? 'd-none' : '' ?>">
                                <input type="file" id="ttd_file_input" name="ttd_file" class="form-control form-control-sm" accept="image/*" onchange="previewUploadTTD(this)">
                            </div>
                        </div>
                    </div>
                    <div class="mt-3 text-end">
                        <button type="submit" class="btn btn-primary btn-sm fw-bold px-3"><i class="bi bi-check-circle me-1"></i> Simpan Pengesahan</button>
                    </div>
                </div>
            </form>
        <?php endif; ?>

        <div class="card border-0 shadow-sm">
            <div class="card-header bg-light fw-bold small">Lembar Pengesahan BAST Vendor (1. MC Regional BMI → 2. RPM BMI → 3. PM BMI → 4. VENDOR)</div>
            <div class="card-body">
                <div class="row g-2 text-center small">
                    <div class="col-6 col-md-3">
                        <div class="border rounded p-2 h-100">
                            <div class="badge bg-secondary mb-1">1. Dibuat Oleh</div>
                            <div class="fw-bold">MC Regional BMI</div>
                            <div class="my-2" style="min-height:55px;"><?= $has1 ? '<img src="' . e($head['ttd_operator_image']) . '" style="max-height:55px;">' : '<span class="text-muted">Menunggu</span>' ?></div>
                            <div class="fw-bold border-top pt-1"><?= e($head['ttd_operator_nama'] ?: '..................') ?></div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="border rounded p-2 h-100">
                            <div class="badge bg-secondary mb-1">2. Disetujui Oleh</div>
                            <div class="fw-bold">RPM BMI</div>
                            <div class="my-2" style="min-height:55px;"><?= $has2 ? '<img src="' . e($rpmImg) . '" style="max-height:55px;">' : '<span class="text-muted">Menunggu RPM</span>' ?></div>
                            <div class="fw-bold border-top pt-1"><?= e($rpmNm ?: '..................') ?></div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="border rounded p-2 h-100">
                            <div class="badge bg-secondary mb-1">3. Diperiksa Oleh</div>
                            <div class="fw-bold">PM BMI</div>
                            <div class="my-2" style="min-height:55px;"><?= $has3 ? '<img src="' . e($head['ttd_pm_image']) . '" style="max-height:55px;">' : '<span class="text-muted">Menunggu PM</span>' ?></div>
                            <div class="fw-bold border-top pt-1"><?= e($head['ttd_pm_nama'] ?: '..................') ?></div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="border rounded p-2 h-100">
                            <div class="badge bg-secondary mb-1">4. Diserahkan / Diterima</div>
                            <div class="fw-bold">VENDOR</div>
                            <div class="my-2" style="min-height:55px;"><?= $has4 ? '<img src="' . e($vndImg) . '" style="max-height:55px;">' : '<span class="text-muted">Menunggu</span>' ?></div>
                            <div class="fw-bold border-top pt-1"><?= e($vndNm ?: '..................') ?></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php
        exit;
    }

    // =====================================================================
    // JALUR 2: KHUSUS KODE TRX (SITE / MANDOR) -> WAJIB ADA WASPANG
    // =====================================================================
    $isRoleKagud = in_array($roleLogin, ['kepala_gudang', 'admin']) || $is_admin;
    $rpmImgSite = !empty($head['ttd_rpm_image']) ? $head['ttd_rpm_image'] : ($head['ttd1_image'] ?? '');
    $rpmNmSite = !empty($head['ttd_rpm_nama']) ? $head['ttd_rpm_nama'] : ($head['ttd1_nama'] ?? '');
    $kgdImgSite = !empty($head['ttd_kagud_image']) ? $head['ttd_kagud_image'] : ($head['ttd2_image'] ?? '');
    $kgdNmSite = !empty($head['ttd_kagud_nama']) ? $head['ttd_kagud_nama'] : ($head['ttd2_nama'] ?? '');
    $subImgSite = !empty($head['ttd_subcon_image']) ? $head['ttd_subcon_image'] : ($head['ttd_mandor_image'] ?? '');
    $subNmSite = !empty($head['ttd_subcon_nama']) ? $head['ttd_subcon_nama'] : ($head['ttd_mandor_nama'] ?? '');

    $hasOp = strpos((string) ($head['ttd_operator_image'] ?? ''), 'data:image/') === 0;
    $hasRpm = strpos((string) $rpmImgSite, 'data:image/') === 0;
    $hasKgd = strpos((string) $kgdImgSite, 'data:image/') === 0;
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <button class="btn btn-outline-secondary btn-sm me-1" onclick="loadMenu('histori_keluar')"><i class="bi bi-arrow-left"></i></button>
            <span class="h5 fw-bold align-middle m-0"><?= e($kode_trx) ?></span>
            <span class="badge <?= $hasKgd ? 'bg-success' : 'bg-warning text-dark' ?> ms-1"><?= e($head['status_approval'] ?? 'Pending') ?></span>
        </div>
    <?php if (function_exists('btnExportTrx')) echo btnExportTrx($kode_trx, true); ?>
    </div>

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body">
            <div class="row g-2 small mb-2">
                <div class="col-md-4"><strong>Gudang:</strong> <?= e($head['id_gudang']) ?></div>
                <div class="col-md-4"><strong>Tanggal:</strong> <?= e($head['tanggal']) ?></div>
                <div class="col-md-4"><strong>Subcon / Site:</strong> <?= e($head['nama_pihak']) ?></div>
            </div>
            <table class="table table-sm table-bordered m-0">
                <thead class="table-light"><tr><th width="8%">No</th><th>Nama Material</th><th width="20%">Jumlah</th></tr></thead>
                <tbody>
    <?php $no = 1;
    foreach ($items as $it):
        ?>
                        <tr><td><?= $no++ ?></td><td class="fw-bold"><?= e($it['nama_barang']) ?></td><td><?= number_format((int) $it['jumlah']) ?> <?= e($it['satuan']) ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?= renderEvidenceSection(parseEvidenceList($head['evidence_image'] ?? ''), $kode_trx, 'keluar', $aksesGdg) ?>

    <?php if (!$hasOp && $aksesGdg): ?>
        <form class="card border-primary shadow-sm mb-3" enctype="multipart/form-data" onsubmit="return submitForm(this, 'save_ttd_keluar')">
            <input type="hidden" name="kode_trx" value="<?= e($kode_trx) ?>">
            <input type="hidden" name="tahap" value="awal_site">
            <input type="hidden" id="has_saved_ttd" value="<?= $has_saved_ttd ? '1' : '0' ?>">
            <div class="card-header bg-primary text-white fw-bold"><i class="bi bi-pen-fill me-1"></i>Tahap 1: TTD Operator, Waspang & Mandor/Subcon</div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-12 col-md-4">
                        <label class="form-label small fw-bold text-primary">1. Admin Material (Operator)</label>
                        <input type="text" name="ttd_operator_nama" class="form-control form-control-sm mb-2" value="<?= e($user_nama) ?>" required>
                        <div class="ttd-preview-box mb-2" id="ttd-preview-container"><?= $has_saved_ttd ? '<img src="' . e($saved_ttd) . '">' : '<span class="text-muted small">Belum ada TTD</span>' ?></div>
        <?php if ($has_saved_ttd): ?><button type="button" class="btn btn-outline-secondary btn-sm w-100 mb-1" onclick="toggleGantiTTD()">Ganti Gambar TTD</button><?php endif; ?>
                        <div id="box-upload-ttd" class="<?= $has_saved_ttd ? 'd-none' : '' ?>"><input type="file" id="ttd_file_input" name="ttd_operator_file" class="form-control form-control-sm" accept="image/*" onchange="previewUploadTTD(this)"></div>
                    </div>
                    <div class="col-12 col-md-4">
                        <label class="form-label small fw-bold">2. TTD Waspang (Dibuat Oleh)</label>
                        <input type="text" name="ttd_waspang_nama" class="form-control form-control-sm mb-2" placeholder="Nama Lengkap Waspang" required>
                        <input type="file" name="ttd_waspang_file" class="form-control form-control-sm" accept="image/*" required>
                    </div>
                    <div class="col-12 col-md-4">
                        <label class="form-label small fw-bold">3. TTD Mandor / Subcon</label>
                        <input type="text" name="ttd_subcon_nama" class="form-control form-control-sm mb-2" value="<?= e($head['nama_pihak']) ?>" required>
                        <input type="file" name="ttd_subcon_file" class="form-control form-control-sm" accept="image/*" required>
                    </div>
                </div>
                <div class="mt-3 text-end">
                    <button type="submit" class="btn btn-primary btn-sm fw-bold px-3">Simpan TTD Awal & Kirim ke RPM</button>
                </div>
            </div>
        </form>
    <?php elseif ($hasOp && !$hasRpm && $isRoleRpm && $aksesGdg): ?>
        <form class="card border-warning shadow-sm mb-3" enctype="multipart/form-data" onsubmit="return submitForm(this, 'save_ttd_keluar')">
            <input type="hidden" name="kode_trx" value="<?= e($kode_trx) ?>">
            <input type="hidden" name="tahap" value="rpm">
            <div class="card-header bg-warning text-dark fw-bold">Tahap 2: Pengesahan RPM</div>
            <div class="card-body">
                <input type="text" name="ttd_nama" class="form-control form-control-sm mb-2" value="<?= e($user_nama) ?>" required>
                <input type="file" name="ttd_file" class="form-control form-control-sm" accept="image/*" <?= $has_saved_ttd ? '' : 'required' ?>>
                <button type="submit" class="btn btn-warning btn-sm fw-bold mt-2">Simpan TTD RPM</button>
            </div>
        </form>
                <?php elseif ($hasOp && $hasRpm && !$hasKgd && $isRoleKagud && $aksesGdg): ?>
        <form class="card border-success shadow-sm mb-3" enctype="multipart/form-data" onsubmit="return submitForm(this, 'save_ttd_keluar')">
            <input type="hidden" name="kode_trx" value="<?= e($kode_trx) ?>">
            <input type="hidden" name="tahap" value="kagud">
            <div class="card-header bg-success text-white fw-bold">Tahap 3: Pengesahan Kepala Gudang</div>
            <div class="card-body">
                <input type="text" name="ttd_nama" class="form-control form-control-sm mb-2" value="<?= e($user_nama) ?>" required>
                <input type="file" name="ttd_file" class="form-control form-control-sm" accept="image/*" <?= $has_saved_ttd ? '' : 'required' ?>>
                <button type="submit" class="btn btn-success btn-sm fw-bold mt-2">Approve Kepala Gudang</button>
            </div>
        </form>
                        <?php endif; ?>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-light fw-bold small">Status 5 Kolom Pengesahan Dokumen</div>
        <div class="card-body">
            <div class="row row-cols-2 row-cols-sm-3 row-cols-md-5 g-2 text-center small">
    <?php
    $boxesSite = [
        ['1. Dibuat', 'Waspang', $head['ttd_waspang_image'] ?? '', $head['ttd_waspang_nama'] ?? 'ACC'],
        ['2. Diperiksa', 'RPM', $rpmImgSite, $rpmNmSite ?: 'ACC'],
        ['3. Disetujui', 'Ka. Gudang', $kgdImgSite, $kgdNmSite ?: 'ACC'],
        ['4. Dikeluarkan', 'Operator', $head['ttd_operator_image'] ?? '', $head['ttd_operator_nama'] ?? 'ACC'],
        ['5. Diambil', 'Subcon', $subImgSite, $subNmSite ?: 'ACC'],
    ];
    foreach ($boxesSite as [$lbl, $sub, $img, $nm]):
        ?>
                    <div class="col">
                        <div class="border rounded p-2 h-100">
                            <div class="fw-bold mb-1"><?= $lbl ?><br><span class="text-muted fw-normal">(<?= $sub ?>)</span></div>
        <?= !empty($img) ? '<img src="' . e($img) . '" style="max-height:48px;"><br><span class="badge bg-success mt-1">' . e($nm) . '</span>' : '<span class="badge bg-secondary">Belum TTD</span>' ?>
                        </div>
                    </div>
    <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php
    exit;
}
if ($action === 'upload_evidence') {
    ensureEvidenceColumn($pdo);
    $kode_trx = trim($_POST['kode_trx'] ?? '');
    $jenis_trx = ($_POST['jenis_trx'] ?? 'keluar') === 'masuk' ? 'masuk' : 'keluar';
    $table = $jenis_trx === 'masuk' ? 'barang_masuk' : 'barang_keluar';

    try {
        $st = $pdo->prepare("SELECT id_gudang, MAX(evidence_image) AS evidence_image FROM `$table` WHERE kode_trx = ? GROUP BY id_gudang LIMIT 1");
        $st->execute([$kode_trx]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row)
            throw new Exception("Transaksi tidak ditemukan.");

        $gdg = strtoupper(trim($row['id_gudang']));
        if (!in_array($gdg, $gudang_akses) && !$is_admin) {
            throw new Exception("Akses ditolak untuk gudang $gdg.");
        }

        $existing = parseEvidenceList($row['evidence_image'] ?? '');
        $sisaSlot = max(0, 5 - count($existing));
        if ($sisaSlot <= 0)
            throw new Exception("Jumlah foto evidence sudah mencapai batas maksimal (5 foto).");

        $newPhotos = processEvidenceUploads('evidence_files', $sisaSlot);
        if (empty($newPhotos))
            throw new Exception("Pilih minimal 1 gambar evidence.");

        $merged = array_merge($existing, $newPhotos);
        $pdo->prepare("UPDATE `$table` SET evidence_image = ? WHERE kode_trx = ?")->execute([json_encode($merged), $kode_trx]);

        logAudit($pdo, 'EDIT', $jenis_trx === 'masuk' ? 'Barang Masuk' : 'Barang Keluar', $kode_trx, "Menambahkan " . count($newPhotos) . " foto evidence (Total: " . count($merged) . " foto)", $gdg);
        done("OK|detail_" . $jenis_trx . "|" . $kode_trx);
    } catch (Exception $e) {
        done("Gagal unggah evidence: " . $e->getMessage());
    }
}
if ($action === 'save_ttd_keluar') {
    $kode_trx = trim($_POST['kode_trx'] ?? '');
    $tahap = trim($_POST['tahap'] ?? '');
    $nama = trim($_POST['ttd_nama'] ?? $user_nama);

    try {
        $stK = $pdo->prepare("SELECT id_gudang, catatan FROM barang_keluar WHERE kode_trx = ? LIMIT 1");
        $stK->execute([$kode_trx]);
        $kRow = $stK->fetch(PDO::FETCH_ASSOC);
        if (!$kRow)
            throw new Exception("Transaksi tidak ditemukan.");

        $kodeUp = strtoupper($kode_trx);
        $ketRaw = (string) ($kRow['catatan'] ?? '');

        if (strpos($kodeUp, 'BAST') === 0) {
            $isBast = true;
        } elseif (strpos($kodeUp, 'TRX') === 0) {
            $isBast = false;
        } else {
            $isBast = (stripos($ketRaw, '[Peminjaman Vendor]') !== false) || (stripos($ketRaw, '[Transfer Vendor]') !== false);
        }

        $stU = $pdo->prepare("SELECT role, ttd_default FROM users WHERE id = ?");
        $stU->execute([$user_id]);
        $uRow = $stU->fetch(PDO::FETCH_ASSOC) ?: [];
        $roleLogin = strtolower(trim((string) ($uRow['role'] ?? ($user_role ?? ''))));
        $ttd_def = (string) ($uRow['ttd_default'] ?? '');

        $gdgAsalUp = strtoupper(trim($kRow['id_gudang']));
        $aksesGdg = in_array($gdgAsalUp, $gudang_akses) || $is_admin;
        $isRoleRpm = in_array($roleLogin, ['rpm', 'rpm_bmi']) || $is_admin;
        $isRolePm = in_array($roleLogin, ['pm', 'pm_bmi', 'project_manager']) || $is_admin;
        $isRoleKagud = in_array($roleLogin, ['kepala_gudang', 'admin']) || $is_admin;

        // PM BMI bisa menandatangani BAST lintas semua gudang
        if ($isRolePm) {
            $aksesGdg = true;
        }

        // Jalur Kode TRX (Wajib Ada Waspang)
        if ($tahap === 'awal_site') {
            $opNama = trim($_POST['ttd_operator_nama'] ?? $user_nama);
            $wspNama = trim($_POST['ttd_waspang_nama'] ?? '');
            $subNama = trim($_POST['ttd_subcon_nama'] ?? '');

            $opImg = $ttd_def;
            if (($upOp = processUploadedImage('ttd_operator_file')) !== null) {
                $opImg = $upOp;
                $pdo->prepare("UPDATE users SET ttd_default = ? WHERE id = ?")->execute([$opImg, $user_id]);
            }
            $wspImg = processUploadedImage('ttd_waspang_file');
            $subImg = processUploadedImage('ttd_subcon_file');

            if (strpos($opImg, 'data:image/') !== 0 || !$wspImg || !$subImg) {
                throw new Exception("TTD Operator, Waspang, dan Mandor/Subcon wajib dilengkapi.");
            }

            $pdo->prepare("UPDATE barang_keluar SET ttd_operator_nama=?, ttd_operator_image=?, ttd_waspang_nama=?, ttd_waspang_image=?, ttd_subcon_nama=?, ttd_subcon_image=?, ttd_mandor_nama=?, ttd_mandor_image=?, status_approval='Pending RPM' WHERE kode_trx=?")
                    ->execute([$opNama, $opImg, $wspNama, $wspImg, $subNama, $subImg, $subNama, $subImg, $kode_trx]);
            logAudit($pdo, 'TTD', 'Barang Keluar', $kode_trx, "TTD Awal (Operator, Waspang, Subcon)", $gdgAsalUp);
            done("OK|detail_keluar|" . $kode_trx);
        }

        // Validasi Role per Tahap
        if ($tahap === 'rpm' && (!$isRoleRpm || !$aksesGdg)) {
            throw new Exception("Pengesahan ini hanya bisa dilakukan oleh user role RPM ($gdgAsalUp).");
        }
        if ($tahap === 'pm' && !$isRolePm) {
            throw new Exception("Pengesahan ini hanya bisa dilakukan oleh user role PM BMI.");
        }
        if ($tahap === 'kagud' && (!$isRoleKagud || !$aksesGdg)) {
            throw new Exception("Pengesahan ini hanya bisa dilakukan oleh Kepala Gudang ($gdgAsalUp).");
        }

        $ttd_img = ($tahap === 'subcon') ? '' : $ttd_def;
        if (($up = processUploadedImage('ttd_file')) !== null) {
            $ttd_img = $up;
            if ($tahap !== 'subcon') {
                $pdo->prepare("UPDATE users SET ttd_default = ? WHERE id = ?")->execute([$ttd_img, $user_id]);
            }
        }
        if (strpos($ttd_img, 'data:image/') !== 0) {
            throw new Exception("Gambar tanda tangan wajib diunggah.");
        }

        if ($tahap === 'operator') {
            $pdo->prepare("UPDATE barang_keluar SET ttd_operator_nama = ?, ttd_operator_image = ?, status_approval = 'Pending Disetujui RPM' WHERE kode_trx = ?")
                    ->execute([$nama, $ttd_img, $kode_trx]);
            $labelAudit = 'Tahap 1: MC Regional BMI';
            $nextStatus = 'Pending Disetujui RPM';
        } elseif ($tahap === 'rpm') {
            $nextStatus = $isBast ? 'Pending Diperiksa PM BMI' : 'Pending Kepala Gudang';
            $pdo->prepare("UPDATE barang_keluar SET ttd_rpm_nama = ?, ttd_rpm_image = ?, ttd1_nama = ?, ttd1_image = ?, status_approval = ? WHERE kode_trx = ?")
                    ->execute([$nama, $ttd_img, $nama, $ttd_img, $nextStatus, $kode_trx]);
            $labelAudit = 'Tahap 2: RPM BMI';
        } elseif ($tahap === 'pm') {
            $nextStatus = 'Pending TTD Vendor';
            $pdo->prepare("UPDATE barang_keluar SET ttd_pm_nama = ?, ttd_pm_image = ?, status_approval = ? WHERE kode_trx = ?")
                    ->execute([$nama, $ttd_img, $nextStatus, $kode_trx]);
            $labelAudit = 'Tahap 3: PM BMI';
        } elseif ($tahap === 'kagud') {
            $nextStatus = 'Approved';
            $verifBy = $user_username ? "$nama (@$user_username)" : $nama;
            $pdo->prepare("UPDATE barang_keluar SET ttd_kagud_nama = ?, ttd_kagud_image = ?, ttd2_nama = ?, ttd2_image = ?, admin_verified_by = ?, admin_verified_at = NOW(), status_approval = ? WHERE kode_trx = ?")
                    ->execute([$nama, $ttd_img, $nama, $ttd_img, $verifBy, $nextStatus, $kode_trx]);
            $labelAudit = 'Approval Kepala Gudang';
        } elseif ($tahap === 'subcon') {
            $nextStatus = 'Approved';
            $pdo->prepare("UPDATE barang_keluar SET ttd_subcon_nama = ?, ttd_subcon_image = ?, ttd_mandor_nama = ?, ttd_mandor_image = ?, status_approval = ? WHERE kode_trx = ?")
                    ->execute([$nama, $ttd_img, $nama, $ttd_img, $nextStatus, $kode_trx]);
            $labelAudit = 'Tahap 4: PIC Vendor';
        } else {
            throw new Exception("Tahap pengesahan tidak valid.");
        }

        logAudit($pdo, 'TTD', $isBast ? 'BAST Vendor' : 'Barang Keluar', $kode_trx, "$labelAudit oleh $nama ($nextStatus)", $gdgAsalUp);
        done("OK|detail_keluar|" . $kode_trx);
    } catch (Exception $e) {
        done("Gagal menyimpan TTD: " . $e->getMessage());
    }
}
// =========================================================================
// 9. AKUN SAYA / EDIT USERNAME MANDIRI (UNTUK SEMUA ROLE: ADMIN, OPERATOR, RPM, DLL)
// =========================================================================
if (in_array($action, ['akun_saya', 'edit_user', 'edit_username', 'profil_saya', 'profil_user', 'akun'])) {
    $st = $pdo->prepare("SELECT id, username, nama_lengkap, role, id_gudang FROM users WHERE id = ?");
    $st->execute([$user_id]);
    $me = $st->fetch(PDO::FETCH_ASSOC);
    if (!$me) {
        echo '<div class="alert alert-danger">Data akun tidak ditemukan.</div>';
        exit;
    }
    ?>
    <form class="card border-0 shadow-sm p-3" style="max-width:520px;" onsubmit="return submitForm(this, 'update_akun_saya')">
        <h5 class="fw-bold border-bottom pb-2 mb-3"><i class="bi bi-person-gear text-primary me-1"></i>Akun Saya (Edit Username, Nama & Sandi)</h5>
        <div class="mb-2">
            <label class="form-label small fw-bold">User Name (Login & Tercatat di Audit Log)</label>
            <input type="text" name="username" class="form-control form-control-sm" value="<?= e($me['username']) ?>" required>
        </div>
        <div class="mb-2">
            <label class="form-label small fw-bold">Nama Lengkap (Tampil di Dokumen & TTD)</label>
            <input type="text" name="nama_lengkap" class="form-control form-control-sm" value="<?= e($me['nama_lengkap']) ?>" required>
        </div>
        <div class="mb-2">
            <label class="form-label small fw-bold">Password Baru <small class="text-muted fw-normal">(Kosongkan jika tidak ingin mengganti sandi)</small></label>
            <input type="password" name="password" class="form-control form-control-sm" placeholder="******">
        </div>
        <div class="row g-2 mb-3">
            <div class="col-6">
                <label class="form-label small fw-bold">Role Sistem</label>
                <input type="text" class="form-control form-control-sm bg-light text-uppercase fw-bold" value="<?= e($me['role']) ?>" readonly>
            </div>
            <div class="col-6">
                <label class="form-label small fw-bold">Gudang Akses</label>
                <input type="text" class="form-control form-control-sm bg-light" value="<?= e($me['id_gudang']) ?>" readonly>
            </div>
        </div>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-secondary btn-sm" onclick="loadMenu('dashboard')">Kembali</button>
            <button type="submit" class="btn btn-primary btn-sm fw-bold"><i class="bi bi-save me-1"></i> Simpan Perubahan Akun</button>
        </div>
    </form>
    <?php
    exit;
}

if ($action === 'update_akun_saya') {
    $nama = trim($_POST['nama_lengkap'] ?? '');
    $user = trim($_POST['username'] ?? '');
    $pass = trim($_POST['password'] ?? '');
    if ($nama === '' || $user === '')
        done("Username dan nama lengkap wajib diisi.");
    if (preg_match('/\s/', $user))
        done("Username tidak boleh mengandung spasi.");

    $stDup = $pdo->prepare("SELECT COUNT(*) FROM users WHERE LOWER(username) = LOWER(?) AND id != ?");
    $stDup->execute([$user, $user_id]);
    if ((int) $stDup->fetchColumn() > 0)
        done("Username '@$user' sudah digunakan akun lain.");

    $oldUser = $user_username;
    if ($pass !== '') {
        $pdo->prepare("UPDATE users SET username = ?, password = ?, nama_lengkap = ? WHERE id = ?")->execute([$user, password_hash($pass, PASSWORD_DEFAULT), $nama, $user_id]);
    } else {
        $pdo->prepare("UPDATE users SET username = ?, nama_lengkap = ? WHERE id = ?")->execute([$user, $nama, $user_id]);
    }

    $_SESSION['username'] = $user_username = $user;
    $_SESSION['nama_lengkap'] = $user_nama = $nama;
    logAudit($pdo, 'EDIT', 'Akun Saya', "@$user", "Update akun mandiri (@$oldUser -> @$user, nama: $nama)");
    done("OK_AKUN|" . $nama . "|" . $user);
}

// =========================================================================
// 10. KELOLA USER & GUDANG (SUPER ADMIN + MODAL EDIT USER)
// =========================================================================
if (in_array($action, ['kelola_user', 'users', 'manajemen_user'])) {
    if (!$is_admin) {
        header("Location: ajax_handler.php?action=akun_saya");
        exit;
    }
    $users = $pdo->query("SELECT id, username, nama_lengkap, role, id_gudang FROM users ORDER BY role ASC, nama_lengkap ASC")->fetchAll(PDO::FETCH_ASSOC);
    ?>
    <div class="row g-3">
        <div class="col-12 col-md-4">
            <form class="card border-0 shadow-sm p-3" onsubmit="return submitForm(this, 'save_user')">
                <h6 class="fw-bold border-bottom pb-2 mb-3">Tambah Akun User Baru</h6>
                <div class="mb-2"><label class="form-label small fw-bold">Nama Lengkap</label><input type="text" name="nama_lengkap" class="form-control form-control-sm" required></div>
                <div class="mb-2"><label class="form-label small fw-bold">User Name (Login & Audit)</label><input type="text" name="username" class="form-control form-control-sm" required placeholder="Contoh: op_probolinggo"></div>
                <div class="mb-2"><label class="form-label small fw-bold">Password</label><input type="password" name="password" class="form-control form-control-sm" required></div>
                <div class="mb-2">
                    <label class="form-label small fw-bold">Role / Jabatan Sistem</label>
                    <select name="role" class="form-select form-select-sm" onchange="toggleGudangRole(this.value, 'add')" required>
                        <option value="operator">Operator Gudang / MC Regional</option>
                        <option value="rpm">RPM - Regional Project Manager</option>
                        <option value="pm">PM - Project Manager (PM BMI)</option>
                        <option value="kepala_gudang">Kepala Gudang</option>
                        <option value="admin">Super Admin / Pusat</option>
                        <option value="viewer">Viewer (Hanya Monitoring)</option>
                    </select>
                </div>
                <div id="box-gudang-single-add" class="mb-3"><label class="form-label small fw-bold">Gudang Utama</label><input type="text" id="input-gudang-single-add" name="id_gudang_single" class="form-control form-control-sm" value="PROBOLINGGO" required></div>
                <div id="box-gudang-multi-add" class="mb-3 d-none"><label class="form-label small fw-bold">Daftar Gudang (Pisahkan koma)</label><input type="text" name="id_gudang_multi" class="form-control form-control-sm" placeholder="Contoh: PUSAT, PROBOLINGGO"></div>
                <button type="submit" class="btn btn-primary btn-sm w-100 fw-bold">Simpan Akun User</button>
            </form>
        </div>
        <div class="col-12 col-md-8">
            <div class="card border-0 shadow-sm p-2 p-md-3 table-responsive">
                <h6 class="fw-bold border-bottom pb-2 mb-3">Daftar Akun Pengguna Sistem</h6>
                <table class="table table-sm table-hover align-middle m-0">
                    <thead class="table-light"><tr><th>Nama</th><th>User Name</th><th>Role</th><th>Gudang</th><th class="text-end">Aksi</th></tr></thead>
                    <tbody>
                        <?php foreach ($users as $u): ?>
                            <tr>
                                <td class="fw-bold"><?= e($u['nama_lengkap']) ?></td>
                                <td><span class="badge bg-light text-dark border">@<?= e($u['username']) ?></span></td>
                                <td><span class="badge bg-dark text-uppercase"><?= e($u['role']) ?></span></td>
                                <td><small><?= e($u['id_gudang']) ?></small></td>
                                <td class="text-end text-nowrap">
                                    <button type="button" class="btn btn-outline-primary btn-sm py-0 px-2"
                                            data-id="<?= $u['id'] ?>"
                                            data-nama="<?= e($u['nama_lengkap']) ?>"
                                            data-username="<?= e($u['username']) ?>"
                                            data-role="<?= e(strtolower($u['role'])) ?>"
                                            data-gudang="<?= e($u['id_gudang']) ?>"
                                            onclick="openEditUserModal(this)">
                                        <i class="bi bi-pencil"></i> Edit
                                    </button>
        <?php if ((int) $u['id'] !== $user_id): ?><button class="btn btn-outline-danger btn-sm py-0 px-2" onclick="deleteUser(<?= $u['id'] ?>)"><i class="bi bi-trash"></i></button><?php endif; ?>
                                </td>
                            </tr>
    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="modal fade" id="modalEditUser" tabindex="-1">
        <div class="modal-dialog">
            <form class="modal-content" onsubmit="return submitForm(this, 'update_user')">
                <input type="hidden" name="id" id="edit_user_id">
                <div class="modal-header bg-primary text-white">
                    <h6 class="modal-title fw-bold"><i class="bi bi-pencil-square me-1"></i>Edit Akun & User Name</h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-2"><label class="form-label small fw-bold">Nama Lengkap</label><input type="text" name="nama_lengkap" id="edit_user_nama" class="form-control form-control-sm" required></div>
                    <div class="mb-2"><label class="form-label small fw-bold">User Name</label><input type="text" name="username" id="edit_user_username" class="form-control form-control-sm" required></div>
                    <div class="mb-2"><label class="form-label small fw-bold">Password Baru <small class="text-muted fw-normal">(Kosongkan jika tetap)</small></label><input type="password" name="password" id="edit_user_password" class="form-control form-control-sm"></div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Role / Jabatan Sistem</label>
                        <select name="role" id="edit_user_role" class="form-select form-select-sm" onchange="toggleGudangRole(this.value, 'edit')" required>
                            <option value="operator">Operator Gudang / MC Regional</option>
                            <option value="rpm">RPM - Regional Project Manager</option>
                            <option value="pm">PM - Project Manager (PM BMI)</option>
                            <option value="kepala_gudang">Kepala Gudang</option>
                            <option value="admin">Super Admin / Kepala Gudang Pusat</option>
                            <option value="viewer">Viewer (Hanya Monitoring)</option>
                        </select>
                    </div>
                    <div id="box-gudang-single-edit" class="mb-2"><label class="form-label small fw-bold">Gudang Utama</label><input type="text" id="input-gudang-single-edit" name="id_gudang_single" class="form-control form-control-sm" required></div>
                    <div id="box-gudang-multi-edit" class="mb-2 d-none"><label class="form-label small fw-bold">Daftar Gudang (Pisahkan koma)</label><input type="text" id="input-gudang-multi-edit" name="id_gudang_multi" class="form-control form-control-sm"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary btn-sm fw-bold">Simpan Perubahan</button>
                </div>
            </form>
        </div>
    </div>
    <?php
    exit;
}

if ($action === 'save_user' && $is_admin) {
    $nama = trim($_POST['nama_lengkap'] ?? '');
    $user = trim($_POST['username'] ?? '');
    $pass = trim($_POST['password'] ?? '');
    $role = strtolower(trim($_POST['role'] ?? 'operator'));
    if ($nama === '' || $user === '' || $pass === '')
        done("Nama, username, dan password wajib diisi.");
    if (preg_match('/\s/', $user))
        done("Username tidak boleh mengandung spasi.");

    $stDup = $pdo->prepare("SELECT COUNT(*) FROM users WHERE LOWER(username) = LOWER(?)");
    $stDup->execute([$user]);
    if ((int) $stDup->fetchColumn() > 0)
        done("Username '@$user' sudah dipakai akun lain.");

    $isMulti = in_array($role, ['korlap', 'rpm', 'pm', 'admin', 'kepala_gudang']);
    $gdg = $isMulti ? strtoupper(trim($_POST['id_gudang_multi'] ?? 'PUSAT,PROBOLINGGO')) : strtoupper(trim($_POST['id_gudang_single'] ?? 'PROBOLINGGO'));
    $gdgFinal = $gdg ?: 'PROBOLINGGO';

    $pdo->prepare("INSERT INTO users (username, password, nama_lengkap, role, id_gudang) VALUES (?, ?, ?, ?, ?)")->execute([$user, password_hash($pass, PASSWORD_DEFAULT), $nama, $role, $gdgFinal]);
    logAudit($pdo, 'TAMBAH', 'Kelola User', "@$user", "Buat akun '$nama' (role: $role)", $gdgFinal);
    done();
}

if ($action === 'update_user' && $is_admin) {
    $id = (int) ($_POST['id'] ?? 0);
    $nama = trim($_POST['nama_lengkap'] ?? '');
    $user = trim($_POST['username'] ?? '');
    $pass = trim($_POST['password'] ?? '');
    $role = strtolower(trim($_POST['role'] ?? 'operator'));
    if ($nama === '' || $user === '')
        done("Nama dan username wajib diisi.");
    if (preg_match('/\s/', $user))
        done("Username tidak boleh mengandung spasi.");

    $stDup = $pdo->prepare("SELECT COUNT(*) FROM users WHERE LOWER(username) = LOWER(?) AND id != ?");
    $stDup->execute([$user, $id]);
    if ((int) $stDup->fetchColumn() > 0)
        done("Username '@$user' sudah dipakai akun lain.");

    $isMulti = in_array($role, ['korlap', 'rpm', 'pm', 'admin', 'kepala_gudang']);
    $gdgRaw = $_POST['id_gudang'] ?? ($isMulti ? ($_POST['id_gudang_multi'] ?? '') : ($_POST['id_gudang_single'] ?? ''));
    $gdg = strtoupper(trim($gdgRaw)) ?: 'PROBOLINGGO';

    if ($pass !== '') {
        $pdo->prepare("UPDATE users SET username=?, password=?, nama_lengkap=?, role=?, id_gudang=? WHERE id=?")->execute([$user, password_hash($pass, PASSWORD_DEFAULT), $nama, $role, $gdg, $id]);
    } else {
        $pdo->prepare("UPDATE users SET username=?, nama_lengkap=?, role=?, id_gudang=? WHERE id=?")->execute([$user, $nama, $role, $gdg, $id]);
    }

    if ($id === $user_id) {
        $_SESSION['username'] = $user_username = $user;
        $_SESSION['nama_lengkap'] = $user_nama = $nama;
    }
    logAudit($pdo, 'EDIT', 'Kelola User', "@$user", "Update akun '$nama' (role: $role)", $gdg);
    done("OK|kelola_user");
}

if ($action === 'delete_user' && $is_admin) {
    $id = (int) ($_GET['id'] ?? 0);
    if ($id !== $user_id) {
        $st = $pdo->prepare("SELECT username, nama_lengkap FROM users WHERE id = ?");
        $st->execute([$id]);
        $uDel = $st->fetch(PDO::FETCH_ASSOC);
        $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
        if ($uDel)
            logAudit($pdo, 'HAPUS', 'Kelola User', "@{$uDel['username']}", "Hapus akun '{$uDel['nama_lengkap']}'");
    }
    done();
}

// =========================================================================
// 11. BAST / PEMINJAMAN & TRANSFER (REGIONAL & VENDOR)
// =========================================================================
if ($action === 'bast') {
    try {
        $colsTrf = [
            'jam_trx' => "VARCHAR(20) NULL",
            'status_approval' => "VARCHAR(50) NOT NULL DEFAULT 'Pending MC Asal'",
            'ttd_pengirim_nama' => "VARCHAR(100) NULL",
            'ttd_pengirim_image' => "LONGTEXT NULL",
            'ttd_penerima_nama' => "VARCHAR(100) NULL",
            'ttd_penerima_image' => "LONGTEXT NULL",
        ];
        foreach ($colsTrf as $c => $def) {
            if (!hasColumn($pdo, 'transfer_gudang', $c)) {
                $pdo->exec("ALTER TABLE `transfer_gudang` ADD COLUMN $c $def");
            }
        }
    } catch (Exception $e) {
        
    }

    $preselect_gdg = strtoupper(trim($_GET['gudang'] ?? ''));
    if ($preselect_gdg === '' || !in_array($preselect_gdg, $gudang_akses)) {
        $preselect_gdg = in_array('PROBOLINGGO', $gudang_akses) ? 'PROBOLINGGO' : $gudang_akses[0];
    }

    $allGudangs = getDaftarGudang($pdo);
    $materials = $pdo->query("SELECT id, nama_barang, satuan, kategori FROM material ORDER BY nama_barang ASC")->fetchAll(PDO::FETCH_ASSOC);
    $stokMap = [];
    foreach ($pdo->query("SELECT UPPER(id_gudang) AS g, id_barang, stok FROM stok_gudang")->fetchAll(PDO::FETCH_ASSOC) as $rs) {
        $stokMap[(int) $rs['id_barang']][$rs['g']] = (int) $rs['stok'];
    }

    $histBast = array_slice(getHistoryBast($pdo, $gudang_akses), 0, 30);
    $kode_bast = 'BAST-REG-' . date('Ymd-His');
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h4 class="fw-bold m-0"><i class="bi bi-file-earmark-check text-warning me-2"></i>BAST Peminjaman & Transfer</h4>
            <small class="text-muted">Berita Acara Serah Terima antar Regional (Internal) maupun antar Vendor.</small>
        </div>
    </div>

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-header bg-white py-2">
            <h6 class="fw-bold m-0 text-primary"><i class="bi bi-plus-circle me-1"></i>Buat Dokumen BAST Baru</h6>
        </div>
        <form class="card-body" onsubmit="return submitForm(this, 'save_bast')">
            <div class="row g-2 g-md-3 mb-3">
                <div class="col-12 col-md-4">
                    <label class="form-label small fw-bold">Jenis Transaksi BAST</label>
                    <select name="jenis_bast" id="jenis_bast" class="form-select border-primary fw-bold" required onchange="toggleJenisBast()">
                        <option value="Peminjaman Regional">Peminjaman Regional</option>
                        <option value="Transfer Regional">Transfer Regional</option>
                        <option value="Peminjaman Vendor">Peminjaman Vendor</option>
                        <option value="Transfer Vendor">Transfer Vendor</option>
                    </select>
                </div>
                <div class="col-6 col-md-4">
                    <label class="form-label small fw-bold">No. Dokumen BAST</label>
                    <input type="text" name="kode_trx" id="kode_trx_bast" class="form-control bg-light fw-bold" value="<?= $kode_bast ?>" readonly>
                </div>
                <div class="col-3 col-md-2">
                    <label class="form-label small fw-bold">Tanggal</label>
                    <input type="date" name="tanggal" class="form-control" value="<?= date('Y-m-d') ?>" required>
                </div>
                <div class="col-3 col-md-2">
                    <label class="form-label small fw-bold">Jam</label>
                    <input type="time" name="jam_trx" class="form-control" value="<?= date('H:i') ?>" required>
                </div>
            </div>

            <div class="row g-3 mb-3">
                <div class="col-12 col-md-6">
                    <div class="p-3 border rounded bg-light h-100">
                        <h6 class="fw-bold text-dark border-bottom pb-2 mb-2"><i class="bi bi-box-arrow-up text-danger me-1"></i>Pihak Pertama (Gudang Asal)</h6>
                        <div class="mb-2">
                            <label class="form-label small fw-bold mb-1">Gudang Internal Asal</label>
                            <select name="gudang_asal" id="select_gudang_trx" class="form-select form-select-sm" required onchange="updateFormByGudang()">
    <?php foreach ($gudang_akses as $g): ?>
                                    <option value="<?= e($g) ?>" <?= $g === $preselect_gdg ? 'selected' : '' ?>><?= e($g) ?></option>
    <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-bold mb-1">Nama Vendor</label>
                            <input type="text" name="vendor_asal" class="form-control form-control-sm" value="PT. Buana Menara Indonesia" required>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-bold mb-1">Alamat Gudang Asal</label>
                            <textarea name="alamat_asal" class="form-control form-control-sm" rows="2" required placeholder="Masukkan alamat lengkap gudang asal..."></textarea>
                        </div>
                        <div class="row g-2">
                            <div class="col-7">
                                <label class="form-label small fw-bold mb-1">PIC (Nama Operator)</label>
                                <input type="text" name="pic_asal" class="form-control form-control-sm" value="<?= e($user_nama) ?>" required>
                            </div>
                            <div class="col-5">
                                <label class="form-label small fw-bold mb-1">No. HP PIC</label>
                                <input type="text" name="hp_asal" class="form-control form-control-sm" required placeholder="08xxxxxxxxxx">
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-12 col-md-6" id="pihak-kedua-regional">
                    <div class="p-3 border rounded bg-light h-100">
                        <h6 class="fw-bold text-dark border-bottom pb-2 mb-2"><i class="bi bi-box-arrow-in-down text-success me-1"></i>Pihak Kedua (Gudang Penerima Internal)</h6>
                        <div class="mb-2">
                            <label class="form-label small fw-bold mb-1">Gudang Internal Penerima</label>
                            <select name="gudang_tujuan" id="select_gudang_tujuan" class="form-select form-select-sm reg-field" required>
                                <option value="">-- Pilih Gudang Regional Tujuan --</option>
    <?php foreach ($allGudangs as $gt): ?>
                                    <option value="<?= e($gt) ?>"><?= e($gt) ?></option>
    <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-bold mb-1">Nama Vendor</label>
                            <input type="text" name="vendor_tujuan" class="form-control form-control-sm reg-field" value="PT. Buana Menara Indonesia" required>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-bold mb-1">Alamat Gudang Penerima</label>
                            <textarea name="alamat_tujuan" class="form-control form-control-sm reg-field" rows="2" required placeholder="Masukkan alamat lengkap gudang penerima..."></textarea>
                        </div>
                        <div class="row g-2">
                            <div class="col-7">
                                <label class="form-label small fw-bold mb-1">PIC (Nama Operator)</label>
                                <input type="text" name="pic_tujuan" class="form-control form-control-sm reg-field" required placeholder="Nama Operator Penerima">
                            </div>
                            <div class="col-5">
                                <label class="form-label small fw-bold mb-1">No. HP PIC</label>
                                <input type="text" name="hp_tujuan" class="form-control form-control-sm reg-field" required placeholder="08xxxxxxxxxx">
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-12 col-md-6 d-none" id="pihak-kedua-vendor">
                    <div class="p-3 border border-warning rounded bg-light h-100">
                        <h6 class="fw-bold text-dark border-bottom pb-2 mb-2"><i class="bi bi-building text-warning me-1"></i>Pihak Kedua (Vendor Penerima)</h6>
                        <div class="mb-2">
                            <label class="form-label small fw-bold mb-1">Nama Perusahaan Vendor Penerima</label>
                            <input type="text" name="nama_vendor_penerima" class="form-control form-control-sm vnd-field" placeholder="Contoh: PT. Mitra Telekomunikasi Nusantara">
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-bold mb-1">Regional / Kota Gudang Vendor</label>
                            <input type="text" name="regional_vendor_penerima" class="form-control form-control-sm vnd-field" placeholder="Contoh: Regional Surabaya / Malang">
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-bold mb-1">Alamat Gudang / Kantor Vendor</label>
                            <textarea name="alamat_vendor_penerima" class="form-control form-control-sm vnd-field" rows="2" placeholder="Masukkan alamat lengkap gudang/kantor vendor penerima..."></textarea>
                        </div>
                        <div class="row g-2">
                            <div class="col-7">
                                <label class="form-label small fw-bold mb-1">PIC Vendor Penerima</label>
                                <input type="text" name="pic_vendor_penerima" class="form-control form-control-sm vnd-field" placeholder="Nama PIC / Logistik Vendor">
                            </div>
                            <div class="col-5">
                                <label class="form-label small fw-bold mb-1">No. HP PIC Vendor</label>
                                <input type="text" name="hp_vendor_penerima" class="form-control form-control-sm vnd-field" placeholder="08xxxxxxxxxx">
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="mb-3">
                <label class="form-label small fw-bold">Keterangan / Site / No. Referensi / Keperluan</label>
                <input type="text" name="keterangan_tambahan" class="form-control form-control-sm" placeholder="Contoh: Peminjaman material untuk percepatan rollout Cluster X / No. PO">
            </div>

            <h6 class="fw-bold border-bottom pb-2 mt-3 mb-2">
                Rincian Material BAST <small id="label-gudang-material" class="text-primary fw-normal">(Stok Gudang <?= e($preselect_gdg) ?>)</small>
            </h6>
            <div id="dynamic-items" data-mode="keluar">
                <div class="row g-2 mb-2 item-row">
                    <div class="col-12 col-md-7">
                        <select name="id_barang[]" class="form-select select-material-gudang" required>
                            <option value="">-- Pilih Material --</option>
    <?php
    foreach ($materials as $mat):
        $mId = (int) $mat['id'];
        $mKat = trim((string) ($mat['kategori'] ?? 'Umum'));
        $sAwal = (int) ($stokMap[$mId][$preselect_gdg] ?? 0);
        ?>
                                <option value="<?= $mId ?>" data-nama="<?= e($mat['nama_barang']) ?>" data-satuan="<?= e($mat['satuan']) ?>" data-kategori="<?= e($mKat) ?>" data-stok-map="<?= e(json_encode((object) ($stokMap[$mId] ?? []))) ?>">
        <?= e($mat['nama_barang']) ?> (<?= e($mat['satuan']) ?>) — <?= e($mKat) ?> | Stok <?= e($preselect_gdg) ?>: <?= number_format($sAwal) ?>
                                </option>
    <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-8 col-md-3"><input type="number" name="jumlah[]" class="form-control" placeholder="Qty" min="1" required></div>
                    <div class="col-4 col-md-2"><button type="button" class="btn btn-danger w-100 disabled"><i class="bi bi-trash"></i></button></div>
                </div>
            </div>

            <script>
                function toggleJenisBast() {
                    var jenis = document.getElementById('jenis_bast').value;
                    var isRegional = jenis.indexOf('Regional') !== -1;
                    var boxReg = document.getElementById('pihak-kedua-regional');
                    var boxVnd = document.getElementById('pihak-kedua-vendor');
                    var kodeInp = document.getElementById('kode_trx_bast');
                    var helpTxt = document.getElementById('bast-help-text');

                    if (isRegional) {
                        boxReg.classList.remove('d-none');
                        boxVnd.classList.add('d-none');
                        boxReg.querySelectorAll('.reg-field').forEach(el => el.required = true);
                        boxVnd.querySelectorAll('.vnd-field').forEach(el => el.required = false);
                        kodeInp.value = kodeInp.value.replace('BAST-VND-', 'BAST-REG-');
                        if (helpTxt)
                            helpTxt.textContent = 'Memindahkan stok antar gudang internal & lanjut ke TTD pengirim/penerima.';
                    } else {
                        boxReg.classList.add('d-none');
                        boxVnd.classList.remove('d-none');
                        boxReg.querySelectorAll('.reg-field').forEach(el => el.required = false);
                        boxVnd.querySelectorAll('.vnd-field').forEach(el => el.required = true);
                        kodeInp.value = kodeInp.value.replace('BAST-REG-', 'BAST-VND-');
                        if (helpTxt)
                            helpTxt.textContent = 'Mengurangi stok gudang asal (keluar ke vendor) & lanjut ke pengesahan TTD.';
                    }
                }

                function updateFormByGudang() {
                    var gdgSel = document.getElementById('select_gudang_trx');
                    var tujSel = document.getElementById('select_gudang_tujuan');
                    var itemsBox = document.getElementById('dynamic-items');
                    if (!gdgSel || !itemsBox)
                        return;
                    var activeGdg = gdgSel.value.toUpperCase();

                    if (tujSel) {
                        Array.from(tujSel.options).forEach(function (opt) {
                            if (!opt.value)
                                return;
                            opt.disabled = (opt.value.toUpperCase() === activeGdg);
                            if (opt.disabled && tujSel.value.toUpperCase() === activeGdg)
                                tujSel.value = '';
                        });
                    }

                    var lbl = document.getElementById('label-gudang-material');
                    if (lbl)
                        lbl.textContent = '(Stok Gudang ' + activeGdg + ')';

                    itemsBox.querySelectorAll('select.select-material-gudang').forEach(function (sel) {
                        var reset = false;
                        Array.from(sel.options).forEach(function (opt) {
                            if (!opt.value)
                                return;
                            var sMap = {};
                            try {
                                sMap = JSON.parse(opt.getAttribute('data-stok-map') || '{}');
                            } catch (e) {
                            }
                            var stok = parseInt(sMap[activeGdg] || 0, 10), sat = opt.getAttribute('data-satuan') || '';
                            opt.textContent = (opt.getAttribute('data-nama') || '') + ' (' + sat + ') — ' + (opt.getAttribute('data-kategori') || 'Umum') + ' | ' +
                                    (stok <= 0 ? 'Stok ' + activeGdg + ': 0 (Kosong)' : 'Stok ' + activeGdg + ': ' + stok.toLocaleString('id-ID') + ' ' + sat);
                            opt.disabled = (stok <= 0);
                            if (opt.disabled && opt.value === sel.value)
                                reset = true;
                        });
                        if (reset)
                            sel.value = '';
                    });
                }
                updateFormByGudang();
            </script>

            <button type="button" class="btn btn-outline-primary btn-sm mt-1 mb-3" onclick="addRow()"><i class="bi bi-plus-circle me-1"></i> Tambah Baris</button>
            <div class="border-top pt-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <small class="text-muted"><i class="bi bi-info-circle me-1"></i><span id="bast-help-text">Memindahkan stok antar gudang internal & lanjut ke TTD pengirim/penerima.</span></small>
                <button type="submit" class="btn btn-warning btn-sm px-3 fw-bold"><i class="bi bi-file-earmark-check me-1"></i> Simpan BAST & Lanjut TTD</button>
            </div>
        </form>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white fw-bold small">Daftar Dokumen BAST (Regional & Vendor) Terbaru</div>
        <div class="card-body table-responsive p-2">
            <table class="table table-sm table-hover align-middle m-0">
                <thead class="table-light">
                    <tr><th>No. BAST</th><th>Rute / Tujuan</th><th>Tanggal</th><th>Detail Pihak & PIC</th><th>Status</th><th class="text-end">Aksi</th></tr>
                </thead>
                <tbody>
    <?php if (empty($histBast)): ?><tr><td colspan="6" class="text-center text-muted py-3">Belum ada dokumen BAST.</td></tr><?php endif; ?>
    <?php
    foreach ($histBast as $hb):
        $stTrf = trim((string) ($hb['status_app'] ?? 'Pending'));
        $badgeTrf = $stTrf === 'Approved' ? '<span class="badge bg-success">Approved</span>' : '<span class="badge bg-warning text-dark">' . e($stTrf) . '</span>';
        $isVndRow = ($hb['mode_detail'] === 'detail_keluar');
        ?>
                        <tr>
                            <td class="fw-bold text-nowrap"><?= e($hb['kode_trx']) ?></td>
                            <td class="text-nowrap">
                                <span class="badge bg-danger"><?= e($hb['asal']) ?></span>
                                <i class="bi bi-arrow-right mx-1"></i>
                                <span class="badge <?= $isVndRow ? 'bg-warning text-dark' : 'bg-success' ?>"><?= e($hb['tujuan']) ?></span>
                            </td>
                            <td class="text-nowrap"><?= e($hb['tanggal']) ?></td>
                            <td><small><?= e($hb['info']) ?></small></td>
                            <td><?= $badgeTrf ?></td>
                            <td class="text-end text-nowrap">
                                <button class="btn btn-primary btn-sm py-0 px-2" onclick="detailTrx('<?= e($hb['mode_detail']) ?>', '<?= e($hb['kode_trx']) ?>')"><i class="bi bi-pen"></i> TTD</button>
                                <div class="btn-group btn-group-sm">
                                    <a href="export_bast_regional.php?kode_trx=<?= urlencode($hb['kode_trx']) ?>&mode=word" target="_blank" class="btn btn-outline-primary py-0 px-2" title="Export Word"><i class="bi bi-file-earmark-word"></i></a>
                                    <a href="export_bast_regional.php?kode_trx=<?= urlencode($hb['kode_trx']) ?>&mode=pdf" target="_blank" class="btn btn-outline-danger py-0 px-2" title="Export PDF"><i class="bi bi-file-earmark-pdf"></i></a>
                                    <a href="export_bast_regional.php?kode_trx=<?= urlencode($hb['kode_trx']) ?>&mode=excel" target="_blank" class="btn btn-outline-success py-0 px-2" title="Export Excel"><i class="bi bi-file-earmark-excel"></i></a>
                                </div>
                            </td>
                        </tr>
    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
    exit;
}

if ($action === 'save_bast') {
    $jenis = trim($_POST['jenis_bast'] ?? 'Peminjaman Regional');
    $kode_trx = trim($_POST['kode_trx'] ?? '');
    $tanggal = trim($_POST['tanggal'] ?? date('Y-m-d'));
    $jam_trx = trim($_POST['jam_trx'] ?? date('H:i'));
    $barangArr = $_POST['id_barang'] ?? [];
    $qtyArr = $_POST['jumlah'] ?? [];
    $creator = $user_username ?: $user_nama;

    $gudang_asal = strtoupper(trim($_POST['gudang_asal'] ?? ''));
    checkGudangLocked($pdo, $gudang_asal, $is_admin);

    if (!in_array($gudang_asal, $gudang_akses))
        done("Akses ditolak untuk gudang asal $gudang_asal.");
    if (empty($barangArr))
        done("Minimal 1 material harus dipilih.");

    $vendor_asal = trim($_POST['vendor_asal'] ?? 'PT. Buana Menara Indonesia');
    $alamat_asal = trim($_POST['alamat_asal'] ?? '');
    $pic_asal = trim($_POST['pic_asal'] ?? $user_nama);
    $hp_asal = trim($_POST['hp_asal'] ?? '');
    $ket_tambahan = trim($_POST['keterangan_tambahan'] ?? '');

    $isRegional = (strpos($jenis, 'Regional') !== false);

    if ($isRegional) {
        $gudang_tujuan = strtoupper(trim($_POST['gudang_tujuan'] ?? ''));
        checkGudangLocked($pdo, $gudang_tujuan, $is_admin);

        if ($gudang_tujuan === '' || $gudang_asal === $gudang_tujuan)
            done("Gudang penerima internal wajib dipilih dan tidak boleh sama dengan gudang asal.");

        $vendor_tujuan = trim($_POST['vendor_tujuan'] ?? 'PT. Buana Menara Indonesia');
        $alamat_tujuan = trim($_POST['alamat_tujuan'] ?? '');
        $pic_tujuan = trim($_POST['pic_tujuan'] ?? '');
        $hp_tujuan = trim($_POST['hp_tujuan'] ?? '');

        $keterangan = "[$jenis] " . ($ket_tambahan !== '' ? "$ket_tambahan | " : "") .
                "ASAL ($gudang_asal - $vendor_asal): Alamat: $alamat_asal, PIC: $pic_asal ($hp_asal) | " .
                "PENERIMA ($gudang_tujuan - $vendor_tujuan): Alamat: $alamat_tujuan, PIC: $pic_tujuan ($hp_tujuan)";

        try {
            $pdo->beginTransaction();
            $jmlJenis = 0;
            foreach ($barangArr as $i => $id_b) {
                $id_b = (int) $id_b;
                $qty = (int) ($qtyArr[$i] ?? 0);
                if ($id_b <= 0 || $qty <= 0)
                    continue;

                $stCek = $pdo->prepare("SELECT stok FROM stok_gudang WHERE id_gudang = ? AND id_barang = ? FOR UPDATE");
                $stCek->execute([$gudang_asal, $id_b]);
                $stokNow = (int) $stCek->fetchColumn();
                if ($stokNow < $qty)
                    throw new Exception("Stok tidak mencukupi di Gudang $gudang_asal (Tersedia: $stokNow, Diminta: $qty).");

                $pdo->prepare("UPDATE stok_gudang SET stok = stok - ? WHERE id_gudang = ? AND id_barang = ?")->execute([$qty, $gudang_asal, $id_b]);
                $pdo->prepare("INSERT INTO stok_gudang (id_gudang, id_barang, stok) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE stok = stok + ?")->execute([$gudang_tujuan, $id_b, $qty, $qty]);

                $pdo->prepare("INSERT INTO transfer_gudang (kode_trx, gudang_asal, gudang_tujuan, id_barang, jumlah, tanggal, jam_trx, keterangan, status_approval, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Pending MC Asal', ?)")
                        ->execute([$kode_trx, $gudang_asal, $gudang_tujuan, $id_b, $qty, $tanggal, $jam_trx, $keterangan, $creator]);
                $jmlJenis++;
            }
            $pdo->commit();
            logAudit($pdo, 'TAMBAH', 'BAST Regional', $kode_trx, "Buat $jenis ($jmlJenis item) dari $gudang_asal ke $gudang_tujuan", "$gudang_asal -> $gudang_tujuan");
            done("OK|detail_transfer|" . $kode_trx);
        } catch (Exception $e) {
            if ($pdo->inTransaction())
                $pdo->rollBack();
            done("Gagal menyimpan BAST Regional: " . $e->getMessage());
        }
    } else {
        $nama_vnd_tuj = trim($_POST['nama_vendor_penerima'] ?? '');
        $reg_vnd_tuj = trim($_POST['regional_vendor_penerima'] ?? '');
        $alm_vnd_tuj = trim($_POST['alamat_vendor_penerima'] ?? '');
        $pic_vnd_tuj = trim($_POST['pic_vendor_penerima'] ?? '');
        $hp_vnd_tuj = trim($_POST['hp_vendor_penerima'] ?? '');

        if ($nama_vnd_tuj === '')
            done("Nama Perusahaan Vendor Penerima wajib diisi.");

        $catatan = "[$jenis] " . ($ket_tambahan !== '' ? "$ket_tambahan | " : "") .
                "ASAL ($gudang_asal - $vendor_asal): Alamat: $alamat_asal, PIC: $pic_asal ($hp_asal) | " .
                "PENERIMA VENDOR ($nama_vnd_tuj - $reg_vnd_tuj): Alamat: $alm_vnd_tuj, PIC: $pic_vnd_tuj ($hp_vnd_tuj)";

        try {
            $pdo->beginTransaction();

            $stPrf = $pdo->prepare("SELECT id FROM profil_pemakai WHERE id_gudang = ? AND nama = ? LIMIT 1");
            $stPrf->execute([$gudang_asal, $nama_vnd_tuj]);
            $id_profil_vnd = (int) $stPrf->fetchColumn();

            if ($id_profil_vnd <= 0) {
                $pdo->prepare("INSERT INTO profil_pemakai (id_gudang, nama, kategori, lokasi) VALUES (?, ?, 'Vendor Eksternal', ?)")
                        ->execute([$gudang_asal, $nama_vnd_tuj, $reg_vnd_tuj ?: '-']);
                $id_profil_vnd = (int) $pdo->lastInsertId();
            }

            $jmlJenis = 0;
            foreach ($barangArr as $i => $id_b) {
                $id_b = (int) $id_b;
                $qty = (int) ($qtyArr[$i] ?? 0);
                if ($id_b <= 0 || $qty <= 0)
                    continue;

                $stCek = $pdo->prepare("SELECT stok FROM stok_gudang WHERE id_gudang = ? AND id_barang = ? FOR UPDATE");
                $stCek->execute([$gudang_asal, $id_b]);
                $stokNow = (int) $stCek->fetchColumn();
                if ($stokNow < $qty)
                    throw new Exception("Stok tidak mencukupi di Gudang $gudang_asal (Tersedia: $stokNow, Diminta: $qty).");

                $pdo->prepare("UPDATE stok_gudang SET stok = stok - ? WHERE id_gudang = ? AND id_barang = ?")->execute([$qty, $gudang_asal, $id_b]);
                $pdo->prepare("INSERT INTO barang_keluar (kode_trx, id_gudang, id_profil, id_barang, jumlah, tanggal, jam_trx, catatan, status_approval, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Pending Operator', ?)")
                        ->execute([$kode_trx, $gudang_asal, $id_profil_vnd, $id_b, $qty, $tanggal, $jam_trx, $catatan, $creator]);
                $jmlJenis++;
            }
            $pdo->commit();
            logAudit($pdo, 'TAMBAH', 'BAST Vendor', $kode_trx, "Buat $jenis ($jmlJenis item) dari $gudang_asal ke Vendor $nama_vnd_tuj", $gudang_asal);
            done("OK|detail_keluar|" . $kode_trx);
        } catch (Exception $e) {
            if ($pdo->inTransaction())
                $pdo->rollBack();
            done("Gagal menyimpan BAST Vendor: " . $e->getMessage());
        }
    }
}

// Helper aman untuk mengambil gabungan riwayat BAST (Regional & Vendor) tanpa error GROUP BY
function getHistoryBast(PDO $pdo, array $gudang_akses, string $filter_jenis = 'ALL', string $keyword = ''): array {
    try {
        if (!hasColumn($pdo, 'transfer_gudang', 'jam_trx')) {
            $pdo->exec("ALTER TABLE `transfer_gudang` ADD COLUMN jam_trx VARCHAR(20) NULL");
        }
        if (!hasColumn($pdo, 'transfer_gudang', 'status_approval')) {
            $pdo->exec("ALTER TABLE `transfer_gudang` ADD COLUMN status_approval VARCHAR(50) NOT NULL DEFAULT 'Pending MC Asal'");
        }
    } catch (Exception $e) {
        
    }

    $gdgUpper = array_map('strtoupper', $gudang_akses);
    $gdg_ph = implode(',', array_fill(0, count($gdgUpper), '?'));
    $hasil = [];

    if ($filter_jenis === 'ALL' || $filter_jenis === 'REGIONAL') {
        $sqlReg = "
            SELECT 
                kode_trx,
                MAX(UPPER(gudang_asal)) AS asal,
                MAX(UPPER(gudang_tujuan)) AS tujuan,
                MAX(tanggal) AS tanggal,
                MAX(COALESCE(jam_trx, '')) AS jam_trx,
                MAX(COALESCE(keterangan, '')) AS info,
                MAX(COALESCE(status_approval, 'Pending MC Asal')) AS status_app,
                COUNT(*) AS jml_item,
                SUM(jumlah) AS total_qty,
                'detail_transfer' AS mode_detail
            FROM transfer_gudang
            WHERE (UPPER(gudang_asal) IN ($gdg_ph) OR UPPER(gudang_tujuan) IN ($gdg_ph))
              AND kode_trx LIKE 'BAST-%'
            GROUP BY kode_trx
        ";
        $stReg = $pdo->prepare($sqlReg);
        $stReg->execute(array_merge($gdgUpper, $gdgUpper));
        foreach ($stReg->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $hasil[] = $r;
        }
    }

    if ($filter_jenis === 'ALL' || $filter_jenis === 'VENDOR') {
        $sqlVnd = "
            SELECT 
                k.kode_trx,
                MAX(UPPER(k.id_gudang)) AS asal,
                MAX(COALESCE(p.nama, 'VENDOR EKSTERNAL')) AS tujuan,
                MAX(k.tanggal) AS tanggal,
                MAX(COALESCE(k.jam_trx, '')) AS jam_trx,
                MAX(COALESCE(k.catatan, '')) AS info,
                MAX(COALESCE(k.status_approval, 'Pending Operator')) AS status_app,
                COUNT(*) AS jml_item,
                SUM(k.jumlah) AS total_qty,
                'detail_keluar' AS mode_detail
            FROM barang_keluar k
            LEFT JOIN profil_pemakai p ON k.id_profil = p.id
            WHERE UPPER(k.id_gudang) IN ($gdg_ph)
              AND k.kode_trx LIKE 'BAST-%'
            GROUP BY k.kode_trx
        ";
        $stVnd = $pdo->prepare($sqlVnd);
        $stVnd->execute($gdgUpper);
        foreach ($stVnd->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $hasil[] = $v;
        }
    }

    if ($keyword !== '') {
        $kw = mb_strtolower($keyword);
        $hasil = array_filter($hasil, function ($row) use ($kw) {
            $haystack = mb_strtolower($row['kode_trx'] . ' ' . $row['asal'] . ' ' . $row['tujuan'] . ' ' . $row['info'] . ' ' . $row['tanggal']);
            return mb_strpos($haystack, $kw) !== false;
        });
    }

    usort($hasil, function ($a, $b) {
        return strcmp(($b['tanggal'] . ' ' . $b['kode_trx']), ($a['tanggal'] . ' ' . $a['kode_trx']));
    });

    return array_values($hasil);
}

// =========================================================================
// 12. DETAIL TRANSFER & BAST REGIONAL (ALUR TTD 4 TAHAP + VALIDASI ROLE RPM)
// =========================================================================
if ($action === 'detail_transfer') {
    try {
        $colsTrf = [
            'jam_trx' => "VARCHAR(20) NULL",
            'status_approval' => "VARCHAR(50) NOT NULL DEFAULT 'Pending MC Asal'",
            'ttd_pengirim_nama' => "VARCHAR(100) NULL",
            'ttd_pengirim_image' => "LONGTEXT NULL",
            'ttd_rpm_asal_nama' => "VARCHAR(100) NULL",
            'ttd_rpm_asal_image' => "LONGTEXT NULL",
            'ttd_penerima_nama' => "VARCHAR(100) NULL",
            'ttd_penerima_image' => "LONGTEXT NULL",
            'ttd_rpm_tujuan_nama' => "VARCHAR(100) NULL",
            'ttd_rpm_tujuan_image' => "LONGTEXT NULL",
            'ttd_tl_asal_nama' => "VARCHAR(100) NULL",
            'ttd_tl_asal_image' => "LONGTEXT NULL",
            'ttd_tl_tujuan_nama' => "VARCHAR(100) NULL",
            'ttd_tl_tujuan_image' => "LONGTEXT NULL",
        ];
        foreach ($colsTrf as $c => $def) {
            if (!hasColumn($pdo, 'transfer_gudang', $c)) {
                $pdo->exec("ALTER TABLE `transfer_gudang` ADD COLUMN $c $def");
            }
        }
    } catch (Exception $e) {
        
    }

    $kode_trx = trim($_GET['kode_trx'] ?? '');
    $stmt = $pdo->prepare("
        SELECT t.*, mat.nama_barang, mat.satuan 
        FROM transfer_gudang t 
        JOIN material mat ON t.id_barang = mat.id 
        WHERE t.kode_trx = ?
    ");
    $stmt->execute([$kode_trx]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($items)) {
        echo '<div class="alert alert-danger">Data Transfer / BAST tidak ditemukan.</div>';
        exit;
    }

    $head = $items[0];
    $ketRaw = (string) ($head['keterangan'] ?? '');
    $metaBast = null;
    if (preg_match('/^\[(.*?)\]\s*(?:(.*?)\s*\|\s*)?ASAL\s*\((.*?)\s*-\s*(.*?)\):\s*Alamat:\s*(.*?),\s*PIC:\s*(.*?)\s*\((.*?)\)\s*\|\s*PENERIMA\s*\((.*?)\s*-\s*(.*?)\):\s*Alamat:\s*(.*?),\s*PIC:\s*(.*?)\s*\((.*?)\)$/s', $ketRaw, $m)) {
        $metaBast = [
            'jenis' => $m[1], 'keperluan' => $m[2],
            'gdg_asal' => $m[3], 'vendor_asal' => $m[4], 'alamat_asal' => $m[5], 'pic_asal' => $m[6], 'hp_asal' => $m[7],
            'gdg_tujuan' => $m[8], 'vendor_tujuan' => $m[9], 'alamat_tujuan' => $m[10], 'pic_tujuan' => $m[11], 'hp_tujuan' => $m[12],
        ];
    }

    $stUserTtd = $pdo->prepare("SELECT role, ttd_default FROM users WHERE id = ?");
    $stUserTtd->execute([$user_id]);
    $uRow = $stUserTtd->fetch(PDO::FETCH_ASSOC) ?: [];
    $roleLogin = strtolower(trim((string) ($uRow['role'] ?? ($user_role ?? ''))));
    $saved_ttd = (string) ($uRow['ttd_default'] ?? '');
    $has_saved_ttd = strpos($saved_ttd, 'data:image/') === 0;

    $isRoleRpm = ($roleLogin === 'rpm' || $is_admin);
    $gdgAsalUp = strtoupper(trim($head['gudang_asal']));
    $gdgTujuanUp = strtoupper(trim($head['gudang_tujuan']));
    $aksesAsal = in_array($gdgAsalUp, $gudang_akses) || $is_admin;
    $aksesTujuan = in_array($gdgTujuanUp, $gudang_akses) || $is_admin;

    $getRpmByGudang = function (string $gdgTarget) use ($pdo): array {
        $listNama = [];
        try {
            $qRpm = $pdo->query("SELECT nama_lengkap, id_gudang FROM users WHERE LOWER(role) = 'rpm'");
            foreach ($qRpm->fetchAll(PDO::FETCH_ASSOC) as $ur) {
                $gArr = array_map('strtoupper', array_map('trim', explode(',', (string) ($ur['id_gudang'] ?? ''))));
                if (in_array('ALL', $gArr) || in_array($gdgTarget, $gArr)) {
                    $listNama[] = $ur['nama_lengkap'];
                }
            }
        } catch (Exception $e) {
            
        }
        return $listNama;
    };

    $has1 = strpos((string) ($head['ttd_pengirim_image'] ?? ''), 'data:image/') === 0;
    $has2 = strpos((string) ($head['ttd_rpm_asal_image'] ?? ''), 'data:image/') === 0;
    $has3 = strpos((string) ($head['ttd_penerima_image'] ?? ''), 'data:image/') === 0;
    $has4 = strpos((string) ($head['ttd_rpm_tujuan_image'] ?? ''), 'data:image/') === 0;

    $nextTahap = '';
    $judulTtd = '';
    $namaDef = $user_nama;
    $infoTunggu = '';

    if (!$has1) {
        if ($aksesAsal) {
            $nextTahap = 'mc_asal';
            $judulTtd = '1. Dibuat Oleh — MC Regional Asal (' . $gdgAsalUp . ')';
            $namaDef = $metaBast['pic_asal'] ?? $user_nama;
        } else {
            $infoTunggu = "Menunggu TTD Tahap 1 oleh Operator / MC Regional Asal ($gdgAsalUp).";
        }
    } elseif ($has1 && !$has2) {
        if ($isRoleRpm && $aksesAsal) {
            $nextTahap = 'rpm_asal';
            $judulTtd = '2. Diperiksa Oleh — RPM Gudang Asal (' . $gdgAsalUp . ')';
            $namaDef = $user_nama;
        } else {
            $rpmList = $getRpmByGudang($gdgAsalUp);
            $rpmText = !empty($rpmList) ? ' (' . implode(', ', $rpmList) . ')' : '';
            $infoTunggu = "Menunggu pengesahan Tahap 2 oleh user role <strong>RPM</strong> Gudang Asal <strong>$gdgAsalUp</strong>$rpmText.";
        }
    } elseif ($has1 && $has2 && !$has3) {
        if ($aksesTujuan) {
            $nextTahap = 'mc_tujuan';
            $judulTtd = '3. Diterima Oleh — MC Regional Tujuan (' . $gdgTujuanUp . ')';
            $namaDef = $metaBast['pic_tujuan'] ?? $user_nama;
        } else {
            $infoTunggu = "Menunggu TTD Tahap 3 oleh Operator / MC Regional Tujuan ($gdgTujuanUp).";
        }
    } elseif ($has1 && $has2 && $has3 && !$has4) {
        if ($isRoleRpm && $aksesTujuan) {
            $nextTahap = 'rpm_tujuan';
            $judulTtd = '4. Diperiksa Oleh — RPM Gudang Tujuan (' . $gdgTujuanUp . ')';
            $namaDef = $user_nama;
        } else {
            $rpmList = $getRpmByGudang($gdgTujuanUp);
            $rpmText = !empty($rpmList) ? ' (' . implode(', ', $rpmList) . ')' : '';
            $infoTunggu = "Menunggu pengesahan Tahap 4 oleh user role <strong>RPM</strong> Gudang Tujuan <strong>$gdgTujuanUp</strong>$rpmText.";
        }
    }

    $status_app = $has4 ? 'Approved' : ($has3 ? 'Pending RPM Tujuan' : ($has2 ? 'Pending MC Tujuan' : ($has1 ? 'Pending RPM Asal' : 'Pending MC Asal')));
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <button class="btn btn-outline-secondary btn-sm me-1" onclick="loadMenu('histori_bast')"><i class="bi bi-arrow-left"></i></button>
            <span class="h5 fw-bold align-middle m-0"><?= e($kode_trx) ?></span>
            <span class="badge <?= $status_app === 'Approved' ? 'bg-success' : 'bg-warning text-dark' ?> ms-1"><?= e($status_app) ?></span>
        </div>
        <div class="btn-group btn-group-sm">
            <a href="export_bast_regional.php?kode_trx=<?= urlencode($kode_trx) ?>&mode=word" target="_blank" class="btn btn-primary fw-bold">
                <i class="bi bi-file-earmark-word me-1"></i> Export Word (.doc)
            </a>
            <a href="export_bast_regional.php?kode_trx=<?= urlencode($kode_trx) ?>&mode=pdf" target="_blank" class="btn btn-danger fw-bold">
                <i class="bi bi-file-earmark-pdf me-1"></i> Export PDF / Cetak
            </a>
            <a href="export_bast_regional.php?kode_trx=<?= urlencode($kode_trx) ?>&mode=excel" target="_blank" class="btn btn-success fw-bold">
                <i class="bi bi-file-earmark-excel me-1"></i> Export Excel
            </a>
        </div>
    </div>

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body">
            <?php if ($metaBast): ?>
                <div class="row g-2 mb-3 small">
                    <div class="col-12 col-md-6">
                        <div class="border rounded p-2 bg-light h-100">
                            <div class="fw-bold text-danger border-bottom pb-1 mb-1">PIHAK PERTAMA (Region Asal: <?= e($metaBast['gdg_asal']) ?>)</div>
                            <div><strong>Nama:</strong> <?= e($metaBast['vendor_asal']) ?></div>
                            <div><strong>Alamat:</strong> <?= e($metaBast['alamat_asal']) ?></div>
                            <div><strong>PIC / No.HP:</strong> <?= e($metaBast['pic_asal']) ?> / <?= e($metaBast['hp_asal']) ?></div>
                        </div>
                    </div>
                    <div class="col-12 col-md-6">
                        <div class="border rounded p-2 bg-light h-100">
                            <div class="fw-bold text-success border-bottom pb-1 mb-1">PIHAK KEDUA (Region Tujuan: <?= e($metaBast['gdg_tujuan']) ?>)</div>
                            <div><strong>Nama:</strong> <?= e($metaBast['vendor_tujuan']) ?></div>
                            <div><strong>Alamat:</strong> <?= e($metaBast['alamat_tujuan']) ?></div>
                            <div><strong>PIC / No.HP:</strong> <?= e($metaBast['pic_tujuan']) ?> / <?= e($metaBast['hp_tujuan']) ?></div>
                        </div>
                    </div>
                </div>
    <?php endif; ?>

            <div class="table-responsive">
                <table class="table table-sm table-bordered m-0">
                    <thead class="table-light">
                        <tr>
                            <th width="6%" class="text-center">NO</th>
                            <th>MATERIAL DESCRIPTION</th>
                            <th width="16%" class="text-center">JUMLAH BARANG</th>
                            <th width="14%" class="text-center">SATUAN</th>
                            <th width="22%">REMARK</th>
                        </tr>
                    </thead>
                    <tbody>
    <?php
    $no = 1;
    foreach ($items as $it):
        ?>
                            <tr>
                                <td class="text-center"><?= $no++ ?></td>
                                <td class="fw-bold"><?= e($it['nama_barang']) ?></td>
                                <td class="text-center"><?= number_format((int) $it['jumlah']) ?></td>
                                <td class="text-center"><?= e($it['satuan']) ?></td>
                                <td><?= e($metaBast['keperluan'] ?? '') ?></td>
                            </tr>
    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <?php if ($infoTunggu !== ''): ?>
        <div class="alert alert-info py-2 small mb-3">
            <i class="bi bi-hourglass-split me-1"></i><?= $infoTunggu ?>
        </div>
                    <?php endif; ?>

    <?php if ($nextTahap !== ''): ?>
        <form class="card border-primary shadow-sm mb-3" enctype="multipart/form-data" onsubmit="return submitForm(this, 'save_ttd_transfer')">
            <input type="hidden" name="kode_trx" value="<?= e($kode_trx) ?>">
            <input type="hidden" name="tahap" value="<?= $nextTahap ?>">
            <div class="card-header bg-primary text-white fw-bold"><i class="bi bi-pen-fill me-1"></i><?= e($judulTtd) ?></div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-12 col-md-6">
                        <label class="form-label small fw-bold">Nama Penandatangan</label>
                        <input type="text" name="ttd_nama" class="form-control form-control-sm mb-2" value="<?= e($namaDef) ?>" required>
                    </div>
                    <div class="col-12 col-md-6">
                        <label class="form-label small fw-bold">Tanda Tangan Digital</label>
                        <div class="ttd-preview-box mb-2" id="ttd-preview-container">
        <?= $has_saved_ttd ? '<img src="' . e($saved_ttd) . '">' : '<span class="text-muted small">Belum ada gambar TTD tersimpan</span>' ?>
                        </div>
        <?php if ($has_saved_ttd): ?><button type="button" class="btn btn-outline-secondary btn-sm w-100 mb-1" onclick="toggleGantiTTD()">Ganti Gambar TTD</button><?php endif; ?>
                        <div id="box-upload-ttd" class="<?= $has_saved_ttd ? 'd-none' : '' ?>"><input type="file" name="ttd_file" class="form-control form-control-sm" accept="image/*" onchange="previewUploadTTD(this)"></div>
                    </div>
                </div>
                <div class="mt-3 text-end">
                    <button type="submit" class="btn btn-primary btn-sm fw-bold px-3"><i class="bi bi-check-circle me-1"></i> Simpan Pengesahan</button>
                </div>
            </div>
        </form>
    <?php endif; ?>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-light fw-bold small">Lembar Pengesahan Berjenjang (Urutan 1 → 2 → 3 → 4)</div>
        <div class="card-body">
            <div class="row g-2 text-center small">
                <div class="col-6 col-md-3">
                    <div class="border rounded p-2 h-100">
                        <div class="badge bg-secondary mb-1">Tahap 1 — Dibuat Oleh</div>
                        <div class="fw-bold">MC Regional Asal</div>
                        <div class="my-2" style="min-height:55px;">
    <?= $has1 ? '<img src="' . e($head['ttd_pengirim_image']) . '" style="max-height:55px;">' : '<span class="text-muted">Menunggu</span>' ?>
                        </div>
                        <div class="fw-bold border-top pt-1"><?= e($head['ttd_pengirim_nama'] ?: '..................') ?></div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="border rounded p-2 h-100">
                        <div class="badge bg-secondary mb-1">Tahap 2 — Diperiksa Oleh</div>
                        <div class="fw-bold">RPM Gudang Asal</div>
                        <div class="my-2" style="min-height:55px;">
    <?= $has2 ? '<img src="' . e($head['ttd_rpm_asal_image']) . '" style="max-height:55px;">' : '<span class="text-muted">Menunggu RPM</span>' ?>
                        </div>
                        <div class="fw-bold border-top pt-1"><?= e($head['ttd_rpm_asal_nama'] ?: '..................') ?></div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="border rounded p-2 h-100">
                        <div class="badge bg-secondary mb-1">Tahap 3 — Diterima Oleh</div>
                        <div class="fw-bold">MC Regional Tujuan</div>
                        <div class="my-2" style="min-height:55px;">
    <?= $has3 ? '<img src="' . e($head['ttd_penerima_image']) . '" style="max-height:55px;">' : '<span class="text-muted">Menunggu</span>' ?>
                        </div>
                        <div class="fw-bold border-top pt-1"><?= e($head['ttd_penerima_nama'] ?: '..................') ?></div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="border rounded p-2 h-100">
                        <div class="badge bg-secondary mb-1">Tahap 4 — Diperiksa Oleh</div>
                        <div class="fw-bold">RPM Gudang Tujuan</div>
                        <div class="my-2" style="min-height:55px;">
    <?= $has4 ? '<img src="' . e($head['ttd_rpm_tujuan_image']) . '" style="max-height:55px;">' : '<span class="text-muted">Menunggu RPM</span>' ?>
                        </div>
                        <div class="fw-bold border-top pt-1"><?= e($head['ttd_rpm_tujuan_nama'] ?: '..................') ?></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php
    exit;
}

if ($action === 'save_ttd_transfer') {
    $kode_trx = trim($_POST['kode_trx'] ?? '');
    $tahap = trim($_POST['tahap'] ?? '');
    $nama = trim($_POST['ttd_nama'] ?? $user_nama);

    try {
        $stTrf = $pdo->prepare("SELECT gudang_asal, gudang_tujuan FROM transfer_gudang WHERE kode_trx = ? LIMIT 1");
        $stTrf->execute([$kode_trx]);
        $trfRow = $stTrf->fetch(PDO::FETCH_ASSOC);
        if (!$trfRow) {
            throw new Exception("Transaksi tidak ditemukan.");
        }

        $stU = $pdo->prepare("SELECT role, ttd_default FROM users WHERE id = ?");
        $stU->execute([$user_id]);
        $uRow = $stU->fetch(PDO::FETCH_ASSOC) ?: [];
        $roleLogin = strtolower(trim((string) ($uRow['role'] ?? ($user_role ?? ''))));
        $ttd_img = (string) ($uRow['ttd_default'] ?? '');

        $isRoleRpm = ($roleLogin === 'rpm' || $is_admin);
        $gdgAsalUp = strtoupper(trim($trfRow['gudang_asal']));
        $gdgTujuanUp = strtoupper(trim($trfRow['gudang_tujuan']));
        $aksesAsal = in_array($gdgAsalUp, $gudang_akses) || $is_admin;
        $aksesTujuan = in_array($gdgTujuanUp, $gudang_akses) || $is_admin;

        if ($tahap === 'mc_asal' && !$aksesAsal) {
            throw new Exception("Anda tidak memiliki akses ke Gudang Asal ($gdgAsalUp).");
        }
        if ($tahap === 'rpm_asal' && (!$isRoleRpm || !$aksesAsal)) {
            throw new Exception("Pengesahan Tahap 2 hanya dapat dilakukan oleh user dengan role RPM pada Gudang Asal ($gdgAsalUp).");
        }
        if ($tahap === 'mc_tujuan' && !$aksesTujuan) {
            throw new Exception("Anda tidak memiliki akses ke Gudang Tujuan ($gdgTujuanUp).");
        }
        if ($tahap === 'rpm_tujuan' && (!$isRoleRpm || !$aksesTujuan)) {
            throw new Exception("Pengesahan Tahap 4 hanya dapat dilakukan oleh user dengan role RPM pada Gudang Tujuan ($gdgTujuanUp).");
        }

        if (($up = processUploadedImage('ttd_file')) !== null) {
            $ttd_img = $up;
            $pdo->prepare("UPDATE users SET ttd_default = ? WHERE id = ?")->execute([$ttd_img, $user_id]);
        }
        if (strpos($ttd_img, 'data:image/') !== 0) {
            throw new Exception("Gambar tanda tangan wajib diunggah.");
        }

        $map = [
            'mc_asal' => ['ttd_pengirim_nama', 'ttd_pengirim_image', 'Pending RPM Asal', 'Tahap 1: MC Regional Asal'],
            'rpm_asal' => ['ttd_rpm_asal_nama', 'ttd_rpm_asal_image', 'Pending MC Tujuan', 'Tahap 2: RPM Gudang Asal'],
            'mc_tujuan' => ['ttd_penerima_nama', 'ttd_penerima_image', 'Pending RPM Tujuan', 'Tahap 3: MC Regional Tujuan'],
            'rpm_tujuan' => ['ttd_rpm_tujuan_nama', 'ttd_rpm_tujuan_image', 'Approved', 'Tahap 4: RPM Gudang Tujuan'],
        ];

        if (!isset($map[$tahap])) {
            throw new Exception("Tahap pengesahan tidak valid.");
        }

        [$colNama, $colImg, $nextStatus, $labelAudit] = $map[$tahap];
        $pdo->prepare("UPDATE transfer_gudang SET $colNama = ?, $colImg = ?, status_approval = ? WHERE kode_trx = ?")
                ->execute([$nama, $ttd_img, $nextStatus, $kode_trx]);
        logAudit($pdo, 'TTD', 'BAST Regional', $kode_trx, "$labelAudit oleh $nama ($nextStatus)");

        done("OK|detail_transfer|" . $kode_trx);
    } catch (Exception $e) {
        done("Gagal menyimpan TTD: " . $e->getMessage());
    }
}

// =========================================================================
// 13. HALAMAN KHUSUS RIWAYAT / HISTORY BAST (REGIONAL & VENDOR)
// =========================================================================
if ($action === 'histori_bast') {
    $filter_jenis = strtoupper(trim($_GET['jenis'] ?? 'ALL'));
    $keyword = trim($_GET['q'] ?? '');
    $listBast = getHistoryBast($pdo, $gudang_akses, $filter_jenis, $keyword);
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h4 class="fw-bold m-0"><i class="bi bi-file-earmark-ruled text-warning me-2"></i>Riwayat Dokumen BAST</h4>
            <small class="text-muted">Arsip lengkap BAST Peminjaman & Transfer (Regional & Vendor).</small>
        </div>
        <button class="btn btn-warning btn-sm fw-bold" onclick="loadMenu('bast')">
            <i class="bi bi-plus-circle me-1"></i> Buat BAST Baru
        </button>
    </div>

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body py-2">
            <form class="row g-2 align-items-center" onsubmit="event.preventDefault(); loadMenu('histori_bast&jenis=' + encodeURIComponent(this.jenis.value) + '&q=' + encodeURIComponent(this.q.value));">
                <div class="col-12 col-md-3">
                    <select name="jenis" class="form-select form-select-sm">
                        <option value="ALL" <?= $filter_jenis === 'ALL' ? 'selected' : '' ?>>Semua Jenis BAST</option>
                        <option value="REGIONAL" <?= $filter_jenis === 'REGIONAL' ? 'selected' : '' ?>>BAST Regional (Internal)</option>
                        <option value="VENDOR" <?= $filter_jenis === 'VENDOR' ? 'selected' : '' ?>>BAST Vendor (Eksternal)</option>
                    </select>
                </div>
                <div class="col-8 col-md-7">
                    <input type="text" name="q" class="form-control form-control-sm" value="<?= e($keyword) ?>" placeholder="Cari No. BAST, nama vendor, gudang, PIC, atau tanggal...">
                </div>
                <div class="col-4 col-md-2 d-grid">
                    <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-search me-1"></i> Filter</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white fw-bold small d-flex justify-content-between">
            <span>Ditemukan <?= count($listBast) ?> Dokumen BAST</span>
        </div>
        <div class="card-body table-responsive p-2">
            <table class="table table-sm table-hover align-middle m-0">
                <thead class="table-light">
                    <tr>
                        <th>No. Dokumen BAST</th>
                        <th>Kategori</th>
                        <th>Asal <i class="bi bi-arrow-right"></i> Tujuan</th>
                        <th>Tanggal</th>
                        <th>Item</th>
                        <th>Status</th>
                        <th class="text-end">Aksi</th>
                    </tr>
                </thead>
                <tbody>
    <?php if (empty($listBast)): ?>
                        <tr><td colspan="7" class="text-center text-muted py-4">Belum ada riwayat dokumen BAST yang sesuai filter.</td></tr>
    <?php endif; ?>
    <?php
    foreach ($listBast as $hb):
        $isVnd = ($hb['mode_detail'] === 'detail_keluar');
        $stApp = trim((string) ($hb['status_app'] ?? 'Pending'));
        $badgeSt = ($stApp === 'Approved') ? '<span class="badge bg-success">Approved</span>' : '<span class="badge bg-warning text-dark">' . e($stApp) . '</span>';
        ?>
                        <tr>
                            <td class="fw-bold text-nowrap"><?= e($hb['kode_trx']) ?></td>
                            <td class="text-nowrap">
        <?=
        $isVnd ? '<span class="badge bg-warning text-dark">Vendor</span>' : '<span class="badge bg-info text-dark">Regional</span>'
        ?>
                            </td>
                            <td class="text-nowrap">
                                <span class="badge bg-danger"><?= e($hb['asal']) ?></span>
                                <i class="bi bi-arrow-right mx-1"></i>
                                <span class="badge <?= $isVnd ? 'bg-secondary' : 'bg-success' ?>"><?= e($hb['tujuan']) ?></span>
                            </td>
                            <td class="text-nowrap"><?= e($hb['tanggal']) ?> <small class="text-muted"><?= e($hb['jam_trx']) ?></small></td>
                            <td class="text-nowrap"><?= (int) $hb['jml_item'] ?> jenis (<?= number_format((int) $hb['total_qty']) ?>)</td>
                            <td><?= $badgeSt ?></td>
                            <td class="text-end text-nowrap">
                                <button class="btn btn-primary btn-sm py-0 px-2" onclick="detailTrx('<?= e($hb['mode_detail']) ?>', '<?= e($hb['kode_trx']) ?>')">
                                    <i class="bi bi-eye me-1"></i> Detail & TTD
                                </button>
                                <div class="btn-group btn-group-sm">
                                    <a href="export_bast_regional.php?kode_trx=<?= urlencode($hb['kode_trx']) ?>&mode=word" target="_blank" class="btn btn-outline-primary py-0 px-2" title="Export Word"><i class="bi bi-file-earmark-word"></i></a>
                                    <a href="export_bast_regional.php?kode_trx=<?= urlencode($hb['kode_trx']) ?>&mode=pdf" target="_blank" class="btn btn-outline-danger py-0 px-2" title="Export PDF"><i class="bi bi-file-earmark-pdf"></i></a>
                                    <a href="export_bast_regional.php?kode_trx=<?= urlencode($hb['kode_trx']) ?>&mode=excel" target="_blank" class="btn btn-outline-success py-0 px-2" title="Export Excel"><i class="bi bi-file-earmark-excel"></i></a>
                                </div>
                            </td>
                        </tr>
    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
    exit;
}

// =========================================================================
// 14. MENU RETURN TERPADU (1. MANDOR/CLUSTER | 2. ANTAR GUDANG | 3. KE VENDOR)
//     & MASTER DATA TERPISAH (VENDOR/MANDOR, CLUSTER, GUDANG)
// =========================================================================
if (empty($_SESSION['schema_v3'])) {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `master_vendor` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `id_gudang` VARCHAR(50) NOT NULL DEFAULT 'PROBOLINGGO',
            `nama_vendor` VARCHAR(150) NOT NULL,
            `tipe` VARCHAR(50) NOT NULL DEFAULT 'Subcont',
            `no_hp` VARCHAR(30) NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS `master_cluster` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `id_gudang` VARCHAR(50) NOT NULL DEFAULT 'PROBOLINGGO',
            `nama_cluster` VARCHAR(150) NOT NULL,
            `jenis_pekerjaan` VARCHAR(100) NOT NULL DEFAULT 'Cluster',
            `status` VARCHAR(30) NOT NULL DEFAULT 'Aktif',
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $retCols = [
            'jenis_return' => "VARCHAR(30) NOT NULL DEFAULT 'mandor_cluster'",
            'gudang_tujuan' => "VARCHAR(50) NULL",
            'id_cluster' => "INT NOT NULL DEFAULT 0",
            'nama_cluster' => "VARCHAR(150) NULL",
            'status_approval' => "VARCHAR(50) NOT NULL DEFAULT 'Selesai'",
            'created_by' => "VARCHAR(100) NULL",
            'ttd_operator_nama' => "VARCHAR(100) NULL",
            'ttd_operator_image' => "LONGTEXT NULL",
            'ttd_pihak2_nama' => "VARCHAR(100) NULL",
            'ttd_pihak2_image' => "LONGTEXT NULL"
        ];
        foreach ($retCols as $col => $def) {
            if (!hasColumn($pdo, 'barang_return', $col)) {
                $pdo->exec("ALTER TABLE `barang_return` ADD COLUMN $col $def");
            }
        }

        if ((int) $pdo->query("SELECT COUNT(*) FROM master_vendor")->fetchColumn() === 0) {
            $pdo->exec("INSERT INTO master_vendor (id, id_gudang, nama_vendor, tipe)
                        SELECT id, COALESCE(NULLIF(id_gudang,''), 'PROBOLINGGO'), nama, COALESCE(NULLIF(kategori,''), 'Subcont')
                        FROM profil_pemakai");
        }
        if ((int) $pdo->query("SELECT COUNT(*) FROM master_cluster")->fetchColumn() === 0) {
            $pdo->exec("INSERT INTO master_cluster (id_gudang, nama_cluster, jenis_pekerjaan)
                        SELECT DISTINCT COALESCE(NULLIF(id_gudang,''), 'PROBOLINGGO'), TRIM(lokasi), 'Cluster'
                        FROM profil_pemakai WHERE lokasi IS NOT NULL AND TRIM(lokasi) != '' AND TRIM(lokasi) != '-'");
        }
    } catch (Exception $e) {
        
    }
    $_SESSION['schema_v3'] = 1;
}

if (in_array($action, ['menu_return', 'return_mandor', 'histori_return'])) {
    $selected_gudang = strtoupper(trim($_GET['gudang'] ?? ''));
    if ($selected_gudang === '' || !in_array($selected_gudang, $gudang_akses)) {
        $selected_gudang = in_array('PROBOLINGGO', $gudang_akses) ? 'PROBOLINGGO' : $gudang_akses[0];
    }

    $stV = $pdo->prepare("SELECT id, nama_vendor, tipe FROM master_vendor WHERE id_gudang = ? ORDER BY nama_vendor ASC");
    $stV->execute([$selected_gudang]);
    $allVendorGdg = $stV->fetchAll(PDO::FETCH_ASSOC);

    $listMandor = array_filter($allVendorGdg, fn($v) => stripos($v['tipe'], 'Supplier') === false);
    $listSupplier = array_filter($allVendorGdg, fn($v) => stripos($v['tipe'], 'Supplier') !== false);
    if (empty($listSupplier)) {
        $listSupplier = $allVendorGdg;
    }

    $stC = $pdo->prepare("SELECT id, nama_cluster, jenis_pekerjaan FROM master_cluster WHERE id_gudang = ? ORDER BY nama_cluster ASC");
    $stC->execute([$selected_gudang]);
    $listCluster = $stC->fetchAll(PDO::FETCH_ASSOC);

    $stMat = $pdo->prepare("SELECT m.id, m.nama_barang, m.satuan, COALESCE(sg.stok, 0) AS stok
                            FROM material m
                            LEFT JOIN stok_gudang sg ON m.id = sg.id_barang AND sg.id_gudang = ?
                            ORDER BY m.nama_barang ASC");
    $stMat->execute([$selected_gudang]);
    $materials = $stMat->fetchAll(PDO::FETCH_ASSOC);

    $stSisa = $pdo->prepare("
        SELECT t.id_profil, mat.nama_barang, mat.satuan, (SUM(t.ambil) - SUM(t.retur)) AS sisa_bawa
        FROM (
            SELECT id_profil, id_barang, SUM(jumlah) AS ambil, 0 AS retur FROM barang_keluar WHERE id_gudang = ? GROUP BY id_profil, id_barang
            UNION ALL
            SELECT id_profil, id_barang, 0 AS ambil, SUM(jumlah) AS retur FROM barang_return WHERE id_gudang = ? AND jenis_return = 'mandor_cluster' GROUP BY id_profil, id_barang
        ) t
        JOIN material mat ON mat.id = t.id_barang
        GROUP BY t.id_profil, mat.id, mat.nama_barang, mat.satuan
        HAVING sisa_bawa > 0
        ORDER BY mat.nama_barang ASC
    ");
    $stSisa->execute([$selected_gudang, $selected_gudang]);
    $sisaPerMandor = [];
    foreach ($stSisa->fetchAll(PDO::FETCH_ASSOC) as $rs) {
        $sisaPerMandor[(int) $rs['id_profil']][] = $rs;
    }

    $stHist = $pdo->prepare("
        SELECT r.kode_trx, r.jenis_return, r.id_gudang, r.gudang_tujuan, r.tanggal, r.alasan, r.nama_cluster, r.status_approval,
               COALESCE(v.nama_vendor, p.nama, '-') AS nama_pihak,
               COUNT(*) AS jml_item
        FROM barang_return r
        LEFT JOIN master_vendor v ON r.id_profil = v.id
        LEFT JOIN profil_pemakai p ON r.id_profil = p.id
        WHERE r.id_gudang = ? OR r.gudang_tujuan = ?
        GROUP BY r.kode_trx, r.jenis_return, r.id_gudang, r.gudang_tujuan, r.tanggal, r.alasan, r.nama_cluster, r.status_approval, nama_pihak
        ORDER BY r.tanggal DESC, r.kode_trx DESC LIMIT 100
    ");
    $stHist->execute([$selected_gudang, $selected_gudang]);
    $histRetur = $stHist->fetchAll(PDO::FETCH_ASSOC);
    $allGudangs = getDaftarGudang($pdo);
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h4 class="fw-bold m-0"><i class="bi bi-arrow-return-left text-success me-1"></i>Menu Return Material Terpadu</h4>
            <small class="text-muted">Gudang Aktif: <strong><?= e($selected_gudang) ?></strong> — Kelola retur dari Mandor/Cluster, Antar Gudang, dan ke Vendor.</small>
        </div>
    <?php if (count($gudang_akses) > 1): ?>
            <div class="d-flex flex-wrap gap-1">
        <?php foreach ($gudang_akses as $gd): ?>
                    <button type="button" class="btn btn-sm <?= $gd === $selected_gudang ? 'btn-success fw-bold shadow-sm' : 'btn-outline-success bg-white' ?>"
                            onclick="loadMenu('menu_return', null, 'gudang=<?= urlencode($gd) ?>')"><?= e($gd) ?></button>
        <?php endforeach; ?>
            </div>
    <?php endif; ?>
    </div>

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-header bg-success text-white fw-bold d-flex justify-content-between align-items-center">
            <span><i class="bi bi-box-arrow-in-left me-1"></i>Form Transaksi Return (Gudang <?= e($selected_gudang) ?>)</span>
            <span class="badge bg-light text-success" id="badge-dampak-stok">+ Menambah Stok <?= e($selected_gudang) ?></span>
        </div>
        <form class="card-body" onsubmit="return submitForm(this, 'save_return_terpadu')">
            <input type="hidden" name="id_gudang" value="<?= e($selected_gudang) ?>">

            <div class="row g-2 g-md-3 mb-3">
                <div class="col-12 col-md-4">
                    <label class="form-label small fw-bold text-success">1. Pilih Jalur / Kategori Return</label>
                    <select name="jenis_return" id="pilih_jenis_return" class="form-select form-select-sm fw-bold border-success" onchange="switchJalurReturn()">
                        <option value="mandor_cluster">1. Return Mandor / Site (Cluster)</option>
                        <option value="antar_gudang">2. Return Antar Gudang (Internal)</option>
                        <option value="ke_vendor">3. Return ke Vendor / Supplier</option>
                    </select>
                </div>
                <div class="col-6 col-md-3">
                    <label class="form-label small fw-bold">2. Tanggal Return</label>
                    <input type="date" name="tanggal" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" required>
                </div>
                <div class="col-6 col-md-5">
                    <label class="form-label small fw-bold">3. Alasan / Keterangan Return</label>
                    <input type="text" name="alasan" id="input_alasan_return" class="form-control form-control-sm" placeholder="Contoh: Sisa penarikan kabel site" required>
                </div>
            </div>

            <div id="panel-mandor-cluster" class="row g-2 g-md-3 mb-3 p-2 rounded bg-light border">
                <div class="col-12 col-md-6">
                    <label class="form-label small fw-bold">Mandor / Subcont Pengembali</label>
                    <select name="id_mandor" id="ret_id_mandor" class="form-select form-select-sm" onchange="renderSisaBawaMandor()">
                        <option value="">-- Pilih Mandor / Subcont --</option>
    <?php foreach ($listMandor as $m): ?>
                            <option value="<?= $m['id'] ?>"><?= e($m['nama_vendor']) ?> (<?= e($m['tipe']) ?>)</option>
    <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label small fw-bold">Asal Cluster / Site</label>
                    <select name="id_cluster" id="ret_id_cluster" class="form-select form-select-sm">
                        <option value="">-- Pilih Cluster / Site Asal --</option>
                        <?php foreach ($listCluster as $c): ?>
                            <option value="<?= $c['id'] ?>"><?= e($c['nama_cluster']) ?> (<?= e($c['jenis_pekerjaan']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12">
                    <div id="box-info-sisa-mandor" class="alert alert-warning border-warning small py-2 px-3 m-0 d-none"></div>
                </div>
            </div>

            <div id="panel-antar-gudang" class="row g-2 g-md-3 mb-3 p-2 rounded bg-light border d-none">
                <div class="col-12 col-md-6">
                    <label class="form-label small fw-bold">Gudang Pengirim (Asal)</label>
                    <input type="text" class="form-control form-control-sm bg-white fw-bold" value="<?= e($selected_gudang) ?>" readonly>
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label small fw-bold">Gudang Tujuan Penerima</label>
                    <select name="gudang_tujuan" id="ret_gudang_tujuan" class="form-select form-select-sm">
                        <option value="">-- Pilih Gudang Tujuan --</option>
    <?php foreach ($allGudangs as $gt): if ($gt === $selected_gudang) continue; ?>
                            <option value="<?= e($gt) ?>"><?= e($gt) ?></option>
    <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div id="panel-ke-vendor" class="row g-2 g-md-3 mb-3 p-2 rounded bg-light border d-none">
                <div class="col-12 col-md-6">
                    <label class="form-label small fw-bold">Vendor / Supplier Tujuan</label>
                    <select name="id_supplier" id="ret_id_supplier" class="form-select form-select-sm">
                        <option value="">-- Pilih Vendor / Supplier --</option>
                            <?php foreach ($listSupplier as $s): ?>
                            <option value="<?= $s['id'] ?>"><?= e($s['nama_vendor']) ?> (<?= e($s['tipe']) ?>)</option>
    <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label small fw-bold">No. Surat Jalan / Referensi PO</label>
                    <input type="text" name="no_sj_vendor" class="form-control form-control-sm" placeholder="Opsional: No. SJ / RMA">
                </div>
            </div>

            <h6 class="fw-bold border-bottom pb-1 mb-2 small text-uppercase text-muted">Daftar Rincian Material Return</h6>
            <div id="dynamic-items">
                <div class="row g-2 mb-2 item-row">
                    <div class="col-12 col-md-7">
                        <select name="id_barang[]" class="form-select form-select-sm" required>
                            <option value="">-- Pilih Material --</option>
    <?php foreach ($materials as $mat): ?>
                                <option value="<?= $mat['id'] ?>"><?= e($mat['nama_barang']) ?> (<?= e($mat['satuan']) ?>) — Stok <?= e($selected_gudang) ?>: <?= number_format((int) $mat['stok']) ?></option>
    <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-8 col-md-3"><input type="number" name="jumlah[]" class="form-control form-control-sm" min="1" placeholder="Qty Return" required></div>
                    <div class="col-4 col-md-2"><button type="button" class="btn btn-danger btn-sm w-100 disabled"><i class="bi bi-trash"></i></button></div>
                </div>
            </div>

            <div class="d-flex flex-wrap justify-content-between align-items-center mt-2 pt-2 border-top gap-2">
                <button type="button" class="btn btn-outline-primary btn-sm" onclick="addRow()"><i class="bi bi-plus-circle me-1"></i> Tambah Baris</button>
                <button type="submit" class="btn btn-success btn-sm fw-bold px-3"><i class="bi bi-save me-1"></i> Proses & Simpan Return</button>
            </div>
        </form>
    </div>

    <script>
        var sisaMandorData = <?= json_encode((object) $sisaPerMandor) ?>;

        function switchJalurReturn() {
            var jenis = document.getElementById('pilih_jenis_return').value;
            var p1 = document.getElementById('panel-mandor-cluster');
            var p2 = document.getElementById('panel-antar-gudang');
            var p3 = document.getElementById('panel-ke-vendor');
            var badge = document.getElementById('badge-dampak-stok');
            var alasan = document.getElementById('input_alasan_return');

            p1.classList.add('d-none');
            p2.classList.add('d-none');
            p3.classList.add('d-none');

            if (jenis === 'mandor_cluster') {
                p1.classList.remove('d-none');
                badge.className = 'badge bg-light text-success';
                badge.textContent = '+ Menambah Stok <?= e($selected_gudang) ?>';
                alasan.placeholder = 'Contoh: Sisa penarikan kabel site / Batal pasang';
            } else if (jenis === 'antar_gudang') {
                p2.classList.remove('d-none');
                badge.className = 'badge bg-warning text-dark';
                badge.textContent = '- Potong Stok <?= e($selected_gudang) ?> -> Kirim ke Gudang Tujuan';
                alasan.placeholder = 'Contoh: Kelebihan stok / Tarik stok ke Pusat';
            } else if (jenis === 'ke_vendor') {
                p3.classList.remove('d-none');
                badge.className = 'badge bg-danger text-white';
                badge.textContent = '- Mengurangi Stok <?= e($selected_gudang) ?> (Keluar ke Vendor)';
                alasan.placeholder = 'Contoh: Barang cacat pabrik (DOA) / Salah kirim spek';
            }
        }

        function renderSisaBawaMandor() {
            var mid = document.getElementById('ret_id_mandor').value;
            var box = document.getElementById('box-info-sisa-mandor');
            if (!mid || !sisaMandorData[mid] || sisaMandorData[mid].length === 0) {
                box.classList.add('d-none');
                return;
            }
            var html = '<strong><i class="bi bi-exclamation-triangle-fill me-1"></i>Sisa Material Belum Dikembalikan Mandor ini:</strong><div class="d-flex flex-wrap gap-1 mt-1">';
            sisaMandorData[mid].forEach(function (it) {
                html += '<span class="badge bg-dark">' + it.nama_barang + ': ' + it.sisa_bawa + ' ' + it.satuan + '</span>';
            });
            html += '</div>';
            box.innerHTML = html;
            box.classList.remove('d-none');
        }
    </script>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white fw-bold small d-flex justify-content-between align-items-center">
            <span><i class="bi bi-clock-history text-success me-1"></i>Riwayat Return Material — <?= e($selected_gudang) ?></span>
            <span class="badge bg-secondary"><?= count($histRetur) ?> Transaksi</span>
        </div>
        <div class="card-body table-responsive p-2">
            <table class="table table-sm table-hover align-middle m-0">
                <thead class="table-light">
                    <tr>
                        <th>Kode Return</th>
                        <th>Jalur Return</th>
                        <th>Tanggal</th>
                        <th>Pihak / Tujuan</th>
                        <th>Keterangan</th>
                        <th>Status</th>
                        <th class="text-end">Aksi</th>
                    </tr>
                </thead>
                <tbody>
    <?php if (empty($histRetur)): ?>
                        <tr><td colspan="7" class="text-center text-muted py-3">Belum ada transaksi return di gudang ini.</td></tr>
    <?php endif; ?>
    <?php
    foreach ($histRetur as $hr):
        $jns = $hr['jenis_return'] ?? 'mandor_cluster';
        $lblJns = match ($jns) {
            'antar_gudang' => '<span class="badge bg-primary">Antar Gudang</span>',
            'ke_vendor' => '<span class="badge bg-danger">Ke Vendor</span>',
            default => '<span class="badge bg-success">Mandor / Site</span>',
        };
        $pihakInfo = match ($jns) {
            'antar_gudang' => 'Dari <strong>' . e($hr['id_gudang']) . '</strong> → <strong>' . e($hr['gudang_tujuan']) . '</strong>',
            'ke_vendor' => 'Vendor: <strong>' . e($hr['nama_pihak']) . '</strong>',
            default => '<strong>' . e($hr['nama_pihak']) . '</strong> <span class="badge bg-info text-dark">' . e($hr['nama_cluster'] ?: '-') . '</span>',
        };
        $isPendingTerima = ($jns === 'antar_gudang' && $hr['status_approval'] === 'Menunggu Gudang Tujuan' && in_array(strtoupper($hr['gudang_tujuan']), $gudang_akses));
        ?>
                        <tr>
                            <td class="fw-bold text-nowrap"><?= e($hr['kode_trx']) ?></td>
                            <td><?= $lblJns ?></td>
                            <td class="text-nowrap"><?= e($hr['tanggal']) ?></td>
                            <td><?= $pihakInfo ?></td>
                            <td><small><?= e($hr['alasan']) ?> (<?= (int) $hr['jml_item'] ?> item)</small></td>
                            <td>
        <?php if ($hr['status_approval'] === 'Menunggu Gudang Tujuan'): ?>
                                    <span class="badge bg-warning text-dark">Menunggu ACC <?= e($hr['gudang_tujuan']) ?></span>
        <?php else: ?>
                                    <span class="badge bg-success">Selesai</span>
        <?php endif; ?>
                            </td>
                            <td class="text-end text-nowrap">
        <?php if ($isPendingTerima): ?>
                                    <button class="btn btn-warning btn-sm py-0 px-2 fw-bold" onclick="if (confirm('Konfirmasi terima barang return ini ke stok <?= e($hr['gudang_tujuan']) ?>?'))
                                                                        submitGet('terima_return_gudang&kode_trx=<?= urlencode($hr['kode_trx']) ?>')">
                                        <i class="bi bi-check2-circle me-1"></i>Terima Stok
                                    </button>
        <?php endif; ?>
        <?php if (function_exists('btnExportTrx')) echo btnExportTrx($hr['kode_trx']); ?>
                            </td>
                        </tr>
    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
    exit;
}

if ($action === 'save_return_terpadu') {
    $id_gudang = strtoupper(trim($_POST['id_gudang'] ?? 'PROBOLINGGO'));
    checkGudangLocked($pdo, $id_gudang, $is_admin);

    $jenis_return = trim($_POST['jenis_return'] ?? 'mandor_cluster');
    $tanggal = trim($_POST['tanggal'] ?? date('Y-m-d'));
    $alasan = trim($_POST['alasan'] ?? '');
    $creator = $user_username ?: $user_nama;
    $kode_trx = 'TRX-RET-' . date('Ymd-His');

    $id_profil = 0;
    $id_cluster = 0;
    $nama_cluster = '';
    $gudang_tujuan = '';
    $status_app = 'Selesai';

    if ($jenis_return === 'mandor_cluster') {
        $id_profil = (int) ($_POST['id_mandor'] ?? 0);
        $id_cluster = (int) ($_POST['id_cluster'] ?? 0);
        if ($id_profil <= 0 || $id_cluster <= 0)
            done("Mandor/Subcont dan Cluster asal wajib dipilih.");
        $stCl = $pdo->prepare("SELECT nama_cluster FROM master_cluster WHERE id = ?");
        $stCl->execute([$id_cluster]);
        $nama_cluster = (string) $stCl->fetchColumn();
    } elseif ($jenis_return === 'antar_gudang') {
        $gudang_tujuan = strtoupper(trim($_POST['gudang_tujuan'] ?? ''));
        if ($gudang_tujuan === '' || $gudang_tujuan === $id_gudang)
            done("Gudang tujuan wajib dipilih dan harus berbeda.");
        checkGudangLocked($pdo, $gudang_tujuan, $is_admin);
        $status_app = 'Menunggu Gudang Tujuan';
    } elseif ($jenis_return === 'ke_vendor') {
        $id_profil = (int) ($_POST['id_supplier'] ?? 0);
        if ($id_profil <= 0)
            done("Vendor / Supplier wajib dipilih.");
        if (($sj = trim($_POST['no_sj_vendor'] ?? '')) !== '') {
            $alasan .= " [SJ/Ref: $sj]";
        }
    }

    try {
        $pdo->beginTransaction();
        $jmlJenis = 0;

        foreach (($_POST['id_barang'] ?? []) as $i => $id_b) {
            $id_b = (int) $id_b;
            $qty = (int) ($_POST['jumlah'][$i] ?? 0);
            if ($id_b <= 0 || $qty <= 0)
                continue;

            if ($jenis_return === 'mandor_cluster') {
                $pdo->prepare("INSERT INTO stok_gudang (id_gudang, id_barang, stok) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE stok = stok + ?")
                        ->execute([$id_gudang, $id_b, $qty, $qty]);
            } else {
                $stCek = $pdo->prepare("SELECT stok FROM stok_gudang WHERE id_gudang = ? AND id_barang = ? FOR UPDATE");
                $stCek->execute([$id_gudang, $id_b]);
                $stokNow = (int) $stCek->fetchColumn();
                if ($stokNow < $qty) {
                    throw new Exception("Stok di Gudang $id_gudang tidak mencukupi (Tersedia: $stokNow, Return: $qty).");
                }
                $pdo->prepare("UPDATE stok_gudang SET stok = stok - ? WHERE id_gudang = ? AND id_barang = ?")
                        ->execute([$qty, $id_gudang, $id_b]);
            }

            $pdo->prepare("INSERT INTO barang_return (kode_trx, jenis_return, id_gudang, gudang_tujuan, id_profil, id_cluster, nama_cluster, id_barang, jumlah, tanggal, alasan, status_approval, created_by)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                    ->execute([$kode_trx, $jenis_return, $id_gudang, $gudang_tujuan ?: null, $id_profil, $id_cluster, $nama_cluster ?: null, $id_b, $qty, $tanggal, $alasan, $status_app, $creator]);
            $jmlJenis++;
        }

        if ($jmlJenis === 0)
            throw new Exception("Minimal 1 material return harus diisi.");
        $pdo->commit();

        logAudit($pdo, 'RETUR', 'Return Material (' . strtoupper($jenis_return) . ')', $kode_trx, "Input return $jmlJenis jenis material ($alasan)", $id_gudang);
        done("OK|menu_return");
    } catch (Exception $e) {
        if ($pdo->inTransaction())
            $pdo->rollBack();
        done("Gagal menyimpan return: " . $e->getMessage());
    }
}

if ($action === 'terima_return_gudang') {
    $kode_trx = trim($_GET['kode_trx'] ?? '');
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare("SELECT * FROM barang_return WHERE kode_trx = ? AND status_approval = 'Menunggu Gudang Tujuan' FOR UPDATE");
        $st->execute([$kode_trx]);
        $items = $st->fetchAll(PDO::FETCH_ASSOC);
        if (empty($items))
            throw new Exception("Dokumen return tidak ditemukan atau sudah diterima.");

        $gdgTujuan = strtoupper($items[0]['gudang_tujuan']);
        if (!in_array($gdgTujuan, $gudang_akses))
            throw new Exception("Anda tidak memiliki akses ke Gudang $gdgTujuan.");

        foreach ($items as $it) {
            $pdo->prepare("INSERT INTO stok_gudang (id_gudang, id_barang, stok) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE stok = stok + ?")
                    ->execute([$gdgTujuan, (int) $it['id_barang'], (int) $it['jumlah'], (int) $it['jumlah']]);
        }
        $pdo->prepare("UPDATE barang_return SET status_approval = 'Selesai' WHERE kode_trx = ?")->execute([$kode_trx]);
        $pdo->commit();

        logAudit($pdo, 'RETUR', 'Terima Return Gudang', $kode_trx, "Menerima barang return dari Gudang {$items[0]['id_gudang']} ke $gdgTujuan", $gdgTujuan);
        done();
    } catch (Exception $e) {
        if ($pdo->inTransaction())
            $pdo->rollBack();
        done("Gagal konfirmasi: " . $e->getMessage());
    }
}

// =========================================================================
// 15. MASTER DATA TERPISAH: 1. VENDOR/MANDOR | 2. CLUSTER | 3. GUDANG
// =========================================================================
if ($action === 'profil_pemakai') {
    $selected_gudang = strtoupper(trim($_GET['gudang'] ?? ''));
    if ($selected_gudang === '' || !in_array($selected_gudang, $gudang_akses)) {
        $selected_gudang = in_array('PROBOLINGGO', $gudang_akses) ? 'PROBOLINGGO' : $gudang_akses[0];
    }
    $tab = trim($_GET['tab'] ?? 'vendor');
    $allGudangs = getDaftarGudang($pdo);

    $stV = $pdo->prepare("SELECT * FROM master_vendor WHERE id_gudang = ? ORDER BY tipe ASC, nama_vendor ASC");
    $stV->execute([$selected_gudang]);
    $listVendor = $stV->fetchAll(PDO::FETCH_ASSOC);

    $stC = $pdo->prepare("SELECT * FROM master_cluster WHERE id_gudang = ? ORDER BY nama_cluster ASC");
    $stC->execute([$selected_gudang]);
    $listCluster = $stC->fetchAll(PDO::FETCH_ASSOC);
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h4 class="fw-bold m-0"><i class="bi bi-diagram-3-fill text-primary me-1"></i>Master Data Operasional Terpisah</h4>
            <small class="text-muted">Pengelolaan terpisah untuk <strong>1. Vendor & Mandor</strong>, <strong>2. Cluster / Site</strong>, dan <strong>3. Gudang</strong>.</small>
        </div>
        <div class="d-flex flex-wrap gap-1">
            <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#modalTambahVendor"><i class="bi bi-person-plus-fill me-1"></i>+ Vendor / Mandor</button>
            <button class="btn btn-info text-dark btn-sm fw-bold" data-bs-toggle="modal" data-bs-target="#modalTambahCluster"><i class="bi bi-geo-alt-fill me-1"></i>+ Cluster</button>
    <?php if ($is_admin): ?>
                <button class="btn btn-dark btn-sm" data-bs-toggle="modal" data-bs-target="#modalTambahGudang"><i class="bi bi-building-add me-1"></i>+ Gudang</button>
    <?php endif; ?>
        </div>
    </div>

    <div class="d-flex flex-wrap gap-1 mb-3">
    <?php foreach ($gudang_akses as $gd): ?>
            <button type="button" class="btn btn-sm <?= $gd === $selected_gudang ? 'btn-primary fw-bold shadow-sm' : 'btn-outline-primary bg-white' ?>"
                    onclick="loadMenu('profil_pemakai', null, 'gudang=<?= urlencode($gd) ?>&tab=<?= urlencode($tab) ?>')">
                <i class="bi bi-building me-1"></i><?= e($gd) ?>
            </button>
    <?php endforeach; ?>
    </div>

    <ul class="nav nav-tabs mb-3">
        <li class="nav-item">
            <button class="nav-link <?= $tab === 'vendor' ? 'active fw-bold' : '' ?>" onclick="loadMenu('profil_pemakai', null, 'gudang=<?= urlencode($selected_gudang) ?>&tab=vendor')">
                1. Vendor & Mandor <span class="badge bg-primary ms-1"><?= count($listVendor) ?></span>
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link <?= $tab === 'cluster' ? 'active fw-bold' : '' ?>" onclick="loadMenu('profil_pemakai', null, 'gudang=<?= urlencode($selected_gudang) ?>&tab=cluster')">
                2. Cluster / Site <span class="badge bg-info text-dark ms-1"><?= count($listCluster) ?></span>
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link <?= $tab === 'gudang' ? 'active fw-bold' : '' ?>" onclick="loadMenu('profil_pemakai', null, 'gudang=<?= urlencode($selected_gudang) ?>&tab=gudang')">
                3. Daftar Gudang <span class="badge bg-dark ms-1"><?= count($allGudangs) ?></span>
            </button>
        </li>
    </ul>

    <?php if ($tab === 'vendor'): ?>
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-bold small">Daftar Vendor, Subcont & Mandor — Gudang <?= e($selected_gudang) ?></div>
            <div class="card-body table-responsive p-2">
                <table class="table table-sm table-hover align-middle m-0">
                    <thead class="table-light"><tr><th width="5%">No</th><th>Nama Vendor / Mandor</th><th>Tipe Pihak</th><th>No. HP</th><th class="text-end">Aksi</th></tr></thead>
                    <tbody>
        <?php if (empty($listVendor)): ?><tr><td colspan="5" class="text-center text-muted py-3">Belum ada data di Gudang <?= e($selected_gudang) ?>.</td></tr><?php endif; ?>
        <?php
        $no = 1;
        foreach ($listVendor as $v):
            $bTipe = stripos($v['tipe'], 'Supplier') !== false ? 'bg-danger' : 'bg-info text-dark';
            ?>
                            <tr>
                                <td><?= $no++ ?></td>
                                <td class="fw-bold"><?= e($v['nama_vendor']) ?></td>
                                <td><span class="badge <?= $bTipe ?>"><?= e($v['tipe']) ?></span></td>
                                <td><?= e($v['no_hp'] ?: '-') ?></td>
                                <td class="text-end text-nowrap">
                                    <button class="btn btn-success btn-sm py-0 px-2" onclick="loadMenu('menu_return', null, 'gudang=<?= urlencode($selected_gudang) ?>')"><i class="bi bi-arrow-return-left me-1"></i>Return</button>
                                    <button class="btn btn-outline-danger btn-sm py-0 px-2" onclick="if (confirm('Hapus data ini?'))
                                                                        submitGet('delete_vendor&id=<?= $v['id'] ?>')"><i class="bi bi-trash"></i></button>
                                </td>
                            </tr>
        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

                                    <?php elseif ($tab === 'cluster'): ?>
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-bold small">Daftar Cluster / Site Proyek — Gudang <?= e($selected_gudang) ?></div>
            <div class="card-body table-responsive p-2">
                <table class="table table-sm table-hover align-middle m-0">
                    <thead class="table-light"><tr><th width="5%">No</th><th>Nama Cluster / Site</th><th>Jenis Pekerjaan</th><th>Status</th><th class="text-end">Aksi</th></tr></thead>
                    <tbody>
        <?php if (empty($listCluster)): ?><tr><td colspan="5" class="text-center text-muted py-3">Belum ada cluster terdaftar di Gudang <?= e($selected_gudang) ?>.</td></tr><?php endif; ?>
        <?php
        $no = 1;
        foreach ($listCluster as $c):
            ?>
                            <tr>
                                <td><?= $no++ ?></td>
                                <td class="fw-bold"><?= e($c['nama_cluster']) ?></td>
                                <td><span class="badge bg-secondary"><?= e($c['jenis_pekerjaan']) ?></span></td>
                                <td><span class="badge bg-success"><?= e($c['status']) ?></span></td>
                                <td class="text-end">
                                    <button class="btn btn-outline-danger btn-sm py-0 px-2" onclick="if (confirm('Hapus cluster ini?'))
                                                                        submitGet('delete_cluster&id=<?= $c['id'] ?>')"><i class="bi bi-trash"></i></button>
                                </td>
                            </tr>
        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

                    <?php elseif ($tab === 'gudang'): ?>
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-bold small">Daftar Lokasi Gudang Terdaftar</div>
            <div class="card-body table-responsive p-2">
                <table class="table table-sm table-hover align-middle m-0">
                    <thead class="table-light"><tr><th width="5%">No</th><th>Kode / Nama Gudang</th><th>Status Akses</th><th class="text-end">Aksi</th></tr></thead>
                    <tbody>
        <?php
        $no = 1;
        foreach ($allGudangs as $g):
            ?>
                            <tr>
                                <td><?= $no++ ?></td>
                                <td class="fw-bold"><span class="badge bg-dark"><?= e($g) ?></span></td>
                                <td><?= in_array($g, $gudang_akses) ? '<span class="badge bg-success">Aktif</span>' : '<span class="badge bg-secondary">Terbatas</span>' ?></td>
                                <td class="text-end">
                                    <button class="btn btn-outline-primary btn-sm py-0 px-2" onclick="loadMenu('dashboard', null, 'gudang=<?= urlencode($g) ?>')">Lihat Stok</button>
                                </td>
                            </tr>
        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

    <div class="modal fade" id="modalTambahVendor" tabindex="-1">
        <div class="modal-dialog">
            <form class="modal-content" onsubmit="return submitForm(this, 'save_vendor_baru')">
                <div class="modal-header bg-primary text-white"><h6 class="modal-title fw-bold">Tambah Vendor / Mandor</h6><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Gudang</label>
                        <select name="id_gudang" class="form-select form-select-sm" required>
    <?php foreach ($gudang_akses as $gd): ?><option value="<?= e($gd) ?>" <?= $gd === $selected_gudang ? 'selected' : '' ?>><?= e($gd) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-2"><label class="form-label small fw-bold">Nama Vendor / Mandor</label><input type="text" name="nama_vendor" class="form-control form-control-sm" required placeholder="Contoh: PT EVANTAMA / PT ZTT"></div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Tipe Pihak</label>
                        <select name="tipe" class="form-select form-select-sm">
                            <option value="Subcont">Subcont (Pengambil Material Site)</option>
                            <option value="Mandor Internal">Mandor Internal (Pengambil Material Site)</option>
                            <option value="Supplier / Vendor">Supplier / Vendor (Pemasok & Tujuan Return)</option>
                        </select>
                    </div>
                    <div class="mb-2"><label class="form-label small fw-bold">No. HP / Kontak</label><input type="text" name="no_hp" class="form-control form-control-sm" placeholder="0812..."></div>
                </div>
                <div class="modal-footer"><button type="submit" class="btn btn-primary btn-sm fw-bold">Simpan</button></div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="modalTambahCluster" tabindex="-1">
        <div class="modal-dialog">
            <form class="modal-content" onsubmit="return submitForm(this, 'save_cluster_baru')">
                <div class="modal-header bg-info text-dark"><h6 class="modal-title fw-bold">Tambah Cluster / Site</h6><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Gudang</label>
                        <select name="id_gudang" class="form-select form-select-sm" required>
    <?php foreach ($gudang_akses as $gd): ?><option value="<?= e($gd) ?>" <?= $gd === $selected_gudang ? 'selected' : '' ?>><?= e($gd) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-2"><label class="form-label small fw-bold">Nama Cluster / Site</label><input type="text" name="nama_cluster" class="form-control form-control-sm" required placeholder="Contoh: SF DUSUN STASIUN SUKOMULYO"></div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Jenis Pekerjaan</label>
                        <select name="jenis_pekerjaan" class="form-select form-select-sm">
                            <option value="Cluster">Cluster</option><option value="Subfeeder">Subfeeder</option><option value="Backbone">Backbone</option><option value="Maintenance">Maintenance</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer"><button type="submit" class="btn btn-info text-dark btn-sm fw-bold">Simpan Cluster</button></div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="modalTambahGudang" tabindex="-1">
        <div class="modal-dialog">
            <form class="modal-content" onsubmit="return submitForm(this, 'save_gudang_baru')">
                <div class="modal-header bg-dark text-white"><h6 class="modal-title fw-bold">Tambah Lokasi Gudang Baru</h6><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <div class="mb-2"><label class="form-label small fw-bold">Kode / Nama Gudang</label><input type="text" name="nama_gudang" class="form-control form-control-sm text-uppercase" required placeholder="Contoh: LUMAJANG"></div>
                </div>
                <div class="modal-footer"><button type="submit" class="btn btn-dark btn-sm fw-bold">Buat Gudang</button></div>
            </form>
        </div>
    </div>
    <?php
    exit;
}

if ($action === 'save_vendor_baru') {
    $gdg = strtoupper(trim($_POST['id_gudang'] ?? $gudang_akses[0]));
    $nama = trim($_POST['nama_vendor'] ?? '');
    $tipe = trim($_POST['tipe'] ?? 'Subcont');
    $hp = trim($_POST['no_hp'] ?? '');
    if ($nama === '')
        done("Nama wajib diisi.");
    $pdo->prepare("INSERT INTO master_vendor (id_gudang, nama_vendor, tipe, no_hp) VALUES (?, ?, ?, ?)")->execute([$gdg, $nama, $tipe, $hp]);
    $vid = $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO profil_pemakai (id, id_gudang, nama, kategori, lokasi) VALUES (?, ?, ?, ?, '-') ON DUPLICATE KEY UPDATE nama = VALUES(nama), kategori = VALUES(kategori)")->execute([$vid, $gdg, $nama, $tipe]);
    logAudit($pdo, 'TAMBAH', 'Master Vendor', "VND#$vid", "Tambah '$nama' ($tipe)", $gdg);
    done();
}

if ($action === 'save_cluster_baru') {
    $gdg = strtoupper(trim($_POST['id_gudang'] ?? $gudang_akses[0]));
    $nama = trim($_POST['nama_cluster'] ?? '');
    $jenis = trim($_POST['jenis_pekerjaan'] ?? 'Cluster');
    if ($nama === '')
        done("Nama cluster wajib diisi.");
    $pdo->prepare("INSERT INTO master_cluster (id_gudang, nama_cluster, jenis_pekerjaan) VALUES (?, ?, ?)")->execute([$gdg, $nama, $jenis]);
    $cid = $pdo->lastInsertId();
    logAudit($pdo, 'TAMBAH', 'Master Cluster', "CLS#$cid", "Tambah cluster '$nama' ($jenis)", $gdg);
    done();
}

if ($action === 'save_gudang_baru' && $is_admin) {
    $gdg = strtoupper(preg_replace('/[^A-Z0-9_]/', '', strtoupper(trim($_POST['nama_gudang'] ?? ''))));
    if ($gdg === '')
        done("Kode gudang tidak valid.");
    $firstMat = (int) $pdo->query("SELECT id FROM material ORDER BY id ASC LIMIT 1")->fetchColumn();
    if ($firstMat > 0) {
        $pdo->prepare("INSERT IGNORE INTO stok_gudang (id_gudang, id_barang, stok) VALUES (?, ?, 0)")->execute([$gdg, $firstMat]);
    }
    logAudit($pdo, 'TAMBAH', 'Master Gudang', $gdg, "Menambahkan gudang baru '$gdg'", $gdg);
    done();
}

if ($action === 'delete_vendor') {
    $id = (int) ($_GET['id'] ?? 0);
    $pdo->prepare("DELETE FROM master_vendor WHERE id = ?")->execute([$id]);
    $pdo->prepare("DELETE FROM profil_pemakai WHERE id = ?")->execute([$id]);
    logAudit($pdo, 'HAPUS', 'Master Vendor', "VND#$id", "Menghapus vendor/mandor #$id");
    done();
}

if ($action === 'delete_cluster') {
    $id = (int) ($_GET['id'] ?? 0);
    $pdo->prepare("DELETE FROM master_cluster WHERE id = ?")->execute([$id]);
    logAudit($pdo, 'HAPUS', 'Master Cluster', "CLS#$id", "Menghapus cluster #$id");
    done();
}
// =========================================================================
// SCAN SURAT JALAN KHUSUS DAFTAR ITEM BARANG MASUK
// =========================================================================
if ($action === 'scan_surat_jalan') {
    if (ob_get_length())
        ob_clean();
    header('Content-Type: application/json; charset=utf-8');

    // Opsional: isi API Key gratis dari Google AI Studio untuk pembacaan tabel/tulisan tangan kompleks.
    // Jika dikosongkan (''), sistem otomatis memakai OCR Browser gratis tanpa API Key.
    $apiKey = '';

    try {
        if (!isset($_FILES['sj_file']) || $_FILES['sj_file']['error'] !== UPLOAD_ERR_OK) {
            throw new Exception("Pilih atau foto dokumen Surat Jalan terlebih dahulu.");
        }

        $masterMat = $pdo->query("SELECT id, nama_barang, satuan FROM material ORDER BY nama_barang ASC")->fetchAll(PDO::FETCH_ASSOC);

        if ($apiKey === '') {
            echo json_encode([
                'status' => 'fallback_ocr',
                'master' => $masterMat
            ]);
            exit;
        }

        $tmp = $_FILES['sj_file']['tmp_name'];
        $info = @getimagesize($tmp);
        $mime = $info['mime'] ?? 'image/jpeg';
        if (!$info || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'])) {
            throw new Exception("Format file harus gambar JPG, PNG, atau WEBP.");
        }

        $b64 = base64_encode(file_get_contents($tmp));
        $masterJson = json_encode($masterMat, JSON_UNESCAPED_UNICODE);

        $prompt = "Fokus HANYA mengekstrak daftar barang yang masuk dari foto Surat Jalan ini ke JSON murni:\n"
                . "{\"items\": [{\"id_barang\": ID integer paling cocok dari Master Material atau 0 jika tidak cocok, "
                . "\"nama_sj\": \"nama barang di surat jalan\", \"qty\": angka_jumlah_integer, \"satuan\": \"satuan\"}]}\n"
                . "Daftar Master Material: $masterJson";

        $payload = [
            'contents' => [[
            'parts' => [
                ['text' => $prompt],
                ['inline_data' => ['mime_type' => $mime, 'data' => $b64]]
            ]
                ]],
            'generationConfig' => [
                'temperature' => 0.1,
                'responseMimeType' => 'application/json'
            ]
        ];

        $ch = curl_init("https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=" . urlencode($apiKey));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_TIMEOUT => 30
        ]);
        $res = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code !== 200 || !$res) {
            throw new Exception("Koneksi AI gagal (HTTP $code).");
        }

        $decoded = json_decode($res, true);
        $textOut = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? '{}';
        $parsed = json_decode($textOut, true);

        if (!is_array($parsed)) {
            throw new Exception("Format hasil pembacaan AI tidak valid.");
        }

        echo json_encode(['status' => 'ok', 'items' => $parsed['items'] ?? []]);
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    }
    exit;
}

echo '<div class="alert alert-warning">Menu tidak ditemukan (<code>' . e($action) . '</code>).</div>';
