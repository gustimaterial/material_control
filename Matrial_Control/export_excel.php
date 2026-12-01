<?php
ob_start();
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

function formatTanggalSlash(?string $dateStr): string {
    if (empty($dateStr) || $dateStr === '0000-00-00')
        return '-';
    $ts = strtotime($dateStr);
    if (!$ts)
        return htmlspecialchars($dateStr);
    return date('d/m/Y', $ts);
}

function normMatKey(string $name): string {
    $k = strtolower(preg_replace('/[\s\.,\-_]+/', '', trim($name)));
    $aliases = [
        'bulldoggrip48' => 'buldogrip48',
        'steelclamb' => 'steelclamp',
    ];
    return $aliases[$k] ?? $k;
}

function getJamTransaksi(PDO $pdo, string $table, string $kode_trx): string {
    $cols = [];
    if (hasColumn($pdo, $table, 'jam_trx'))
        $cols[] = 'jam_trx';
    if (hasColumn($pdo, $table, 'created_at'))
        $cols[] = 'created_at';
    if (empty($cols))
        return date('H.i');

    $st = $pdo->prepare("SELECT " . implode(', ', $cols) . " FROM `$table` WHERE kode_trx = ? LIMIT 1");
    $st->execute([$kode_trx]);
    $row = $st->fetch(PDO::FETCH_ASSOC);

    $jam = trim((string) ($row['jam_trx'] ?? ''));
    if ($jam === '' && !empty($row['created_at'])) {
        $ts = strtotime($row['created_at']);
        if ($ts)
            $jam = date('H:i', $ts);
    }
    return ($jam !== '' && $jam !== '-') ? str_replace(':', '.', substr($jam, 0, 5)) : date('H.i');
}

/**
 * Membangun struktur 2 tingkat kolom material dengan urutan baku:
 * - Baris 1 (18 kolom): Suspension 48C s/d Steel Clamp
 * - Baris 2 (16 kolom + tambahan jika ada): FAT s/d HDPE Ungu (40/34)
 */
function buildMaterialLayout(PDO $pdo): array {
    $tier1Labels = [
        'Suspension 48C',
        'Suspension 144C',
        'Pole Clamp',
        'Dead End',
        'Dead End 144',
        'Slack Hanger',
        'Plat Belt',
        'Stopping',
        'Buldogrip 48',
        'Sling Wire 6mm',
        'Helical 144 C',
        'OTB 144 C',
        'JC 48 C',
        'JC DOME 48 C',
        'JC 144 C',
        'JC DOME 144 C',
        'Patchcore',
        'Steel Clamp',
    ];

    $tier2Labels = [
        'FAT',
        'FDT 48',
        'FDT 72',
        'Cable 24C',
        'Cable 36C',
        'Cable 48C',
        'Cable 144C',
        'Pole 7/2,5',
        'Pole 7/3',
        'Pole 7/4',
        'Pole 9/4',
        'JC 48',
        'Precast',
        'Pedestal',
        'HDPE Hitam (30/28)',
        'HDPE Ungu (40/34)',
    ];

    $st = $pdo->query("SELECT id, nama_barang FROM material ORDER BY id ASC");
    $dbMaterials = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];

    // Petakan nama material yang dinormalisasi -> daftar id_barang di database
    $keyToIds = [];
    foreach ($dbMaterials as $m) {
        $k = normMatKey($m['nama_barang']);
        $keyToIds[$k][] = (int) $m['id'];
    }

    $usedKeys = [];
    $tier1 = [];
    foreach ($tier1Labels as $lbl) {
        $k = normMatKey($lbl);
        $usedKeys[$k] = true;
        $tier1[] = [
            'label' => $lbl,
            'ids' => $keyToIds[$k] ?? [],
        ];
    }

    $tier2 = [];
    foreach ($tier2Labels as $lbl) {
        $k = normMatKey($lbl);
        $usedKeys[$k] = true;
        $tier2[] = [
            'label' => $lbl,
            'ids' => $keyToIds[$k] ?? [],
        ];
    }

    // Jika ada material tambahan di database di luar 34 item baku, taruh di akhir baris ke-2
    $extraMap = [];
    foreach ($dbMaterials as $m) {
        $k = normMatKey($m['nama_barang']);
        if (!isset($usedKeys[$k])) {
            if (!isset($extraMap[$k])) {
                $extraMap[$k] = [
                    'label' => trim($m['nama_barang']),
                    'ids' => [],
                ];
            }
            $extraMap[$k]['ids'][] = (int) $m['id'];
        }
    }
    foreach ($extraMap as $extCol) {
        $tier2[] = $extCol;
    }

    $maxMatCols = max(count($tier1), count($tier2));
    return [$tier1, $tier2, $maxMatCols];
}

