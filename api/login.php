<?php
// ==============================================================================
// LOGIN - SPP Tapak Suci Galunggung
// UI: Clean Minimalist + Show/Hide Password & Username
// ==============================================================================
date_default_timezone_set('Asia/Jakarta');

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");
header("X-Content-Type-Options: nosniff");
header("X-Frame-Options: DENY");

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/google-sheets-client.php';

// Sudah login? redirect
$role = get_auth_role();
if ($role === 'admin') {
    redirect('index.php');
}
if ($role === 'wali') {
    $wid = get_wali_id();
    if ($wid) redirect('detail.php?no_siswa=' . urlencode($wid));
}

$csrf_token = ensure_csrf_token();
$error_message = '';
$active_tab = 'wali'; // default tab

// ---------------- ADMIN LOGIN ----------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'admin_login') {
    $active_tab = 'admin';
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        $error_message = 'Token keamanan tidak valid. Silakan coba lagi.';
    } else {
        $username = clean_raw($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';

        $admin_user = getenv('ADMIN_USER') ?: ($_ENV['ADMIN_USER'] ?? '');
        $admin_pass = getenv('ADMIN_PASS') ?: ($_ENV['ADMIN_PASS'] ?? '');

        // FAIL CLOSED: kalau env tidak diset, tolak semua login
        if (empty($admin_user) || empty($admin_pass)) {
            $error_message = 'Konfigurasi admin belum di-set. Hubungi pengelola sistem.';
        } elseif (hash_equals($admin_user, $username) && hash_equals($admin_pass, $password)) {
            set_auth_role('admin', 86400);
            set_secure_cookie('admin_login_time', (string)time(), 86400);
            rotate_csrf_token();
            redirect('index.php');
        } else {
            $error_message = 'Akses ditolak. Username atau Password salah!';
        }
    }
    $csrf_token = rotate_csrf_token();
}

// ---------------- WALI ACCESS ----------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'wali_access') {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        $error_message = 'Token keamanan tidak valid.';
    } else {
        $siswa_id = clean_raw($_POST['siswa_id'] ?? '');
        if (!empty($siswa_id)) {
            set_auth_role('wali', 3600);
            set_wali_id($siswa_id, 3600);
            rotate_csrf_token();
            redirect('detail.php?no_siswa=' . urlencode($siswa_id));
        }
    }
    $csrf_token = rotate_csrf_token();
}

