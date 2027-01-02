<?php
// ==============================================================================
// INDEX.PHP - Dashboard Admin SPP Tapak Suci Galunggung (FIX TAHUN & DROPDOWN)
// ==============================================================================
date_default_timezone_set('Asia/Jakarta');

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");
header("X-Content-Type-Options: nosniff");
header("X-Frame-Options: DENY");

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/google-sheets-client.php';

require_admin();

$csrf_token = ensure_csrf_token();
$message = get_flash();

$list_bulan = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
$bulan_angka = (int)date('m');
$bulan_default = $list_bulan[$bulan_angka - 1];

$bulan_pilihan = clean_raw($_GET['filter_bulan'] ?? $bulan_default);
if (!in_array($bulan_pilihan, $list_bulan, true)) {
    $bulan_pilihan = $bulan_default;
}

// ==============================================================================
// TENTUKAN TAHUN AKTIF & DAFTAR TAHUN DARI DATA TRANSAKSI
// ==============================================================================
$sheets_read_error = false;
try {
    $transaksi_raw = sheets_read('Transaksi_luran');
} catch (Throwable $e) {
    error_log('Dashboard: gagal membaca Transaksi_luran: ' . $e);
    $transaksi_raw = [];
    $sheets_read_error = true;
    $message = 'Data Google Sheets sementara tidak dapat dimuat. Silakan coba beberapa saat lagi.';
}

$daftar_tahun = [];
if (!empty($transaksi_raw)) {
    foreach ($transaksi_raw as $i => $col) {
        if ($i === 0 || empty($col[0])) continue;
        $thn = trim($col[2] ?? '');
        if ($thn !== '' && ctype_digit((string)$thn)) {
            $daftar_tahun[(int)$thn] = true;
        }
    }
}
$daftar_tahun = array_keys($daftar_tahun);
rsort($daftar_tahun); // urutkan dari tahun terbaru

$tahun_sekarang = (int)date('Y');
$tahun_terbesar_data = !empty($daftar_tahun) ? $daftar_tahun[0] : $tahun_sekarang;

// Prioritas: GET filter_tahun -> tahun terbesar yang ada data -> tahun sekarang
$tahun_pilihan_raw = clean_raw($_GET['filter_tahun'] ?? '');
if ($tahun_pilihan_raw !== '' && ctype_digit((string)$tahun_pilihan_raw)) {
    $tahun_aktif = (int)$tahun_pilihan_raw;
} else {
    $tahun_aktif = $tahun_terbesar_data;
}

if (!in_array($tahun_aktif, $daftar_tahun, true) && $tahun_aktif !== $tahun_sekarang) {
    $tahun_aktif = $tahun_terbesar_data;
}
if (empty($daftar_tahun)) {
    $daftar_tahun = [$tahun_aktif];
}