function sumSlotQty(array $ids, array $qtyMap): int {
    $total = 0;
    foreach ($ids as $id) {
        $total += (int) ($qtyMap[$id] ?? 0);
    }
    return $total;
}

/**
 * Merender 4 baris untuk setiap transaksi:
 * Baris 1: Kode TRX | Mandor / Subcont | Keterangan / Location | Tanggal | No. PO | [Material Baris 1...]
 * Baris 2: Data TRX | Nama Mandor      | Lokasi / Catatan      | dd/mm/yyyy | PO  | [Qty Baris 1...]
 * Baris 3: DAFTAR MATERIAL LANJUTAN (colspan=5)                                    | [Material Baris 2...]
 * Baris 4: (kosong colspan=5)                                                      | [Qty Baris 2...]
 */
function renderTransactionMatrix(array $trx, array $tier1, array $tier2, int $maxMatCols): string {
    $qtyMap = $trx['qtyMap'] ?? [];
    $html = '';

    // BARIS 1: HEADER UTAMA + MATERIAL BARIS 1
    $html .= '<tr>';
    $html .= '<th class="th-info">Kode TRX</th>';
    $html .= '<th class="th-info">Mandor / Subcont</th>';
    $html .= '<th class="th-info">Keterangan / Location</th>';
    $html .= '<th class="th-info">Tanggal</th>';
    $html .= '<th class="th-info">No. PO</th>';
    for ($c = 0; $c < $maxMatCols; $c++) {
        if (isset($tier1[$c])) {
            $html .= '<th class="th-mat">' . htmlspecialchars($tier1[$c]['label']) . '</th>';
        } else {
            $html .= '<td class="td-empty"></td>';
        }
    }
    $html .= '</tr>';

    // BARIS 2: DATA TRANSAKSI + QTY MATERIAL BARIS 1
    $html .= '<tr>';
    $html .= '<td class="td-kode text-str">' . htmlspecialchars($trx['kode_trx']) . '</td>';
    $html .= '<td class="td-mandor text-str"><strong>' . htmlspecialchars($trx['mandor']) . '</strong></td>';
    $html .= '<td class="td-ket text-str">' . htmlspecialchars($trx['keterangan']) . '</td>';
    $html .= '<td class="td-tgl text-str">' . htmlspecialchars($trx['tanggal']) . '</td>';
    $html .= '<td class="td-po text-str">' . htmlspecialchars($trx['no_po']) . '</td>';
    for ($c = 0; $c < $maxMatCols; $c++) {
        if (isset($tier1[$c])) {
            $val = sumSlotQty($tier1[$c]['ids'], $qtyMap);
            $disp = $val > 0 ? $val : '';
            $html .= '<td class="td-qty">' . $disp . '</td>';
        } else {
            $html .= '<td class="td-empty"></td>';
        }
    }
    $html .= '</tr>';

    // BARIS 3: DAFTAR MATERIAL LANJUTAN + MATERIAL BARIS 2
    $html .= '<tr>';
    $html .= '<th colspan="5" class="th-lanjutan">DAFTAR MATERIAL LANJUTAN</th>';
    for ($c = 0; $c < $maxMatCols; $c++) {
        if (isset($tier2[$c])) {
            $html .= '<th class="th-mat">' . htmlspecialchars($tier2[$c]['label']) . '</th>';
        } else {
            $html .= '<td class="td-empty"></td>';
        }
    }
    $html .= '</tr>';

    // BARIS 4: SEL KOSONG KIRI + QTY MATERIAL BARIS 2
    $html .= '<tr>';
    $html .= '<td colspan="5" class="td-lanjutan-blank"></td>';
    for ($c = 0; $c < $maxMatCols; $c++) {
        if (isset($tier2[$c])) {
            $val = sumSlotQty($tier2[$c]['ids'], $qtyMap);
            $disp = $val > 0 ? $val : '';
            $html .= '<td class="td-qty">' . $disp . '</td>';
        } else {
            $html .= '<td class="td-empty"></td>';
        }
    }
    $html .= '</tr>';

    return $html;
}