// ---------------- WALI SEARCH ----------------
$search_results = [];
$search_keyword = '';
$has_searched = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'wali_search') {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        $error_message = 'Token keamanan tidak valid.';
    } else {
        $search_keyword = clean_raw($_POST['keyword'] ?? '');
        $has_searched = true;
        if (!empty($search_keyword)) {
            $siswa_raw = sheets_read('Master_siswa');
            if (!empty($siswa_raw)) {
                foreach ($siswa_raw as $index => $row) {
                    if ($index === 0 || empty($row[0])) continue;
                    $id_siswa = trim($row[0]);
                    $nama_siswa = isset($row[1]) ? trim($row[1]) : '-';
                    $status_siswa = isset($row[2]) ? trim($row[2]) : 'Aktif';
                    if ($status_siswa !== 'Aktif') continue;
                    if (stripos($id_siswa, $search_keyword) !== false || stripos($nama_siswa, $search_keyword) !== false) {
                        $search_results[] = ['id' => $id_siswa, 'nama' => $nama_siswa];
                    }
                }
            }
        }
    }
    $csrf_token = rotate_csrf_token();
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - SPP Tapak Suci Galunggung</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <link rel="icon" type="image/jpeg" href="assets/Logo_Tapak_Suci_Galunggung.jpeg">
    <style>
        :root { 
            --primary-dark: #7a0000; 
            --primary-light: #a00000; 
            --accent-gold: #FFD700; 
        }
        
        /* Background Clean Minimalist */
        body { 
            background-color: #f0f2f5; 
            background-image: radial-gradient(#d1d5db 1px, transparent 1px);
            background-size: 20px 20px;
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; 
            min-height: 100vh; 
            display: flex; 
            align-items: center; 
            justify-content: center; 
            padding: 20px; 
        }
        
        /* Card Elegan */
        .login-card { 
            background: #fff; 
            border-radius: 24px; 
            box-shadow: 0 12px 40px rgba(0, 0, 0, 0.08), 0 4px 12px rgba(0, 0, 0, 0.04); 
            overflow: hidden; 
            max-width: 480px; 
            width: 100%; 
            border: 2px solid var(--accent-gold); 
        }
        
        /* Header Card */
        .login-header { 
            background: linear-gradient(135deg, var(--primary-dark) 0%, var(--primary-light) 100%);
            padding: 2.5rem 2rem 2rem 2rem; 
            text-align: center; 
            color: #fff; 
            border-bottom: 4px solid var(--accent-gold);
        }
        
        .login-header img { 
            width: 80px; 
            height: 80px; 
            object-fit: cover; 
            border-radius: 50%; 
            border: 3px solid var(--accent-gold); 
            margin-bottom: 1rem; 
            box-shadow: 0 4px 10px rgba(0,0,0,0.2);
        }
        
        .login-header h2 { 
            margin: 0; 
            font-weight: 700; 
            text-transform: uppercase; 
            letter-spacing: 0.5px; 
            font-size: 1.5rem;
        }
        
        .login-header p { 
            margin: 0.5rem 0 0; 
            opacity: 0.9; 
            font-size: 0.85rem; 
        }
        
        .login-body { 
            padding: 2rem; 
        }
        
        .tab-section { 
            display: none; 
        }
        
        .tab-section.active { 
            display: block; 
        }
        
        .section-title { 
            font-size: 1.1rem; 
            font-weight: 700; 
            color: var(--primary-dark); 
            margin-bottom: 1.5rem; 
            display: flex; 
            align-items: center; 
            gap: 0.75rem; 
        }
        
        .form-label { 
            font-size: 0.875rem; 
            font-weight: 600; 
            color: #495057; 
            margin-bottom: 0.5rem; 
        }
        
        /* Style input digabung dengan ikon mata */
        .form-control { 
            border: 1.5px solid #dee2e6; 
            border-radius: 10px; 
            padding: 0.75rem 1rem; 
            font-size: 0.95rem; 
        }
        
        .form-control:focus { 
            border-color: var(--primary-dark); 
            box-shadow: 0 0 0 0.2rem rgba(139, 0, 0, 0.15); 
            z-index: 3;
        }

        .input-group-text {
            border: 1.5px solid #dee2e6;
            border-radius: 0 10px 10px 0;
            transition: all 0.2s;
        }

        .input-group:focus-within .input-group-text {
            border-color: var(--primary-dark);
            z-index: 3;
        }
        
        .btn-login { 
            background: var(--primary-dark); 
            border: none; 
            color: #fff; 
            font-weight: 600; 
            padding: 0.75rem; 
            border-radius: 10px; 
            width: 100%; 
            transition: all 0.3s;
        }
        
        .btn-login:hover { 
            background: var(--primary-light); 
            color: #fff; 
        }
        
        .btn-secondary-outline { 
            background: transparent; 
            border: 1.5px solid #dee2e6; 
            color: #6c757d; 
            font-weight: 600; 
            padding: 0.625rem 1rem; 
            border-radius: 10px; 
            width: 100%; 
            margin-top: 0.5rem; 
        }
        
        .btn-secondary-outline:hover { 
            background: #f8f9fa; 
            border-color: #adb5bd; 
        }
        
        .alert-custom { 
            border: none; 
            border-radius: 10px; 
            padding: 0.875rem 1rem; 
            margin-bottom: 1rem; 
            box-shadow: 0 2px 8px rgba(0,0,0,.05); 
        }
        
        .alert-danger-custom { 
            background: #f8d7da; 
            color: #842029; 
            border-left: 4px solid #dc3545; 
        }
        
        .switch-tab { 
            text-align: center; 
            margin-top: 1.5rem; 
            padding-top: 1rem; 
            border-top: 1px solid #e9ecef; 
        }
        
        .switch-tab a { 
            color: var(--primary-dark); 
            text-decoration: none; 
            font-weight: 600; 
            font-size: 0.9rem; 
        }
        
        .switch-tab a:hover { 
            text-decoration: underline; 
            color: var(--primary-light); 
        }
        
        .result-card { 
            border: 1px solid #e9ecef; 
            border-radius: 10px; 
            padding: 1rem; 
            background: #f8f9fa; 
            transition: all 0.2s;
        }
        
        .result-card:hover {
            border-color: var(--primary-dark);
            background: #fff;
        }

        @media (max-width: 576px) { 
            body { padding: 15px; } 
            .login-body { padding: 1.5rem; } 
        }
    </style>
</head>
<body>
    <div class="login-card">
        <div class="login-header">
            <img src="assets/Logo_Tapak_Suci_Galunggung.jpeg" alt="Logo">
            <h2>SPP Tapak Suci</h2>
            <p>Sistem Pencatatan Iuran Siswa</p>
        </div>

        <div class="login-body">
            <?php if (!empty($error_message)): ?>
                <div class="alert alert-danger-custom" role="alert">
                    <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($error_message); ?>
                </div>
            <?php endif; ?>

            <!-- Portal Wali -->
            <div id="waliPortal" class="tab-section <?= $active_tab === 'wali' ? 'active' : ''; ?>">
                <div class="section-title">
                    <i class="bi bi-person-circle text-primary"></i> Portal Orang Tua / Wali
                </div>

                <form method="POST" action="">
                    <input type="hidden" name="action" value="wali_search">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token); ?>">
                    <div class="mb-3">
                        <label class="form-label">Masukkan ID atau Nama Siswa</label>
                        <input type="text" name="keyword" class="form-control" placeholder="Contoh: 119 atau Budi" required autocomplete="off">
                    </div>
                    <div class="d-grid">
                        <button type="submit" class="btn btn-login"><i class="bi bi-search me-1"></i> Cari Siswa</button>
                    </div>
                </form>

                <?php if ($has_searched): ?>
                    <?php if (!empty($search_results)): ?>
                        <div class="section-title mt-4">
                            <i class="bi bi-check-circle text-success"></i> Hasil Pencarian
                        </div>
                        <div class="row g-2">
                            <?php foreach ($search_results as $siswa): ?>
                                <div class="col-12">
                                    <form method="POST" action="" class="result-card">
                                        <input type="hidden" name="action" value="wali_access">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token); ?>">
                                        <input type="hidden" name="siswa_id" value="<?= htmlspecialchars($siswa['id']); ?>">
                                        <button type="submit" class="btn btn-outline-primary w-100 text-start py-2 border-0">
                                            <div class="d-flex justify-content-between align-items-center">
                                                <span class="badge bg-secondary me-2">ID #<?= htmlspecialchars($siswa['id']); ?></span>
                                                <strong class="text-dark"><?= htmlspecialchars($siswa['nama']); ?></strong>
                                                <i class="bi bi-arrow-right ms-1"></i>
                                            </div>
                                        </button>
                                    </form>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="alert alert-light border border-dashed text-center text-muted py-3 mt-4" role="alert">
                            <i class="bi bi-person-x-fill fs-4 d-block mb-1 text-danger"></i>
                            Nama atau ID "<strong><?= htmlspecialchars($search_keyword); ?></strong>" tidak ditemukan atau siswa tidak aktif.
                        </div>
                    <?php endif; ?>
                <?php endif; ?>

                <div class="switch-tab">
                    <a href="#" id="btnShowAdmin"><i class="bi bi-shield-lock me-1"></i> Masuk sebagai Admin</a>
                </div>
            </div>

            <!-- Admin Login -->
            <div id="adminLoginForm" class="tab-section <?= $active_tab === 'admin' ? 'active' : ''; ?>">
                <div class="section-title">
                    <i class="bi bi-shield-lock-fill text-danger"></i> Mode Administrator
                </div>
                <form method="POST" action="">
                    <input type="hidden" name="action" value="admin_login">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token); ?>">
                    
                    <div class="mb-3">
                        <label class="form-label">Username Admin</label>
                        <div class="input-group">
                            <input type="text" name="username" id="adminUser" class="form-control border-end-0" placeholder="Username" required autocomplete="off">
                            <span class="input-group-text bg-white border-start-0" style="cursor: pointer;" id="toggleUser">
                                <i class="bi bi-eye-slash text-muted" id="iconUser"></i>
                            </span>
                        </div>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label">Password</label>
                        <div class="input-group">
                            <input type="password" name="password" id="adminPass" class="form-control border-end-0" placeholder="••••••••" required>
                            <span class="input-group-text bg-white border-start-0" style="cursor: pointer;" id="togglePass">
                                <i class="bi bi-eye-slash text-muted" id="iconPass"></i>
                            </span>
                        </div>
                    </div>
                    
                    <div class="d-grid gap-2">
                        <button type="submit" class="btn btn-login"><i class="bi bi-box-arrow-in-right me-1"></i> Masuk Sistem Utama</button>
                        <button type="button" id="btnCancelAdmin" class="btn btn-secondary-outline"><i class="bi bi-arrow-left me-1"></i> Kembali ke Pencarian</button>
                    </div>
                </form>

                <div class="switch-tab">
                    <a href="#" id="btnShowWali"><i class="bi bi-arrow-left me-1"></i> Kembali ke Pencarian Wali</a>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Tabs Navigation
        const waliPortal = document.getElementById('waliPortal');
        const adminLoginForm = document.getElementById('adminLoginForm');
        
        function showTab(tab) {
            if (tab === 'admin') { waliPortal.classList.remove('active'); adminLoginForm.classList.add('active'); }
            else { adminLoginForm.classList.remove('active'); waliPortal.classList.add('active'); }
        }
        
        document.getElementById('btnShowAdmin')?.addEventListener('click', e => { e.preventDefault(); showTab('admin'); });
        document.getElementById('btnShowWali')?.addEventListener('click', e => { e.preventDefault(); showTab('wali'); });
        document.getElementById('btnCancelAdmin')?.addEventListener('click', () => showTab('wali'));

        // Fitur Intip Username & Password (Show/Hide)
        const toggleUser = document.getElementById('toggleUser');
        const togglePass = document.getElementById('togglePass');
        const adminUser = document.getElementById('adminUser');
        const adminPass = document.getElementById('adminPass');
        const iconUser = document.getElementById('iconUser');
        const iconPass = document.getElementById('iconPass');

        if (toggleUser) {
            toggleUser.addEventListener('click', function() {
                if (adminUser.type === 'text') {
                    adminUser.type = 'password';
                    iconUser.classList.remove('bi-eye');
                    iconUser.classList.add('bi-eye-slash');
                } else {
                    adminUser.type = 'text';
                    iconUser.classList.remove('bi-eye-slash');
                    iconUser.classList.add('bi-eye');
                }
            });
        }

        if (togglePass) {
            togglePass.addEventListener('click', function() {
                if (adminPass.type === 'password') {
                    adminPass.type = 'text';
                    iconPass.classList.remove('bi-eye-slash');
                    iconPass.classList.add('bi-eye');
                } else {
                    adminPass.type = 'password';
                    iconPass.classList.remove('bi-eye');
                    iconPass.classList.add('bi-eye-slash');
                }
            });
        }
    </script>
</body>
</html>