// ==============================================================================
// POST HANDLERS
// ==============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($sheets_read_error) {
        set_flash('Permintaan tidak diproses karena data Google Sheets gagal dimuat.');
        redirect('index.php');
    }

    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        set_flash('Token keamanan tidak valid. Permintaan ditolak.');
        redirect('index.php?filter_bulan=' . urlencode($bulan_pilihan) . '&filter_tahun=' . urlencode((string)$tahun_aktif));
    }

    try {
    $action = $_POST['action'] ?? '';

    // ---------- TAMBAH SISWA ----------
    if ($action === 'add_siswa') {
        $nama_siswa = clean_raw($_POST['nama_siswa'] ?? '');
        if (!empty($nama_siswa)) {
            $siswa_raw = sheets_read('Master_siswa');
            $maxId = 0;
            if (!empty($siswa_raw)) {
                foreach ($siswa_raw as $i => $row) {
                    if ($i === 0 || empty($row[0])) continue;
                    $idVal = (int)trim($row[0]);
                    if ($idVal > $maxId) $maxId = $idVal;
                }
            }
            $no_urut_baru = $maxId + 1;
            $tanggal_daftar = date('Y-m-d H:i:s');
            sheets_append('Master_siswa', [$no_urut_baru, $nama_siswa, 'Aktif', $tanggal_daftar]);
            set_flash("Siswa baru '$nama_siswa' berhasil ditambahkan dengan ID #$no_urut_baru!");
        }
        rotate_csrf_token();
        redirect('index.php?filter_bulan=' . urlencode($bulan_pilihan) . '&filter_tahun=' . urlencode((string)$tahun_aktif));
    }

    // ---------- EDIT SISWA ----------
    if ($action === 'edit_siswa') {
        $old_id = clean_raw($_POST['old_id'] ?? '');
        $new_nama = clean_raw($_POST['nama_siswa'] ?? '');
        $new_status = clean_raw($_POST['status_siswa'] ?? 'Aktif');
        if (!empty($old_id) && !empty($new_nama)) {
            $siswa_raw = sheets_read('Master_siswa');
            $updated = false;
            if (!empty($siswa_raw)) {
                foreach ($siswa_raw as $i => $row) {
                    if ($i === 0 || empty($row[0])) continue;
                    if (trim($row[0]) === $old_id) {
                        $fullRow = [
                            trim($row[0]),
                            $new_nama,
                            in_array($new_status, ['Aktif','Nonaktif','Arsip'], true) ? $new_status : 'Aktif',
                            trim($row[3] ?? date('Y-m-d H:i:s'))
                        ];
                        while (count($fullRow) < 4) $fullRow[] = '';
                        sheets_append('Master_siswa', $fullRow, 'update', $old_id);
                        $updated = true;
                        break;
                    }
                }
            }
            set_flash($updated ? "Biodata siswa ID #$old_id berhasil diperbarui!" : 'Siswa tidak ditemukan.');
        }
        rotate_csrf_token();
        redirect('index.php?filter_bulan=' . urlencode($bulan_pilihan) . '&filter_tahun=' . urlencode((string)$tahun_aktif));
    }

    // ---------- ARSIPKAN SISWA ----------
    if ($action === 'delete_siswa') {
        $id_arsip = clean_raw($_POST['no_siswa'] ?? '');
        if (!empty($id_arsip)) {
            $siswa_raw = sheets_read('Master_siswa');
            $archived = false;
            if (!empty($siswa_raw)) {
                foreach ($siswa_raw as $i => $row) {
                    if ($i === 0 || empty($row[0])) continue;
                    if (trim($row[0]) === $id_arsip) {
                        $fullRow = [
                            trim($row[0]),
                            trim($row[1] ?? '-'),
                            'Arsip',
                            trim($row[3] ?? date('Y-m-d H:i:s'))
                        ];
                        while (count($fullRow) < 4) $fullRow[] = '';
                        sheets_append('Master_siswa', $fullRow, 'update', $id_arsip);
                        $archived = true;
                        break;
                    }
                }
            }
            set_flash($archived
                ? "Siswa ID #$id_arsip diarsipkan (status Arsip). ID tidak dipakai ulang & riwayat transaksi tetap aman."
                : "Siswa ID #$id_arsip tidak ditemukan."
            );
        }
        rotate_csrf_token();
        redirect('index.php?filter_bulan=' . urlencode($bulan_pilihan) . '&filter_tahun=' . urlencode((string)$tahun_aktif));
    }

    // ---------- BAYAR MULTI BULAN ----------
    if ($action === 'bayar_multi_bulan') {
        $id_siswa = clean_raw($_POST['siswa_id'] ?? $_POST['no_siswa'] ?? '');
        $metode = strtoupper(clean_raw($_POST['metode'] ?? 'TUNAI'));
        if (!in_array($metode, ['QRIS', 'TUNAI'], true)) {
            $metode = 'TUNAI';
        }

        $raw_bulan = $_POST['bulan'] ?? [];
        $bulan_terpilih = [];
        if (is_array($raw_bulan)) {
            foreach ($raw_bulan as $v) {
                if (is_string($v) && in_array(trim($v), $list_bulan, true)) {
                    $bulan_terpilih[] = trim($v);
                }
            }
        }
        $bulan_terpilih = array_values(array_unique($bulan_terpilih));

        $nominal_per_bulan = $_POST['nominal_per_bulan'] ?? [];
        $nominal_default = 40000;
        $timestamp = date('Y-m-d H:i:s');

        $fileUrl = '';
        if (isset($_FILES['bukti_admin']) && $_FILES['bukti_admin']['error'] === UPLOAD_ERR_OK) {
            $file = $_FILES['bukti_admin'];
            $fileExt = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

            if ($file['size'] <= 1 * 1024 * 1024) {
                $fileName = 'bukti_admin_' . $id_siswa . '_' . date('YmdHis') . '.' . $fileExt;
                $uploadResult = sheets_upload_file_to_drive($file['tmp_name'], $fileName, $file['type']);
                if (!empty($uploadResult['fileUrl'])) {
                    $fileUrl = $uploadResult['fileUrl'];
                }
            } else {
                set_flash('Gagal: Ukuran file bukti maksimal 1MB. Silakan kompres terlebih dahulu.');
                rotate_csrf_token();
                redirect('index.php?filter_bulan=' . urlencode($bulan_pilihan) . '&filter_tahun=' . urlencode((string)$tahun_aktif));
            }
        }

        if (!empty($id_siswa) && !empty($bulan_terpilih)) {
            $existing = [];
            $tx_raw = sheets_read('Transaksi_luran');
            if (!empty($tx_raw)) {
                foreach ($tx_raw as $i => $col) {
                    if ($i === 0 || empty($col[0])) continue;
                    if (trim($col[0]) === $id_siswa && trim($col[2] ?? '') == $tahun_aktif) {
                        $existing[trim($col[1] ?? '')] = true;
                    }
                }
            }

            $disimpan = 0;
            $dilewati = 0;
            $sum_valid = 0;

            foreach ($bulan_terpilih as $idxBln => $bln) {
                if (!in_array($bln, $list_bulan, true)) continue;
                if (isset($existing[$bln])) {
                    $dilewati++;
                    continue;
                }

                $nom = $nominal_default;
                if (is_array($nominal_per_bulan) && isset($nominal_per_bulan[$bln])) {
                    $nom_input = (int)$nominal_per_bulan[$bln];
                    if ($nom_input > 0) {
                        $nom = $nom_input;
                    }
                } elseif (!is_array($nominal_per_bulan) && (int)$nominal_per_bulan > 0) {
                    $nom = (int)$nominal_per_bulan;
                }

                sheets_append('Transaksi_luran', [$id_siswa, $bln, $tahun_aktif, $nom, $timestamp, $metode, $fileUrl]);
                $disimpan++;
                $sum_valid += $nom;
            }

            if ($disimpan > 0) {
                $msg = "Pembayaran $disimpan bulan untuk siswa #$id_siswa ($metode) berhasil dicatat. Total: Rp " . number_format($sum_valid, 0, ',', '.');
                if ($dilewati > 0) $msg .= " ($dilewati bulan dilewati karena sudah lunas)";
                set_flash($msg);
            } else {
                $msg = 'Tidak ada bulan valid yang disimpan.';
                if ($dilewati > 0) $msg .= " ($dilewati bulan sudah lunas)";
                set_flash($msg);
            }
        } else {
            set_flash('Pilih minimal satu bulan dan masukkan nominal yang valid.');
        }

        rotate_csrf_token();
        redirect('index.php?filter_bulan=' . urlencode($bulan_pilihan) . '&filter_tahun=' . urlencode((string)$tahun_aktif));
    }

    rotate_csrf_token();
    redirect('index.php?filter_bulan=' . urlencode($bulan_pilihan) . '&filter_tahun=' . urlencode((string)$tahun_aktif));
    } catch (Throwable $e) {
        error_log('Dashboard: operasi Google Sheets gagal: ' . $e);
        set_flash('Permintaan gagal diproses karena ada masalah saat mengakses Google Sheets. Silakan coba lagi.');
        redirect('index.php?filter_bulan=' . urlencode($bulan_pilihan) . '&filter_tahun=' . urlencode((string)$tahun_aktif));
    }
}