$kode_trx = trim($_GET['kode_trx'] ?? '');
$jenis = strtolower(trim($_GET['jenis'] ?? ''));
$gudang = strtoupper(trim($_GET['gudang'] ?? ''));

$user_role = $_SESSION['role'] ?? 'viewer';
$user_gudang = $_SESSION['id_gudang'] ?? 'PUSAT';

$gudang_akses = [];
if ($user_role !== 'admin') {
    foreach (explode(',', $user_gudang) as $g) {
        $clean = strtoupper(trim($g));
        if ($clean !== '')
            $gudang_akses[] = $clean;
    }
    if (empty($gudang_akses))
        $gudang_akses = ['PUSAT'];
}

list($tier1, $tier2, $maxMatCols) = buildMaterialLayout($pdo);

// Lebar 5 kolom info kiri + lebar dinamis kolom material kanan
$infoWidths = [195, 145, 250, 95, 85];
$matWidths = [];
for ($c = 0; $c < $maxMatCols; $c++) {
    $len1 = isset($tier1[$c]) ? strlen($tier1[$c]['label']) : 0;
    $len2 = isset($tier2[$c]) ? strlen($tier2[$c]['label']) : 0;
    $maxLen = max($len1, $len2, 8);
    $matWidths[$c] = max(88, $maxLen * 8 + 18);
}

$totalCols = 5 + $maxMatCols;
$halfLeft = (int) floor($totalCols / 2);
$halfRight = $totalCols - $halfLeft;

$judulDoc = 'REKAP DATA MATERIAL';
$fileSuffix = 'Export_Material';
$trxList = [];

