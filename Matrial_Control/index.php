<?php
session_start();
require 'koneksi.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$user_username = $_SESSION['username'] ?? '';
$user_nama = $_SESSION['nama_lengkap'] ?? 'User';
$user_role = strtolower(trim($_SESSION['role'] ?? 'viewer'));
$user_gudang = $_SESSION['id_gudang'] ?? 'PROBOLINGGO';

$is_admin = in_array($user_role, ['admin', 'superadmin', 'super admin', 'administrator', 'kepala_gudang_pusat']);
$is_kagud = in_array($user_role, ['kepala_gudang', 'kepala gudang', 'kagud']);
$can_input_trx = ($user_role !== 'viewer');
?>
<!DOCTYPE html>
<html lang="id">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
        <title>Material Control & Warehouse</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
        <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
        <style>
            :root {
                --sidebar-width: 245px;
                --sidebar-bg: #0f172a;
                --bg-body: #f4f6f9;
            }
            body {
                background-color: var(--bg-body);
                font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
                font-size: 0.9rem;
                color: #1e293b;
            }

            /* Pengunci Warna Sidebar & Navbar (Desktop & Mobile Offcanvas) */
            .sidebar-wrapper,
            .sidebar-wrapper.offcanvas-md,
            .mobile-topbar {
                --bs-offcanvas-bg: var(--sidebar-bg) !important;
                --bs-body-bg: var(--sidebar-bg) !important;
                background-color: var(--sidebar-bg) !important;
                color: #ffffff !important;
            }

            /* Sidebar Desktop */
            @media (min-width: 768px) {
                .sidebar-wrapper {
                    width: var(--sidebar-width);
                    position: fixed;
                    top: 0;
                    bottom: 0;
                    left: 0;
                    z-index: 1030;
                    overflow-y: auto;
                }
                .main-wrapper {
                    margin-left: var(--sidebar-width);
                    min-height: 100vh;
                }
                .mobile-topbar {
                    display: none !important;
                }
            }

            /* Sidebar Mobile (Offcanvas) */
            @media (max-width: 767.98px) {
                .sidebar-wrapper.offcanvas-md {
                    width: 260px;
                }
                .main-wrapper {
                    margin-left: 0;
                    padding-top: 56px;
                }
            }

            .nav-sidebar .nav-link {
                color: #cbd5e1 !important;
                border-radius: 8px;
                padding: 0.55rem 0.85rem;
                margin-bottom: 3px;
                font-size: 0.86rem;
                display: flex;
                align-items: center;
                gap: 10px;
                transition: all 0.15s ease;
            }
            .nav-sidebar .nav-link:hover,
            .nav-sidebar .nav-link.active {
                background-color: #2563eb !important;
                color: #ffffff !important;
                font-weight: 600;
            }
            .nav-section-title {
                font-size: 0.68rem;
                text-transform: uppercase;
                letter-spacing: 0.06em;
                color: #94a3b8;
                padding: 0.65rem 0.85rem 0.25rem;
                font-weight: 700;
            }

            /* Card & Preview */
            .card {
                border-radius: 12px;
            }
            .gudang-card {
                cursor: pointer;
                transition: transform 0.15s ease, box-shadow 0.15s ease;
            }
            .gudang-card:hover {
                transform: translateY(-2px);
                box-shadow: 0 .35rem .9rem rgba(0,0,0,.08) !important;
            }
            .ttd-preview-box {
                height: 85px;
                border: 1px dashed #cbd5e1;
                border-radius: 8px;
                background: #fff;
                display: flex;
                align-items: center;
                justify-content: center;
                overflow: hidden;
            }
            .ttd-preview-box img {
                max-height: 75px;
                max-width: 100%;
            }

            /* Tampilan Minimalis Khusus Layar HP (< 768px) */
            @media (max-width: 767.98px) {
                body {
                    font-size: 0.82rem;
                }
                #main-content {
                    padding: 0.75rem !important;
                }
                h4, .h4 {
                    font-size: 1.05rem !important;
                }
                h5, .h5 {
                    font-size: 0.95rem !important;
                }
                h6, .h6 {
                    font-size: 0.86rem !important;
                }
                .card-header {
                    padding: 0.6rem 0.75rem !important;
                }
                .card-body {
                    padding: 0.75rem !important;
                }
                .table {
                    font-size: 0.76rem !important;
                }
                .table > :not(caption) > * > * {
                    padding: 0.42rem 0.5rem !important;
                }
                .form-control, .form-select {
                    font-size: 0.82rem !important;
                    padding: 0.38rem 0.6rem !important;
                }
                .btn-sm {
                    font-size: 0.75rem !important;
                    padding: 0.28rem 0.55rem !important;
                }
                .badge {
                    font-size: 0.68rem !important;
                }
                .alert {
                    padding: 0.65rem 0.75rem !important;
                    font-size: 0.78rem !important;
                }
                .modal-dialog {
                    margin: 0.5rem !important;
                }
            }
        </style>
    </head>
    <body>

        <!-- Topbar Minimalis Mobile -->
        <nav class="navbar navbar-dark fixed-top mobile-topbar px-2 py-1 shadow-sm" data-bs-theme="dark" style="height: 52px; background-color: #0f172a !important;">
            <div class="container-fluid px-1">
                <button class="btn btn-outline-light btn-sm border-0" type="button" data-bs-toggle="offcanvas" data-bs-target="#sidebarMenu">
                    <i class="bi bi-list fs-5"></i>
                </button>
                <span class="navbar-brand mb-0 h6 fw-bold text-truncate text-white" style="max-width: 62%;">
                    <i class="bi bi-boxes text-primary me-1"></i>Material Control
                </span>
                <span class="badge bg-primary text-uppercase"><?= htmlspecialchars($user_gudang) ?></span>
            </div>
        </nav>

        <!-- Sidebar (Fixed di Desktop, Offcanvas Slide di HP) -->
        <aside class="offcanvas-md offcanvas-start sidebar-wrapper p-3 d-flex flex-column" data-bs-theme="dark" style="--bs-offcanvas-bg: #0f172a; background-color: #0f172a !important; color: #ffffff !important;" tabindex="-1" id="sidebarMenu">
            <div class="d-flex justify-content-between align-items-center border-bottom border-secondary pb-2 mb-2">
                <div style="cursor: pointer;" onclick="loadMenu('akun_saya')" title="Klik untuk ubah username, nama & password">
                    <div class="fw-bold fs-6 text-white"><i class="bi bi-boxes text-primary me-2"></i>Material Control</div>
                    <small class="text-light opacity-75 d-block" style="font-size: 0.72rem;">
                        <span id="sidebar-user-nama"><?= htmlspecialchars($user_nama) ?></span>
                        (<span id="sidebar-user-username">@<?= htmlspecialchars($user_username ?: $user_role) ?></span>)
                    </small>
                    <span class="badge bg-primary mt-1" style="font-size: 0.64rem;"><?= strtoupper(htmlspecialchars($user_role)) ?></span>
                </div>
                <button type="button" class="btn-close btn-close-white d-md-none" data-bs-dismiss="offcanvas" data-bs-target="#sidebarMenu"></button>
            </div>

            <ul class="nav flex-column nav-sidebar flex-grow-1">
                <li class="nav-section-title">Utama</li>
                <li class="nav-item">
                    <a href="#" class="nav-link active" data-menu="dashboard" onclick="loadMenu('dashboard', this); return false;">
                        <i class="bi bi-speedometer2"></i> Stok & Antrean TTD
                    </a>
                </li>
                <li class="nav-item">
                    <a href="#" class="nav-link" data-menu="profil_pemakai" onclick="loadMenu('profil_pemakai', this); return false;">
                        <i class="bi bi-person-badge"></i> Master Profil Mandor
                    </a>
                </li>

                <?php if ($can_input_trx): ?>
                    <li class="nav-section-title">Input Transaksi</li>
                    <li class="nav-item">
                        <a href="#" class="nav-link" data-menu="input_masuk" onclick="loadMenu('input_masuk', this); return false;">
                            <i class="bi bi-box-arrow-in-down text-success"></i> Barang Masuk
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="#" class="nav-link" data-menu="input_keluar" onclick="loadMenu('input_keluar', this); return false;">
                            <i class="bi bi-box-arrow-up text-warning"></i> Barang Keluar
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="#" class="nav-link" data-menu="bast" onclick="loadMenu('bast', this); return false;">
                            <i class="bi bi-file-earmark-check text-warning"></i> BAST / Peminjaman
                        </a>
                    </li>
                <?php endif; ?>

                <li class="nav-section-title">Riwayat & Laporan</li>
                <li class="nav-item">
                    <a href="#" class="nav-link" data-menu="histori_masuk" onclick="loadMenu('histori_masuk', this); return false;">
                        <i class="bi bi-journal-arrow-down"></i> Histori Masuk
                    </a>
                </li>
                <li class="nav-item">
                    <a href="#" class="nav-link" data-menu="histori_keluar" onclick="loadMenu('histori_keluar', this); return false;">
                        <i class="bi bi-journal-arrow-up"></i> Histori Keluar
                    </a>
                </li>
                <li class="nav-item">
                    <a href="#" class="nav-link" data-menu="histori_return" onclick="loadMenu('histori_return', this); return false;">
                        <i class="bi bi-arrow-return-left"></i> Histori Retur
                    </a>
                </li>
                <li class="nav-item">
                    <a href="#" class="nav-link" data-menu="histori_bast" onclick="loadMenu('histori_bast', this); return false;">
                        <i class="bi bi-file-earmark-ruled text-warning"></i> Riwayat BAST
                    </a>
                </li>

                <li class="nav-section-title">Pengaturan & Audit</li>
                <li class="nav-item">
                    <a href="#" class="nav-link" data-menu="akun_saya" onclick="loadMenu('akun_saya', this); return false;">
                        <i class="bi bi-person-gear text-info"></i> Akun Saya (Username & Sandi)
                    </a>
                </li>
                <li class="nav-item">
                    <a href="#" class="nav-link" data-menu="audit_log" onclick="loadMenu('audit_log', this); return false;">
                        <i class="bi bi-clock-history text-primary"></i> Audit Log Aktivitas
                    </a>
                </li>
                <?php if ($is_admin || $is_kagud): ?>
                    <li class="nav-item">
                        <a href="#" class="nav-link" data-menu="audit_material" onclick="loadMenu('audit_material', this); return false;">
                            <i class="bi bi-shield-lock-fill text-warning"></i> Audit & Kunci Gudang
                        </a>
                    </li>
                <?php endif; ?>
                <?php if ($is_admin): ?>
                    <li class="nav-item">
                        <a href="#" class="nav-link" data-menu="kelola_user" onclick="loadMenu('kelola_user', this); return false;">
                            <i class="bi bi-people"></i> Kelola User & Gudang
                        </a>
                    </li>
                <?php endif; ?>
            </ul>

            <div class="border-top border-secondary pt-2 mt-2">
                <a href="logout.php" class="btn btn-outline-danger btn-sm w-100">
                    <i class="bi bi-box-arrow-right me-1"></i> Keluar
                </a>
            </div>
        </aside>

        <!-- Konten Utama -->
        <main class="main-wrapper">
            <div id="main-content" class="container-fluid p-3 p-md-4">
                <div class="text-center py-5 text-muted">
                    <div class="spinner-border spinner-border-sm text-primary me-2"></div> Memuat data...
                </div>
            </div>
        </main>

        <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
        <script>
            let currentMenu = 'dashboard';
            let currentParams = '';

            function closeMobileSidebar() {
                const sidebarEl = document.getElementById('sidebarMenu');
                if (sidebarEl && window.innerWidth < 768) {
                    const instance = bootstrap.Offcanvas.getInstance(sidebarEl);
                    if (instance) {
                        instance.hide();
                    }
                }
            }

            function loadMenu(action, el = null, extraParams = '') {
                const baseAction = action.split('&')[0];
                currentMenu = action;
                currentParams = extraParams;

                // Sinkronkan highlight menu aktif di sidebar
                document.querySelectorAll('.nav-sidebar .nav-link').forEach(link => link.classList.remove('active'));
                if (el) {
                    el.classList.add('active');
                } else {
                    const matchedLink = document.querySelector('.nav-sidebar .nav-link[data-menu="' + baseAction + '"]');
                    if (matchedLink) {
                        matchedLink.classList.add('active');
                    }
                }
                closeMobileSidebar();

                const container = document.getElementById('main-content');
                container.innerHTML = '<div class="text-center py-5 text-muted"><div class="spinner-border spinner-border-sm text-primary me-2"></div>Memuat...</div>';

                const url = 'ajax_handler.php?action=' + encodeURIComponent(baseAction)
                    + (action.includes('&') ? '&' + action.substring(action.indexOf('&') + 1) : '')
                    + (extraParams ? '&' + extraParams : '');

                fetch(url)
                    .then(res => {
                        if (res.status === 401) {
                            window.location.href = 'login.php';
                        }
                        return res.text();
                    })
                    .then(html => {
                        container.innerHTML = html;
                        container.querySelectorAll('script').forEach(oldScript => {
                            const newScript = document.createElement('script');
                            newScript.textContent = oldScript.textContent;
                            document.body.appendChild(newScript);
                            oldScript.remove();
                        });
                    })
                    .catch(err => {
                        container.innerHTML = '<div class="alert alert-danger">Gagal memuat halaman: ' + err + '</div>';
                    });
            }

            function submitForm(form, action) {
                const btn = form.querySelector('button[type="submit"]');
                const origText = btn ? btn.innerHTML : '';
                if (btn) {
                    btn.disabled = true;
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Menyimpan...';
                }

                const formData = new FormData(form);
                fetch('ajax_handler.php?action=' + encodeURIComponent(action), {
                    method: 'POST',
                    body: formData
                })
                    .then(res => res.text())
                    .then(resp => {
                        const resTrim = resp.trim();
                        document.querySelectorAll('.modal.show').forEach(m => {
                            const inst = bootstrap.Modal.getInstance(m);
                            if (inst) {
                                inst.hide();
                            }
                        });

                        if (resTrim === 'OK') {
                            loadMenu(currentMenu, null, currentParams);
                        } else if (resTrim.startsWith('OK_AKUN|')) {
                            const parts = resTrim.split('|');
                            const newName = parts[1] || '';
                            const newUser = parts[2] || '';
                            const sideNama = document.getElementById('sidebar-user-nama');
                            const sideUser = document.getElementById('sidebar-user-username');
                            if (sideNama && newName) sideNama.textContent = newName;
                            if (sideUser && newUser) sideUser.textContent = '@' + newUser;
                            alert('Profil & Username akun berhasil diperbarui.');
                            loadMenu('akun_saya');
                        } else if (resTrim.startsWith('OK|')) {
                            const parts = resTrim.split('|');
                            if (parts[2]) {
                                detailTrx(parts[1], parts[2]);
                            } else {
                                loadMenu(parts[1]);
                            }
                        } else {
                            alert(resTrim);
                            if (btn) {
                                btn.disabled = false;
                                btn.innerHTML = origText;
                            }
                        }
                    })
                    .catch(err => {
                        alert('Terjadi kesalahan jaringan: ' + err);
                        if (btn) {
                            btn.disabled = false;
                            btn.innerHTML = origText;
                        }
                    });

                return false;
            }

            function detailTrx(action, kodeTrx) {
                loadMenu(action, null, 'kode_trx=' + encodeURIComponent(kodeTrx));
            }

            function deleteTrx(action, kodeTrx, gudang) {
                if (!confirm('Hapus transaksi ' + kodeTrx + '? Stok akan dikembalikan otomatis.')) return;
                fetch('ajax_handler.php?action=' + encodeURIComponent(action) + '&kode_trx=' + encodeURIComponent(kodeTrx))
                    .then(r => r.text())
                    .then(res => {
                        if (res.trim() === 'OK') loadMenu(currentMenu, null, currentParams);
                        else alert(res);
                    });
            }

            function deleteMaterial(id) {
                if (!confirm('Hapus master material ini?')) return;
                fetch('ajax_handler.php?action=delete_material&id=' + id)
                    .then(r => r.text())
                    .then(res => {
                        if (res.trim() === 'OK') loadMenu('dashboard', null, currentParams);
                        else alert(res);
                    });
            }

            function deleteProfil(id) {
                if (!confirm('Hapus profil mandor/subcon ini?')) return;
                fetch('ajax_handler.php?action=delete_profil&id=' + id)
                    .then(r => r.text())
                    .then(res => {
                        if (res.trim() === 'OK') loadMenu('profil_pemakai', null, currentParams);
                        else alert(res);
                    });
            }

            function deleteUser(id) {
                if (!confirm('Hapus akun user ini?')) return;
                fetch('ajax_handler.php?action=delete_user&id=' + id)
                    .then(r => r.text())
                    .then(res => {
                        if (res.trim() === 'OK') loadMenu('kelola_user');
                        else alert(res);
                    });
            }

            function openEditUserModal(btn) {
                const id = btn.getAttribute('data-id') || '';
                const nama = btn.getAttribute('data-nama') || '';
                const user = btn.getAttribute('data-username') || '';
                const role = btn.getAttribute('data-role') || 'operator';
                const gudang = btn.getAttribute('data-gudang') || 'PROBOLINGGO';

                document.getElementById('edit_user_id').value = id;
                document.getElementById('edit_user_nama').value = nama;
                document.getElementById('edit_user_username').value = user;
                document.getElementById('edit_user_password').value = '';
                document.getElementById('edit_user_role').value = role;

                const singleInp = document.getElementById('input-gudang-single-edit');
                const multiInp = document.getElementById('input-gudang-multi-edit');
                if (singleInp) singleInp.value = gudang.split(',')[0].trim() || 'PROBOLINGGO';
                if (multiInp) multiInp.value = gudang;

                toggleGudangRole(role, 'edit');

                const modalEl = document.getElementById('modalEditUser');
                if (modalEl) {
                    const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
                    modal.show();
                }
            }

            function toggleAuditLock(gudang, lockState, keterangan = '') {
                const msg = lockState == 1
                    ? 'Kunci transaksi untuk ' + (gudang === 'ALL' ? 'SEMUA GUDANG' : 'Gudang ' + gudang) + ' selama Audit Material HO Onsite?'
                    : 'Buka kembali kunci transaksi untuk ' + (gudang === 'ALL' ? 'SEMUA GUDANG' : 'Gudang ' + gudang) + '?';
                if (!confirm(msg)) return;

                const fd = new FormData();
                fd.append('id_gudang', gudang);
                fd.append('is_locked', lockState);
                fd.append('keterangan', keterangan);

                fetch('ajax_handler.php?action=toggle_audit_lock', {
                    method: 'POST',
                    body: fd
                })
                    .then(r => r.text())
                    .then(res => {
                        if (res.trim() === 'OK') loadMenu('audit_material', null, currentParams);
                        else alert(res);
                    });
            }

            function addRow() {
                const container = document.getElementById('dynamic-items');
                if (!container) return;
                const firstRow = container.querySelector('.item-row');
                if (!firstRow) return;

                const clone = firstRow.cloneNode(true);
                clone.querySelectorAll('select').forEach(s => s.value = '');
                clone.querySelectorAll('input').forEach(i => i.value = '');

                const delBtn = clone.querySelector('button');
                if (delBtn) {
                    delBtn.classList.remove('disabled');
                    delBtn.onclick = function () {
                        clone.remove();
                    };
                }
                container.appendChild(clone);

                if (typeof updateFormByGudang === 'function') {
                    updateFormByGudang();
                }
            }

            function toggleGantiTTD() {
                const box = document.getElementById('box-upload-ttd');
                if (box) box.classList.toggle('d-none');
            }

            function previewUploadTTD(input) {
                const preview = document.getElementById('ttd-preview-container');
                if (!preview || !input.files || !input.files[0]) return;
                const reader = new FileReader();
                reader.onload = e => {
                    preview.innerHTML = '<img src="' + e.target.result + '" alt="Preview TTD">';
                };
                reader.readAsDataURL(input.files[0]);
            }

            function toggleGudangRole(role, mode) {
                const singleBox = document.getElementById('box-gudang-single-' + mode);
                const multiBox = document.getElementById('box-gudang-multi-' + mode);
                const singleInp = document.getElementById('input-gudang-single-' + mode);
                const isMulti = ['korlap', 'rpm', 'pm', 'admin', 'kepala_gudang'].includes(role);
                if (singleBox && multiBox) {
                    singleBox.classList.toggle('d-none', isMulti);
                    multiBox.classList.toggle('d-none', !isMulti);
                    if (singleInp) singleInp.required = !isMulti;
                }
            }

            document.addEventListener('DOMContentLoaded', () => {
                loadMenu('dashboard');
            });
        </script>
    </body>
</html>