// ==============================================================================
// BACA DATA SISWA
// ==============================================================================
try {
    $siswa_raw = sheets_read('Master_siswa');
} catch (Throwable $e) {
    error_log('Dashboard: gagal membaca Master_siswa: ' . $e);
    $siswa_raw = [];
    $message = 'Data Google Sheets sementara tidak dapat dimuat. Silakan coba beberapa saat lagi.';
}

$siswa_map = [];
$list_siswa = [];
if (!empty($siswa_raw)) {
    foreach ($siswa_raw as $index => $row) {
        if ($index === 0 || empty($row[0])) continue;
        $idVal = trim($row[0]);
        $namaVal = trim($row[1] ?? '-');
        $statusVal = trim($row[2] ?? 'Aktif');
        $siswa_map[$idVal] = ['nama' => $namaVal, 'status' => $statusVal];
        if ($statusVal === 'Aktif') {
            $list_siswa[] = ['id' => $idVal, 'nama' => $namaVal, 'status' => $statusVal];
        }
    }
    usort($list_siswa, fn($a, $b) => (int)$a['id'] - (int)$b['id']);
}

// ==============================================================================
// BANGUN PAYMENT MATRIX UNTUK TAHUN AKTIF
// ==============================================================================
$payment_matrix = [];
$total_kas_semua = 0;
$rekap_bulan_pilihan = [
    'total_uang' => 0, 'total_lunas' => 0,
    '40k' => 0, '50k' => 0, '60k' => 0,
    'qris' => 0, 'tunai' => 0
];