// =========================================================================
// MODE 1: EXPORT SATU TRANSAKSI (?kode_trx=...)
// =========================================================================
if ($kode_trx !== '') {
    $fileSuffix = $kode_trx;

    if (strpos($kode_trx, 'TRX-IN-') === 0) {
        $judulDoc = 'FORM PENERIMAAN MATERIAL';
        $poCol = hasColumn($pdo, 'barang_masuk', 'no_po') ? 'm.no_po' : "'-' AS no_po";
        $stmt = $pdo->prepare("
            SELECT m.kode_trx, m.id_gudang, m.tanggal, m.sumber, m.keterangan, $poCol, m.id_barang, SUM(m.jumlah) AS qty
            FROM barang_masuk m
            WHERE m.kode_trx = ?
            GROUP BY m.kode_trx, m.id_gudang, m.tanggal, m.sumber, m.keterangan, no_po, m.id_barang
        ");
        $stmt->execute([$kode_trx]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($rows)) {
            $h = $rows[0];
            if ($user_role !== 'admin' && !in_array(strtoupper(trim($h['id_gudang'])), $gudang_akses)) {
                ob_end_clean();
                die("Akses Ditolak: Anda tidak memiliki akses ke dokumen Gudang {$h['id_gudang']}.");
            }
            $qMap = [];
            foreach ($rows as $r)
                $qMap[(int) $r['id_barang']] = (int) $r['qty'];
            $trxList[] = [
                'kode_trx' => $h['kode_trx'],
                'mandor' => $h['sumber'] ?: '-',
                'keterangan' => $h['keterangan'] ?: ('Gudang ' . $h['id_gudang']),
                'tanggal' => formatTanggalSlash($h['tanggal']),
                'no_po' => trim((string) ($h['no_po'] ?? '')) !== '' ? $h['no_po'] : '-',
                'qtyMap' => $qMap,
            ];
        }
    } elseif (strpos($kode_trx, 'TRX-OUT-') === 0) {
        $judulDoc = 'FORM PENGAMBILAN MATERIAL';
        $poCol = hasColumn($pdo, 'barang_keluar', 'no_po') ? 'k.no_po' : "'-' AS no_po";
        $stmt = $pdo->prepare("
            SELECT k.kode_trx, k.id_gudang, k.tanggal, COALESCE(p.nama, '-') AS nama_mandor, k.catatan, $poCol, k.id_barang, SUM(k.jumlah) AS qty
            FROM barang_keluar k
            LEFT JOIN profil_pemakai p ON k.id_profil = p.id
            WHERE k.kode_trx = ?
            GROUP BY k.kode_trx, k.id_gudang, k.tanggal, nama_mandor, k.catatan, no_po, k.id_barang
        ");
        $stmt->execute([$kode_trx]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($rows)) {
            $h = $rows[0];
            if ($user_role !== 'admin' && !in_array(strtoupper(trim($h['id_gudang'])), $gudang_akses)) {
                ob_end_clean();
                die("Akses Ditolak: Anda tidak memiliki akses ke dokumen Gudang {$h['id_gudang']}.");
            }
            $qMap = [];
            foreach ($rows as $r)
                $qMap[(int) $r['id_barang']] = (int) $r['qty'];
            $trxList[] = [
                'kode_trx' => $h['kode_trx'],
                'mandor' => $h['nama_mandor'] ?: '-',
                'keterangan' => $h['catatan'] ?: '-',
                'tanggal' => formatTanggalSlash($h['tanggal']),
                'no_po' => trim((string) ($h['no_po'] ?? '')) !== '' ? $h['no_po'] : '-',
                'qtyMap' => $qMap,
            ];
        }
    } elseif (strpos($kode_trx, 'TRX-RET-') === 0) {
        $judulDoc = 'FORM PENGEMBALIAN MATERIAL';
        $poCol = hasColumn($pdo, 'barang_return', 'no_po') ? 'r.no_po' : "'-' AS no_po";
        $stmt = $pdo->prepare("
            SELECT r.kode_trx, r.id_gudang, r.tanggal, COALESCE(p.nama, '-') AS nama_mandor, r.alasan, $poCol, r.id_barang, SUM(r.jumlah) AS qty
            FROM barang_return r
            LEFT JOIN profil_pemakai p ON r.id_profil = p.id
            WHERE r.kode_trx = ?
            GROUP BY r.kode_trx, r.id_gudang, r.tanggal, nama_mandor, r.alasan, no_po, r.id_barang
        ");
        $stmt->execute([$kode_trx]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($rows)) {
            $h = $rows[0];
            if ($user_role !== 'admin' && !in_array(strtoupper(trim($h['id_gudang'])), $gudang_akses)) {
                ob_end_clean();
                die("Akses Ditolak: Anda tidak memiliki akses ke dokumen Gudang {$h['id_gudang']}.");
            }
            $qMap = [];
            foreach ($rows as $r)
                $qMap[(int) $r['id_barang']] = (int) $r['qty'];
            $trxList[] = [
                'kode_trx' => $h['kode_trx'],
                'mandor' => $h['nama_mandor'] ?: '-',
                'keterangan' => $h['alasan'] ?: '-',
                'tanggal' => formatTanggalSlash($h['tanggal']),
                'no_po' => trim((string) ($h['no_po'] ?? '')) !== '' ? $h['no_po'] : '-',
                'qtyMap' => $qMap,
            ];
        }
    } elseif (strpos($kode_trx, 'TRX-TRF-') === 0) {
        $judulDoc = 'FORM TRANSFER MATERIAL';
        $poCol = hasColumn($pdo, 'transfer_gudang', 'no_po') ? 't.no_po' : "'-' AS no_po";
        $stmt = $pdo->prepare("
            SELECT t.kode_trx, t.gudang_asal, t.gudang_tujuan, t.tanggal, t.created_by, t.keterangan, $poCol, t.id_barang, SUM(t.jumlah) AS qty
            FROM transfer_gudang t
            WHERE t.kode_trx = ?
            GROUP BY t.kode_trx, t.gudang_asal, t.gudang_tujuan, t.tanggal, t.created_by, t.keterangan, no_po, t.id_barang
        ");
        $stmt->execute([$kode_trx]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($rows)) {
            $h = $rows[0];
            if ($user_role !== 'admin' && !in_array(strtoupper(trim($h['gudang_asal'])), $gudang_akses) && !in_array(strtoupper(trim($h['gudang_tujuan'])), $gudang_akses)) {
                ob_end_clean();
                die("Akses Ditolak: Anda tidak memiliki akses ke dokumen transfer ini.");
            }
            $qMap = [];
            foreach ($rows as $r)
                $qMap[(int) $r['id_barang']] = (int) $r['qty'];
            $ketTrf = "Gudang {$h['gudang_asal']} -> Gudang {$h['gudang_tujuan']}" . (!empty($h['keterangan']) ? " ({$h['keterangan']})" : '');
            $trxList[] = [
                'kode_trx' => $h['kode_trx'],
                'mandor' => $h['created_by'] ?: 'Transfer Internal',
                'keterangan' => $ketTrf,
                'tanggal' => formatTanggalSlash($h['tanggal']),
                'no_po' => trim((string) ($h['no_po'] ?? '')) !== '' ? $h['no_po'] : '-',
                'qtyMap' => $qMap,
            ];
        }
    }

    if (empty($trxList)) {
        ob_end_clean();
        die("Data transaksi tidak ditemukan untuk kode: " . htmlspecialchars($kode_trx));
    }

// =========================================================================
// MODE 2: REKAP LAPORAN EXCEL (?jenis=stok|masuk|keluar|retur|transfer)
// =========================================================================
} elseif ($jenis === 'stok') {
    $gdgTarget = $gudang !== '' ? $gudang : ($user_role === 'admin' ? 'PUSAT' : ($gudang_akses[0] ?? 'PUSAT'));
    if ($user_role !== 'admin' && !in_array($gdgTarget, $gudang_akses)) {
        ob_end_clean();
        die("Akses Ditolak: Anda tidak memiliki akses ke Gudang $gdgTarget.");
    }
    $judulDoc = "LAPORAN STOK MATERIAL — GUDANG $gdgTarget";
    $fileSuffix = "Stok_Gudang_" . $gdgTarget;

    $st = $pdo->prepare("
        SELECT id_barang, SUM(COALESCE(stok, 0)) AS total_stok
        FROM stok_gudang
        WHERE id_gudang = ?
        GROUP BY id_barang
    ");
    $st->execute([$gdgTarget]);
    $qMap = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $qMap[(int) $r['id_barang']] = (int) $r['total_stok'];
    }
    $trxList[] = [
        'kode_trx' => 'STOK-' . $gdgTarget,
        'mandor' => 'Admin Gudang',
        'keterangan' => 'Stok Tersedia Gudang ' . $gdgTarget,
        'tanggal' => date('d/m/Y'),
        'no_po' => '-',
        'qtyMap' => $qMap,
    ];
} elseif ($jenis === 'masuk') {
    $judulDoc = 'REKAP PENERIMAAN / BARANG MASUK';
    $fileSuffix = 'Rekap_Barang_Masuk_' . date('Ymd');
    $poCol = hasColumn($pdo, 'barang_masuk', 'no_po') ? 'm.no_po' : "'-' AS no_po";
    $st = $pdo->query("
        SELECT m.kode_trx, m.id_gudang, m.tanggal, m.sumber, m.keterangan, $poCol, m.id_barang, SUM(m.jumlah) AS qty
        FROM barang_masuk m
        GROUP BY m.kode_trx, m.id_gudang, m.tanggal, m.sumber, m.keterangan, no_po, m.id_barang
        ORDER BY m.tanggal DESC, m.kode_trx DESC
    ");
    $grouped = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($user_role !== 'admin' && !in_array(strtoupper(trim($r['id_gudang'])), $gudang_akses))
            continue;
        $k = $r['kode_trx'];
        if (!isset($grouped[$k])) {
            $grouped[$k] = [
                'kode_trx' => $r['kode_trx'],
                'mandor' => $r['sumber'] ?: '-',
                'keterangan' => $r['keterangan'] ?: ('Gudang ' . $r['id_gudang']),
                'tanggal' => formatTanggalSlash($r['tanggal']),
                'no_po' => trim((string) ($r['no_po'] ?? '')) !== '' ? $r['no_po'] : '-',
                'qtyMap' => [],
            ];
        }
        $grouped[$k]['qtyMap'][(int) $r['id_barang']] = (int) $r['qty'];
    }
    $trxList = array_values($grouped);
} elseif ($jenis === 'retur') {
    $judulDoc = 'REKAP PENGEMBALIAN (RETUR) MATERIAL';
    $fileSuffix = 'Rekap_Retur_Material_' . date('Ymd');
    $poCol = hasColumn($pdo, 'barang_return', 'no_po') ? 'r.no_po' : "'-' AS no_po";
    $st = $pdo->query("
        SELECT r.kode_trx, r.id_gudang, r.tanggal, COALESCE(p.nama, '-') AS nama_mandor, r.alasan, $poCol, r.id_barang, SUM(r.jumlah) AS qty
        FROM barang_return r
        LEFT JOIN profil_pemakai p ON r.id_profil = p.id
        GROUP BY r.kode_trx, r.id_gudang, r.tanggal, nama_mandor, r.alasan, no_po, r.id_barang
        ORDER BY r.tanggal DESC, r.kode_trx DESC
    ");
    $grouped = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($user_role !== 'admin' && !in_array(strtoupper(trim($r['id_gudang'])), $gudang_akses))
            continue;
        $k = $r['kode_trx'];
        if (!isset($grouped[$k])) {
            $grouped[$k] = [
                'kode_trx' => $r['kode_trx'],
                'mandor' => $r['nama_mandor'] ?: '-',
                'keterangan' => $r['alasan'] ?: '-',
                'tanggal' => formatTanggalSlash($r['tanggal']),
                'no_po' => trim((string) ($r['no_po'] ?? '')) !== '' ? $r['no_po'] : '-',
                'qtyMap' => [],
            ];
        }
        $grouped[$k]['qtyMap'][(int) $r['id_barang']] = (int) $r['qty'];
    }
    $trxList = array_values($grouped);
} elseif ($jenis === 'transfer') {
    $judulDoc = 'REKAP TRANSFER ANTAR GUDANG';
    $fileSuffix = 'Rekap_Transfer_Gudang_' . date('Ymd');
    $poCol = hasColumn($pdo, 'transfer_gudang', 'no_po') ? 't.no_po' : "'-' AS no_po";
    $st = $pdo->query("
        SELECT t.kode_trx, t.gudang_asal, t.gudang_tujuan, t.tanggal, t.created_by, t.keterangan, $poCol, t.id_barang, SUM(t.jumlah) AS qty
        FROM transfer_gudang t
        GROUP BY t.kode_trx, t.gudang_asal, t.gudang_tujuan, t.tanggal, t.created_by, t.keterangan, no_po, t.id_barang
        ORDER BY t.tanggal DESC, t.kode_trx DESC
    ");
    $grouped = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($user_role !== 'admin' && !in_array(strtoupper(trim($r['gudang_asal'])), $gudang_akses) && !in_array(strtoupper(trim($r['gudang_tujuan'])), $gudang_akses))
            continue;
        $k = $r['kode_trx'];
        if (!isset($grouped[$k])) {
            $ketTrf = "Gudang {$r['gudang_asal']} -> Gudang {$r['gudang_tujuan']}" . (!empty($r['keterangan']) ? " ({$r['keterangan']})" : '');
            $grouped[$k] = [
                'kode_trx' => $r['kode_trx'],
                'mandor' => $r['created_by'] ?: 'Transfer Internal',
                'keterangan' => $ketTrf,
                'tanggal' => formatTanggalSlash($r['tanggal']),
                'no_po' => trim((string) ($r['no_po'] ?? '')) !== '' ? $r['no_po'] : '-',
                'qtyMap' => [],
            ];
        }
        $grouped[$k]['qtyMap'][(int) $r['id_barang']] = (int) $r['qty'];
    }
    $trxList = array_values($grouped);
} elseif ($jenis === 'keluar') {
    $judulDoc = 'REKAP PENGAMBILAN / BARANG KELUAR';
    $fileSuffix = 'Rekap_Barang_Keluar_' . date('Ymd');
    $poCol = hasColumn($pdo, 'barang_keluar', 'no_po') ? 'k.no_po' : "'-' AS no_po";
    $st = $pdo->query("
        SELECT k.kode_trx, k.id_gudang, k.tanggal, COALESCE(p.nama, '-') AS nama_mandor, k.catatan, $poCol, k.id_barang, SUM(k.jumlah) AS qty
        FROM barang_keluar k
        LEFT JOIN profil_pemakai p ON k.id_profil = p.id
        GROUP BY k.kode_trx, k.id_gudang, k.tanggal, nama_mandor, k.catatan, no_po, k.id_barang
        ORDER BY k.tanggal DESC, k.kode_trx DESC
    ");
    $grouped = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($user_role !== 'admin' && !in_array(strtoupper(trim($r['id_gudang'])), $gudang_akses))
            continue;
        $k = $r['kode_trx'];
        if (!isset($grouped[$k])) {
            $grouped[$k] = [
                'kode_trx' => $r['kode_trx'],
                'mandor' => $r['nama_mandor'] ?: '-',
                'keterangan' => $r['catatan'] ?: '-',
                'tanggal' => formatTanggalSlash($r['tanggal']),
                'no_po' => trim((string) ($r['no_po'] ?? '')) !== '' ? $r['no_po'] : '-',
                'qtyMap' => [],
            ];
        }
        $grouped[$k]['qtyMap'][(int) $r['id_barang']] = (int) $r['qty'];
    }
    $trxList = array_values($grouped);
} else {
    ob_end_clean();
    die("Parameter kode_trx atau jenis laporan tidak valid.");
}

if ($kode_trx !== '' && !empty($trxList)) {
    $tblMap = [
        'TRX-IN-' => 'barang_masuk',
        'TRX-OUT-' => 'barang_keluar',
        'TRX-RET-' => 'barang_return',
        'TRX-TRF-' => 'transfer_gudang',
    ];
    $tblAktif = 'barang_keluar';
    foreach ($tblMap as $prefix => $tbl) {
        if (strpos($kode_trx, $prefix) === 0) {
            $tblAktif = $tbl;
            break;
        }
    }

    $nama_form = ucwords(strtolower($judulDoc));
    $raw_ket = trim((string) ($trxList[0]['keterangan'] ?? ''));
    $cluster_clean = trim(preg_replace('/\s*\([^()]*\)\s*$/', '', $raw_ket));
    if ($cluster_clean === '' || $cluster_clean === '-') {
        $cluster_clean = $kode_trx;
    }
    $tgl_file = str_replace('/', '-', $trxList[0]['tanggal'] ?? date('d-m-Y'));
    $jam_file = getJamTransaksi($pdo, $tblAktif, $kode_trx);

    $raw_filename = trim($nama_form . ' - ' . $cluster_clean . ' - ' . $tgl_file . ' ' . $jam_file);
    $safe_filename = preg_replace('/[\/\\\\:*?"<>|]+/', '-', $raw_filename) . '.xls';
} else {
    $safe_filename = preg_replace('/[^A-Za-z0-9_\-]/', '_', $fileSuffix) . '.xls';
}

ob_end_clean();
header("Content-Type: application/vnd.ms-excel; charset=utf-8");
header("Content-Disposition: attachment; filename=\"" . $safe_filename . "\"");
header("Pragma: no-cache");
header("Expires: 0");
?>
<html xmlns:o="urn:schemas-microsoft-com:office:office"
      xmlns:x="urn:schemas-microsoft-com:office:excel"
      xmlns="http://www.w3.org/TR/REC-html40">
    <head>
        <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
        <!--[if gte mso 9]>
        <xml>
            <x:ExcelWorkbook>
                <x:ExcelWorksheets>
                    <x:ExcelWorksheet>
                        <x:Name>Data Material</x:Name>
                        <x:WorksheetOptions>
                            <x:DisplayGridlines/>
                        </x:WorksheetOptions>
                    </x:ExcelWorksheet>
                </x:ExcelWorksheets>
            </x:ExcelWorkbook>
        </xml>
        <![endif]-->
        <style>
            body {
                font-family: Arial, Helvetica, sans-serif;
                font-size: 10pt;
                color: #000000;
            }
            table {
                border-collapse: collapse;
            }
            .text-str {
                mso-number-format: "\@";
            }
            .kop-left {
                border-bottom: 2px solid #b5a36a;
                vertical-align: middle;
                text-align: left;
                padding-bottom: 6px;
            }
            .kop-right {
                border-bottom: 2px solid #b5a36a;
                vertical-align: middle;
                text-align: right;
                font-size: 8.5pt;
                color: #4b5563;
                padding-bottom: 6px;
            }
            .title {
                font-size: 13pt;
                font-weight: bold;
                text-align: center;
                padding: 8px 0 4px 0;
                text-transform: uppercase;
            }
            .th-info, .th-mat {
                border: 1.5px solid #000000;
                font-weight: bold;
                text-align: center;
                vertical-align: middle;
                background-color: #ffffff;
                padding: 5px 6px;
                font-size: 10pt;
                white-space: nowrap;
                height: 24px;
            }
            .th-lanjutan {
                border: 1.5px solid #000000;
                font-weight: bold;
                text-align: center;
                vertical-align: middle;
                background-color: #ffffff;
                padding: 5px 6px;
                font-size: 10pt;
                letter-spacing: 0.4px;
                height: 24px;
            }
            .td-kode, .td-tgl, .td-po, .td-qty {
                border: 1px solid #000000;
                text-align: center;
                vertical-align: middle;
                background-color: #ffffff;
                padding: 4px 6px;
                font-size: 10pt;
                white-space: nowrap;
                height: 22px;
            }
            .td-mandor, .td-ket {
                border: 1px solid #000000;
                text-align: left;
                vertical-align: middle;
                background-color: #ffffff;
                padding: 4px 6px;
                font-size: 10pt;
                white-space: nowrap;
                height: 22px;
            }
            .td-lanjutan-blank {
                border: 1px solid #000000;
                background-color: #ffffff;
                height: 22px;
            }
            .td-empty {
                border: none;
                background-color: #f3f4f6;
            }
        </style>
    </head>
    <body>
        <table>
<?php foreach ($infoWidths as $w): ?>
                <col width="<?= (int) $w ?>">
<?php endforeach; ?>
<?php foreach ($matWidths as $w): ?>
                    <col width="<?= (int) $w ?>">
<?php endforeach; ?>

                    <!-- KOP SURAT -->
                    <tr>
                        <td colspan="<?= $halfLeft ?>" class="kop-left">
                            <span style="font-size: 18pt; font-weight: bold; color: #b5a36a;">BUANA</span><br>
                                <span style="font-size: 10pt; letter-spacing: 1px; color: #555555;">MENARA INDONESIA</span>
                        </td>
                        <td colspan="<?= $halfRight ?>" class="kop-right">
                            Pergudangan Bandara Benda Permai Blok G31, Jl. Raya Perancis No. 68, Kel. Benda, Kec Benda, Kota Tangerang, Banten 15125<br>
                                Email: buanamenaraindonesia@gmail.com | Tlp: +62 821-3586-6988
                        </td>
                    </tr>

                    <!-- JUDUL -->
                    <tr>
                        <td colspan="<?= $totalCols ?>" class="title"><?= htmlspecialchars($judulDoc) ?></td>
                    </tr>
                    <tr>
                        <td colspan="<?= $totalCols ?>" height="6"></td>
                    </tr>

                    <!-- DAFTAR BLOK TRANSAKSI -->
<?php if (empty($trxList)): ?>
                        <tr>
                            <td colspan="<?= $totalCols ?>" class="td-kode">Tidak ada data transaksi.</td>
                        </tr>
                    <?php else: ?>
    <?php foreach ($trxList as $idx => $trx): ?>
        <?= renderTransactionMatrix($trx, $tier1, $tier2, $maxMatCols) ?>
        <?php if ($idx < count($trxList) - 1): ?>
                                <tr>
                                    <td colspan="<?= $totalCols ?>" height="8"></td>
                                </tr>
        <?php endif; ?>
    <?php endforeach; ?>
<?php endif; ?>
                    </table>
                    </body>
                    </html>