if (!empty($transaksi_raw)) {
    foreach ($transaksi_raw as $index => $col) {
        if ($index === 0 || empty($col[0])) continue;
        $s_id = trim($col[0]);
        $bln  = trim($col[1] ?? '');
        $thn  = trim($col[2] ?? '');
        $nom  = (int)trim($col[3] ?? 0);
        $waktu = trim($col[4] ?? '-');
        $metode = strtoupper(trim($col[5] ?? 'TUNAI'));
        if ($metode === '') $metode = 'TUNAI';

        if ($thn == $tahun_aktif) {
            $bln_lower = strtolower(trim($bln));
            $bln_standar = $bln;

            if (is_numeric($bln)) {
                $bln_standar = $list_bulan[(int)$bln - 1] ?? $bln;
            } else {
                foreach ($list_bulan as $nama_bulan) {
                    if (strpos(strtolower($nama_bulan), $bln_lower) !== false || strpos($bln_lower, strtolower(substr($nama_bulan, 0, 3))) !== false) {
                        $bln_standar = $nama_bulan;
                        break;
                    }
                }
            }

            $payment_matrix[$s_id][$bln_standar] = [
                'nominal' => $nom, 'waktu' => $waktu, 'metode' => $metode
            ];
            $total_kas_semua += $nom;
            if ($metode === 'QRIS') $rekap_bulan_pilihan['qris'] += $nom;
            else $rekap_bulan_pilihan['tunai'] += $nom;

            if ($bln_standar === $bulan_pilihan) {
                $rekap_bulan_pilihan['total_uang'] += $nom;
                $rekap_bulan_pilihan['total_lunas']++;
                if ($nom === 40000) $rekap_bulan_pilihan['40k'] += $nom;
                if ($nom === 50000) $rekap_bulan_pilihan['50k'] += $nom;
                if ($nom === 60000) $rekap_bulan_pilihan['60k'] += $nom;
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard Admin - SPP Tapak Suci</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <link rel="icon" type="image/jpeg" href="data:image/jpeg;base64,<?= base64_encode(file_get_contents(__DIR__ . '/assets/Logo_Tapak_Suci_Galunggung.jpeg')); ?>">
    <style>
        :root {
            --primary-dark:#8B0000; --primary-light:#a00000; --accent-gold:#FFD700;
            --bg-light:#f4f6f9; --bg-card:#fff; --text-dark:#212529; --text-muted:#6c757d;
            --success:#198754; --warning:#ffc107; --danger:#dc3545; --info:#0dcaf0;
        }
        body { background:var(--bg-light); font-family:'Segoe UI',system-ui,sans-serif; color:var(--text-dark); }
        .navbar-custom { background:linear-gradient(135deg,var(--primary-dark),var(--primary-light));
            border-bottom:4px solid var(--accent-gold); box-shadow:0 4px 20px rgba(139,0,0,.3); }
        .navbar-brand { color:#fff!important; font-weight:700; text-transform:uppercase; letter-spacing:.5px; }
        .navbar-brand img { width:32px; height:32px; object-fit:cover; }
        .btn-outline-warning { border-color:var(--accent-gold); color:#fff; font-weight:600; }
        .btn-outline-warning:hover { background:var(--accent-gold); border-color:var(--accent-gold); color:var(--primary-dark); }
        .btn-warning { background:var(--accent-gold); border-color:var(--accent-gold); color:var(--primary-dark); font-weight:600; }
        .btn-warning:hover { background:#f1c40f; border-color:#f1c40f; }
        .btn-danger { background:var(--danger); border:none; font-weight:600; }
        .card-admin { border:none; border-radius:16px; box-shadow:0 8px 24px rgba(0,0,0,.08);
            overflow:hidden; transition:transform .2s,box-shadow .2s; }
        .card-admin:hover { transform:translateY(-2px); box-shadow:0 12px 28px rgba(0,0,0,.12); }
        .card-header-admin { background:linear-gradient(135deg,var(--primary-dark),var(--primary-light));
            color:#fff; border:none; padding:1rem 1.25rem; }
        .card-header-admin h6 { color:#fff; margin:0; font-size:.95rem; font-weight:600;
            display:flex; align-items:center; gap:.5rem; }
        .card-body-admin { padding:1.5rem; }
        .stat-number { font-size:2.5rem; font-weight:700; color:var(--text-dark); margin:0; }
        .stat-label { font-size:.75rem; color:var(--text-muted); text-transform:uppercase;
            letter-spacing:.5px; font-weight:600; }
        .btn-quick-pay { width:40px; height:40px; border-radius:10px; padding:0;
            display:inline-flex; align-items:center; justify-content:center; font-size:16px;
            border:2px solid transparent; transition:all .2s; }
        .btn-quick-pay.paid { background:#d1e7dd; color:#0f5132; border-color:#badbcc; cursor:default; }
        .btn-quick-pay.unpaid { background:#f8d7da; color:#842029; border-color:#f5c2c7; }
        .btn-quick-pay.unpaid:hover { background:var(--primary-dark); color:#fff;
            border-color:var(--primary-dark); transform:scale(1.1); }
        .siswa-table { border:none; border-radius:12px; overflow:hidden;
            box-shadow:0 4px 12px rgba(0,0,0,.05); }
        .siswa-table thead { background:var(--primary-dark); color:#fff; }
        .siswa-table thead th { border:none; padding:1rem; font-weight:600; font-size:.85rem;
            text-transform:uppercase; letter-spacing:.5px; }
        .siswa-table tbody tr { border-bottom:1px solid #e9ecef; transition:background .2s; }
        .siswa-table tbody tr:hover { background:#f8f9fa; }
        .siswa-table tbody td { border:none; padding:1rem; vertical-align:middle; }
        .search-box { background:#fff; border:1px solid #dee2e6; border-radius:10px; padding:.5rem 1rem; }
        .search-box:focus { border-color:var(--primary-dark); box-shadow:0 0 0 .2rem rgba(139,0,0,.15); }
        .alert-custom { border:none; border-radius:10px; padding:1rem 1.25rem;
            box-shadow:0 4px 12px rgba(0,0,0,.05); }
        .alert-info-custom { background:#d1ecf1; color:#055160; border-left:4px solid var(--info); }
        .footer-text { color:var(--text-muted); font-size:.8rem; text-align:center;
            padding:1rem; margin-top:2rem; }
        .total-info { background:linear-gradient(135deg,#e3f2fd,#bbdefb); border:1px solid #90caf9;
            border-radius:12px; padding:1.25rem; text-align:center; }
        .total-info .total-label { font-size:.8rem; color:#1565c0; font-weight:700;
            text-transform:uppercase; letter-spacing:.5px; }
        .total-info .total-value { font-size:2rem; font-weight:800; color:#0d47a1; }
        .bulan-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(75px,1fr)); gap:.75rem; }
        .bulan-item { display:flex; flex-direction:column; align-items:center; }
        .bulan-item .form-check { margin:0; display:flex; flex-direction:column; align-items:center; }
        .bulan-item .form-check-input { width:22px; height:22px; margin-bottom:.25rem; }
        @media(max-width:768px){
            .container{max-width:100%;padding:0 1rem;}
            .siswa-table{font-size:.85rem;}
            .siswa-table thead th,.siswa-table tbody td{padding:.75rem .5rem;}
        }
    </style>
</head>
<body>
    <nav class="navbar navbar-dark navbar-custom py-3 shadow-sm">
        <div class="container-fluid px-4 d-flex flex-wrap gap-2 align-items-center">
            <span class="navbar-brand mb-0 d-flex align-items-center" style="font-size:16px;">
                <img src="data:image/jpeg;base64,<?= base64_encode(file_get_contents(__DIR__ . '/assets/Logo_Tapak_Suci_Galunggung.jpeg')); ?>" alt="Logo" class="rounded-circle me-2">
                SPP TAPAK SUCI GALUNGGUNG
            </span>
            <div class="d-flex gap-2 flex-wrap ms-auto">
                <a href="verifikasi.php" class="btn btn-outline-warning btn-sm"><i class="bi bi-file-earmark-check me-1"></i> Verifikasi Bukti</a>
                <a href="transaksi.php" class="btn btn-outline-light btn-sm"><i class="bi bi-list-stars me-1"></i> Log Transaksi</a>
                <a href="logout.php" class="btn btn-danger btn-sm"><i class="bi bi-box-arrow-right me-1"></i> Keluar</a>
            </div>
        </div>
    </nav>

    <div class="container py-4">
        <?php if (!empty($message)): ?>
            <div class="alert alert-custom alert-info-custom fade show shadow-sm" role="alert">
                <i class="bi bi-info-circle-fill me-2"></i><?= htmlspecialchars($message); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <!-- STAT CARDS -->
        <div class="row mb-4 g-3">
            <div class="col-12 col-md-4">
                <div class="card-admin bg-white">
                    <div class="card-header-admin"><h6><i class="bi bi-cash-coin me-2"></i>Total Kas Keseluruhan</h6></div>
                    <div class="card-body-admin">
                        <h2 class="stat-number mb-1">Rp <?= number_format($total_kas_semua, 0, ',', '.'); ?></h2>
                        <p class="stat-label mb-1">Tahun <?= $tahun_aktif; ?></p>
                        <div class="row g-2">
                            <div class="col-6"><span class="badge bg-light text-primary p-2 d-block text-center"><i class="bi bi-qr-code me-1"></i> QRIS: Rp <?= number_format($rekap_bulan_pilihan['qris'], 0, ',', '.'); ?></span></div>
                            <div class="col-6"><span class="badge bg-light text-success p-2 d-block text-center"><i class="bi bi-cash me-1"></i> TUNAI: Rp <?= number_format($rekap_bulan_pilihan['tunai'], 0, ',', '.'); ?></span></div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-12 col-md-4">
                <div class="card-admin bg-white">
                    <div class="card-header-admin"><h6><i class="bi bi-calendar-check me-2"></i>Rekap Bulan Pilihan</h6></div>
                    <div class="card-body-admin">
                        <h2 class="stat-number mb-1">Rp <?= number_format($rekap_bulan_pilihan['total_uang'], 0, ',', '.'); ?></h2>
                        <p class="stat-label mb-3"><?= htmlspecialchars($bulan_pilihan); ?> <?= $tahun_aktif; ?></p>
                        <div class="row g-2">
                            <div class="col-4"><span class="badge bg-light text-success p-2 d-block text-center">40K<br><span class="stat-number" style="font-size:1rem;">Rp <?= number_format($rekap_bulan_pilihan['40k'], 0, ',', '.'); ?></span></span></div>
                            <div class="col-4"><span class="badge bg-light text-primary p-2 d-block text-center">50K<br><span class="stat-number" style="font-size:1rem;">Rp <?= number_format($rekap_bulan_pilihan['50k'], 0, ',', '.'); ?></span></span></div>
                            <div class="col-4"><span class="badge bg-light text-warning p-2 d-block text-center">60K<br><span class="stat-number" style="font-size:1rem;">Rp <?= number_format($rekap_bulan_pilihan['60k'], 0, ',', '.'); ?></span></span></div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-12 col-md-4">
                <div class="card-admin bg-white">
                    <div class="card-header-admin"><h6><i class="bi bi-people me-2"></i>Total Siswa Aktif</h6></div>
                    <div class="card-body-admin text-center">
                        <h1 class="stat-number mb-1"><?= count($list_siswa); ?></h1>
                        <p class="stat-label mb-3">Siswa Aktif</p>
                        <div class="d-grid">
                            <button class="btn btn-warning fw-semibold rounded-pill" data-bs-toggle="modal" data-bs-target="#modalAddSiswa">
                                <i class="bi bi-person-plus-fill me-1"></i> + Siswa Baru
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- SEARCH + FILTER -->
        <div class="row mb-3 g-2">
            <div class="col-12 col-md-5">
                <div class="input-group search-box">
                    <span class="input-group-text bg-white border-end-0"><i class="bi bi-search text-muted"></i></span>
                    <input type="text" id="searchInput" class="form-control border-start-0" placeholder="Cari nama siswa atau ID...">
                </div>
            </div>
            <div class="col-12 col-md-5">
                <form method="GET" action="" class="d-flex gap-2">
                    <select name="filter_bulan" class="form-select" onchange="this.form.submit()" style="height:100%;">
                        <?php foreach ($list_bulan as $b): ?>
                            <option value="<?= $b; ?>" <?= $b === $bulan_pilihan ? 'selected' : ''; ?>>Rekap: <?= $b; ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="filter_tahun" class="form-select" onchange="this.form.submit()" style="height:100%; max-width:130px;">
                        <?php foreach ($daftar_tahun as $thn): ?>
                            <option value="<?= $thn; ?>" <?= $thn == $tahun_aktif ? 'selected' : ''; ?>>Tahun: <?= $thn; ?></option>
                        <?php endforeach; ?>
                        <?php if (!in_array($tahun_sekarang, $daftar_tahun, true)): ?>
                            <option value="<?= $tahun_sekarang; ?>" <?= $tahun_sekarang == $tahun_aktif ? 'selected' : ''; ?>>Tahun: <?= $tahun_sekarang; ?></option>
                        <?php endif; ?>
                    </select>
                </form>
            </div>
            <div class="col-12 col-md-2">
                <a href="transaksi.php" class="btn btn-dark w-100 rounded-pill py-2 fw-semibold"><i class="bi bi-list-stars me-1"></i> Log Transaksi</a>
            </div>
        </div>

        <!-- TABEL SISWA -->
        <div class="card card-admin bg-white">
            <div class="card-header-admin"><h6><i class="bi bi-table me-2"></i>Data Induk Siswa</h6></div>
            <div class="card-body-admin p-0">
                <div class="table-responsive">
                    <table class="table siswa-table table mb-0" id="siswaTable">
                        <thead>
                            <tr>
                                <th style="width:60px;">ID</th>
                                <th>Nama Lengkap</th>
                                <?php foreach ($list_bulan as $b): ?>
                                    <th style="width:55px;" class="text-center"><?= substr($b, 0, 3); ?></th>
                                <?php endforeach; ?>
                                <th style="width:120px;" class="text-center">Menu</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($list_siswa)): ?>
                                <?php foreach ($list_siswa as $siswa): ?>
                                    <tr>
                                        <td class="fw-bold text-muted"><?= htmlspecialchars($siswa['id']); ?></td>
                                        <td class="fw-semibold text-dark">
                                            <a href="detail.php?no_siswa=<?= urlencode($siswa['id']); ?>" class="text-decoration-none text-dark">
                                                <?= htmlspecialchars($siswa['nama']); ?> <i class="bi bi-arrow-up-right-short text-muted" style="font-size:12px;"></i>
                                            </a>
                                        </td>
                                        <?php foreach ($list_bulan as $bulan):
                                            $cell = $payment_matrix[$siswa['id']][$bulan] ?? null;
                                        ?>
                                            <td class="text-center">
                                                <?php if ($cell): ?>
                                                    <span class="btn-quick-pay paid" title="Lunas - Rp <?= number_format($cell['nominal'], 0, ',', '.'); ?> (<?= htmlspecialchars($cell['metode']); ?>)">
                                                        <i class="bi bi-check-lg"></i>
                                                    </span>
                                                <?php else: ?>
                                                    <button type="button" class="btn-quick-pay unpaid" data-bs-toggle="modal" data-bs-target="#modalBayarMulti"
                                                        data-id="<?= htmlspecialchars($siswa['id']); ?>"
                                                        data-nama="<?= htmlspecialchars($siswa['nama']); ?>"
                                                        data-bulan="<?= htmlspecialchars($bulan); ?>">
                                                        <i class="bi bi-dash"></i>
                                                    </button>
                                                <?php endif; ?>
                                            </td>
                                        <?php endforeach; ?>
                                        <td class="text-center pe-3">
                                            <div class="dropdown">
                                                <button class="btn btn-light btn-sm border shadow-sm py-1 px-2" type="button" data-bs-toggle="dropdown">
                                                    <i class="bi bi-gear-fill text-secondary"></i>
                                                </button>
                                                <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-3">
                                                    <li><a class="dropdown-item btn-edit-trigger" href="#" data-id="<?= htmlspecialchars($siswa['id']); ?>" data-nama="<?= htmlspecialchars($siswa['nama']); ?>" data-status="<?= htmlspecialchars($siswa['status']); ?>"><i class="bi bi-pencil-square text-primary me-2"></i>Edit Data</a></li>
                                                    <?php if ($siswa['status'] === 'Aktif'): ?>
                                                        <li><hr class="dropdown-divider"></li>
                                                        <li><a class="dropdown-item btn-delete-trigger text-danger" href="#" data-id="<?= htmlspecialchars($siswa['id']); ?>" data-nama="<?= htmlspecialchars($siswa['nama']); ?>"><i class="bi bi-archive-fill me-2"></i>Arsipkan Siswa</a></li>
                                                    <?php endif; ?>
                                                </ul>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="<?= 3 + count($list_bulan); ?>" class="text-center text-muted py-5">
                                        <i class="bi bi-people fs-1 mb-3 opacity-25"></i>
                                        <p class="mb-0">Data induk siswa kosong, silakan tambah siswa baru.</p>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- MODALS -->
        <!-- Add Siswa -->
        <div class="modal fade" id="modalAddSiswa" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content border-0 rounded-4 shadow" method="POST" action="">
                    <input type="hidden" name="action" value="add_siswa">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token); ?>">
                    <div class="modal-header bg-dark text-white rounded-top-4">
                        <h5 class="modal-title fw-bold"><i class="bi bi-person-plus-fill me-2"></i>Registrasi Siswa Baru</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="mb-3">
                            <label class="form-label fw-semibold">Nama Lengkap Siswa</label>
                            <input type="text" name="nama_siswa" class="form-control" placeholder="Contoh: Budi Santoso" required>
                        </div>
                        <div class="alert alert-info mb-0">
                            <i class="bi bi-info-circle me-1"></i> ID akan dibuat otomatis (max_id + 1).
                        </div>
                    </div>
                    <div class="modal-footer border-0">
                        <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-success btn-sm fw-semibold">Simpan Siswa</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Edit Siswa -->
        <div class="modal fade" id="modalEditSiswa" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content border-0 rounded-4 shadow" method="POST" action="">
                    <input type="hidden" name="action" value="edit_siswa">
                    <input type="hidden" name="old_id" id="editOldId">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token); ?>">
                    <div class="modal-header bg-dark text-white rounded-top-4">
                        <h5 class="modal-title fw-bold"><i class="bi bi-pencil-square me-2"></i>Edit Data Siswa</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="mb-3">
                            <label class="form-label fw-semibold">ID Siswa</label>
                            <input type="text" id="editNoSiswa" class="form-control" readonly>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold">Nama Lengkap</label>
                            <input type="text" name="nama_siswa" id="editNamaSiswa" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold">Status Siswa</label>
                            <select name="status_siswa" class="form-select" id="editStatusSiswa">
                                <option value="Aktif">Aktif (tampak di dashboard)</option>
                                <option value="Nonaktif">Nonaktif (sembunyi, riwayat aman)</option>
                                <option value="Arsip">Arsip (sembunyi, riwayat aman)</option>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer border-0">
                        <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-primary btn-sm fw-semibold">Update Data</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Arsipkan Siswa -->
        <div class="modal fade" id="modalDeleteSiswa" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content border-0 rounded-4 shadow" method="POST" action="">
                    <input type="hidden" name="action" value="delete_siswa">
                    <input type="hidden" name="no_siswa" id="deleteNoSiswa">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token); ?>">
                    <div class="modal-header bg-danger text-white rounded-top-4">
                        <h5 class="modal-title fw-bold"><i class="bi bi-archive-fill me-2"></i>Arsipkan Siswa</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body p-4">
                        <p id="deleteTextLabel" class="mb-0"></p>
                        <div class="alert alert-warning mt-3 mb-0">
                            <i class="bi bi-exclamation-triangle-fill me-2"></i>
                            Siswa akan dipindahkan ke status <strong>Arsip</strong>. ID tidak akan dipakai ulang dan riwayat transaksi tetap aman.
                        </div>
                    </div>
                    <div class="modal-footer border-0">
                        <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-danger btn-sm fw-semibold">Ya, Arsipkan</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Bayar Multi Bulan -->
        <div class="modal fade" id="modalBayarMulti" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <form class="modal-content border-0 rounded-4 shadow" id="formBayarMulti" method="POST" action="" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="bayar_multi_bulan">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token); ?>">
                    <input type="hidden" name="siswa_id" id="bmSiswaId">
                    <input type="hidden" name="total_nominal" id="bmTotalNominalInput" value="0">
                    <div class="modal-header bg-success text-white rounded-top-4">
                        <h5 class="modal-title fw-bold"><i class="bi bi-cash-coin me-2"></i>Pembayaran Multi-Bulan</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="row mb-3">
                            <div class="col-6">
                                <label class="form-label fw-semibold">ID Siswa</label>
                                <input type="text" id="bmSiswaIdDisplay" class="form-control" readonly>
                            </div>
                            <div class="col-6">
                                <label class="form-label fw-semibold">Nama Siswa</label>
                                <input type="text" id="bmSiswaNamaDisplay" class="form-control" readonly>
                            </div>
                        </div>
                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Metode Pembayaran</label>
                                <select name="metode" class="form-select form-control">
                                    <option value="TUNAI">TUNAI</option>
                                    <option value="QRIS">QRIS / TRANSFER</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Upload Bukti (Opsional)</label>
                                <div class="drop-zone" id="dropZoneAdmin" style="padding: 10px;">
                                    <i class="bi bi-cloud-arrow-up fs-4 text-muted d-block"></i>
                                    <small class="text-muted" id="fileNameDisplayAdmin">Tarik file / Klik</small>
                                    <input type="file" name="bukti_admin" id="fileInputAdmin" accept="image/*,.pdf">
                                </div>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold">Pilih Bulan Iuran</label>
                            <div class="bulan-grid">
                                <?php foreach ($list_bulan as $idx => $bulan): ?>
                                    <div class="bulan-item">
                                        <div class="form-check">
                                            <input class="form-check-input bmBulanCheck" type="checkbox" name="bulan[]" value="<?= htmlspecialchars($bulan); ?>" id="bmCheck<?= $idx; ?>">
                                            <label class="form-check-label" for="bmCheck<?= $idx; ?>"><?= substr($bulan, 0, 3); ?></label>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered bg-light" id="bmNominalTable">
                                <thead class="table-dark">
                                    <tr>
                                        <th style="width:40px;">No</th>
                                        <th>Bulan</th>
                                        <th class="text-end">Nominal (Rp)</th>
                                        <th class="text-end" style="width:100px;">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody id="bmNominalTableBody"></tbody>
                            </table>
                        </div>
                        <div class="total-info mt-3">
                            <div class="total-label">Total</div>
                            <div class="total-value" id="bmTotalDisplay">Rp 0</div>
                        </div>
                    </div>
                    <div class="modal-footer border-0">
                        <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-success btn-sm fw-semibold" id="bmSubmitBtn"><i class="bi bi-save me-1"></i> Simpan Semua Bulan</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        const BULAN_LIST = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];

        const searchInput = document.getElementById('searchInput');
        function filterSiswaRows() {
            const filter = this.value.toLowerCase();
            document.querySelectorAll('#siswaTable tbody tr').forEach(row => {
                const id = row.cells[0]?.textContent.toLowerCase() || '';
                const name = row.cells[1]?.textContent.toLowerCase() || '';
                row.style.display = (id.includes(filter) || name.includes(filter)) ? '' : 'none';
            });
        }
        searchInput.addEventListener('keyup', filterSiswaRows);
        searchInput.addEventListener('input', filterSiswaRows);

        document.querySelectorAll('.btn-edit-trigger').forEach(btn => {
            btn.addEventListener('click', function(e) {
                e.preventDefault();
                document.getElementById('editOldId').value = this.getAttribute('data-id');
                document.getElementById('editNoSiswa').value = this.getAttribute('data-id');
                document.getElementById('editNamaSiswa').value = this.getAttribute('data-nama');
                document.getElementById('editStatusSiswa').value = this.getAttribute('data-status');
                new bootstrap.Modal(document.getElementById('modalEditSiswa')).show();
            });
        });

        document.querySelectorAll('.btn-delete-trigger').forEach(btn => {
            btn.addEventListener('click', function(e) {
                e.preventDefault();
                document.getElementById('deleteNoSiswa').value = this.getAttribute('data-id');
                document.getElementById('deleteTextLabel').innerText = "Yakin ingin mengarsipkan '" + this.getAttribute('data-nama') + "'? ID #" + this.getAttribute('data-id') + " akan disembunyikan dari daftar aktif.";
                new bootstrap.Modal(document.getElementById('modalDeleteSiswa')).show();
            });
        });

        const bmModal = document.getElementById('modalBayarMulti');
        const bmForm = document.getElementById('formBayarMulti');
        const bmSiswaId = document.getElementById('bmSiswaId');
        const bmSiswaIdDisplay = document.getElementById('bmSiswaIdDisplay');
        const bmSiswaNamaDisplay = document.getElementById('bmSiswaNamaDisplay');
        const bmBulanChecks = document.querySelectorAll('.bmBulanCheck');
        const bmNominalBody = document.getElementById('bmNominalTableBody');
        const bmTotalDisplay = document.getElementById('bmTotalDisplay');
        const bmTotalInput = document.getElementById('bmTotalNominalInput');
        const bmSubmitBtn = document.getElementById('bmSubmitBtn');

        let selectedRows = {};

        function getBulanIndex(bulanNama) {
            return BULAN_LIST.indexOf(bulanNama);
        }

        function escapeAttr(str) {
            return String(str).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        }

        document.querySelectorAll('.btn-quick-pay.unpaid').forEach(btn => {
            btn.addEventListener('click', function() {
                const id = this.getAttribute('data-id');
                const nama = this.getAttribute('data-nama');
                const bulan = this.getAttribute('data-bulan');

                bmSiswaId.value = id;
                bmSiswaIdDisplay.value = id;
                bmSiswaNamaDisplay.value = nama;

                selectedRows = {};
                bmBulanChecks.forEach(cb => { cb.checked = false; });

                const idx = getBulanIndex(bulan);
                if (idx >= 0 && BULAN_LIST[idx]) {
                    const targetCheck = document.getElementById('bmCheck' + idx);
                    if (targetCheck) {
                        targetCheck.checked = true;
                        selectedRows[BULAN_LIST[idx]] = 40000;
                    }
                }

                updateNominalTable();
                new bootstrap.Modal(bmModal).show();
            });
        });

        bmBulanChecks.forEach(cb => {
            cb.addEventListener('change', function() {
                const bulan = this.value;
                if (this.checked) {
                    if (!selectedRows[bulan]) selectedRows[bulan] = 40000;
                } else {
                    delete selectedRows[bulan];
                }
                updateNominalTable();
            });
        });

        function updateNominalTable() {
            bmNominalBody.innerHTML = '';
            let total = 0;
            let i = 1;

            BULAN_LIST.forEach(bulan => {
                if (!(bulan in selectedRows)) return;
                const nominal = parseInt(selectedRows[bulan], 10) || 40000;
                selectedRows[bulan] = nominal;
                total += nominal;

                const safeBulan = escapeAttr(bulan);
                const row = document.createElement('tr');
                row.innerHTML = `
                    <td class="text-center">${i++}</td>
                    <td>${safeBulan}</td>
                    <td class="text-end">
                        <select name="nominal_per_bulan[${safeBulan}]" class="form-select form-select-sm bmNominalSelect" data-bulan="${safeBulan}" style="max-width: 150px; margin-left: auto;">
                            <option value="40000" ${nominal === 40000 ? 'selected' : ''}>Rp 40.000</option>
                            <option value="50000" ${nominal === 50000 ? 'selected' : ''}>Rp 50.000</option>
                            <option value="60000" ${nominal === 60000 ? 'selected' : ''}>Rp 60.000</option>
                        </select>
                    </td>
                    <td class="text-center">
                        <button type="button" class="btn btn-sm btn-danger bmRemoveRow" data-bulan="${safeBulan}"><i class="bi bi-trash"></i></button>
                    </td>
                `;
                bmNominalBody.appendChild(row);
            });

            bmTotalDisplay.textContent = 'Rp ' + total.toLocaleString('id-ID');
            bmTotalInput.value = total;

            document.querySelectorAll('.bmNominalSelect').forEach(sel => {
                sel.addEventListener('change', function() {
                    const bln = this.getAttribute('data-bulan');
                    selectedRows[bln] = parseInt(this.value, 10) || 40000;
                    updateNominalTable();
                });
            });

            document.querySelectorAll('.bmRemoveRow').forEach(btn => {
                btn.addEventListener('click', function() {
                    const bln = this.getAttribute('data-bulan');
                    delete selectedRows[bln];
                    const idx = getBulanIndex(bln);
                    const cb = document.getElementById('bmCheck' + idx);
                    if (cb) cb.checked = false;
                    updateNominalTable();
                });
            });
        }

        bmModal.addEventListener('show.bs.modal', function() {
            bmForm.dataset.submitting = '';
            bmSubmitBtn.disabled = false;
            bmSubmitBtn.innerHTML = '<i class="bi bi-save me-1"></i> Simpan Semua Bulan';
        });

        bmForm.addEventListener('submit', function(e) {
            if (bmForm.dataset.submitting === '1') { e.preventDefault(); return; }
            const checkedCount = Array.from(bmBulanChecks).filter(cb => cb.checked).length;
            if (checkedCount === 0 || Object.keys(selectedRows).length === 0) {
                e.preventDefault();
                alert('Pilih minimal satu bulan sebelum menyimpan.');
                return;
            }
            bmForm.dataset.submitting = '1';
            bmSubmitBtn.disabled = true;
            bmSubmitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span> Memproses...';
        });

        document.querySelectorAll('.modal').forEach(modal => {
            modal.addEventListener('hidden.bs.modal', function() {
                document.querySelectorAll('.modal-backdrop').forEach(b => b.remove());
                document.body.classList.remove('modal-open');
                document.body.style.overflow = '';
                document.body.style.paddingRight = '';
            });
        });

        const dropZoneAdmin = document.getElementById('dropZoneAdmin');
        const fileInputAdmin = document.getElementById('fileInputAdmin');
        const fileNameDisplayAdmin = document.getElementById('fileNameDisplayAdmin');

        if (dropZoneAdmin) {
            dropZoneAdmin.addEventListener('click', () => fileInputAdmin.click());
            dropZoneAdmin.addEventListener('dragover', (e) => {
                e.preventDefault();
                dropZoneAdmin.classList.add('dragover');
            });
            dropZoneAdmin.addEventListener('dragleave', () => {
                dropZoneAdmin.classList.remove('dragover');
            });
            dropZoneAdmin.addEventListener('drop', (e) => {
                e.preventDefault();
                dropZoneAdmin.classList.remove('dragover');
                if (e.dataTransfer.files.length) {
                    fileInputAdmin.files = e.dataTransfer.files;
                    updateFileNameAdmin();
                }
            });
            fileInputAdmin.addEventListener('change', updateFileNameAdmin);

            function updateFileNameAdmin() {
                if (fileInputAdmin.files.length > 0) {
                    fileNameDisplayAdmin.innerHTML = `<strong class="text-success"><i class="bi bi-check-circle"></i> ${fileInputAdmin.files[0].name}</strong>`;
                } else {
                    fileNameDisplayAdmin.innerHTML = 'Tarik file / Klik';
                }
            }
        }
    </script>
</body>
</html>