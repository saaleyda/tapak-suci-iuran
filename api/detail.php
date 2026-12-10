<?php
// ==============================================================================
// DETAIL.PHP - Kartu SPP Digital Siswa + QRIS & Bukti Transfer
// ==============================================================================
date_default_timezone_set('Asia/Jakarta');

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");
header("X-Content-Type-Options: nosniff");
header("X-Frame-Options: DENY");

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/google-sheets-client.php';

$auth_role = get_auth_role();
$wali_id = get_wali_id();
$isAdmin = ($auth_role === 'admin');
$isWali = ($auth_role === 'wali');

if (!$isAdmin && !$isWali) redirect('login.php');

$no_siswa = clean_raw($_GET['no_siswa'] ?? '');

// IDOR FIX: wali hanya boleh akses ID miliknya
if ($isWali && !$isAdmin) {
    if (empty($wali_id) || $no_siswa !== $wali_id) {
        clear_cookie('auth_role');
        clear_cookie('wali_id');
        redirect('login.php');
    }
}
if (empty($no_siswa)) redirect($isAdmin ? 'index.php' : 'login.php');

// --- Baca master siswa ---
$siswa_raw = sheets_read('Master_siswa');
$nama_siswa = '';
$siswa_status = 'Aktif';
$siswa_ditemukan = false;
if (!empty($siswa_raw)) {
    foreach ($siswa_raw as $index => $row) {
        if ($index === 0 || empty($row[0])) continue;
        if (trim($row[0]) === $no_siswa) {
            $nama_siswa = isset($row[1]) ? trim($row[1]) : '-';
            $siswa_status = isset($row[2]) ? trim($row[2]) : 'Aktif';
            $siswa_ditemukan = true;
            break;
        }
    }
}
if (!$siswa_ditemukan) redirect($isAdmin ? 'index.php' : 'login.php');

// --- Baca transaksi (lunas) ---
$transaksi_raw = sheets_read('Transaksi_luran');
$payment_history = [];
$total_dibayar = 0;
$tahun_aktif = date('Y');
$list_bulan = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];

if (!empty($transaksi_raw)) {
    foreach ($transaksi_raw as $index => $col) {
        if ($index === 0 || empty($col[0])) continue;
        $s_id = trim($col[0]);
        $bln  = trim($col[1] ?? '');
        $thn  = trim($col[2] ?? '');
        $nom  = (int)trim($col[3] ?? 0);
        $time = trim($col[4] ?? '-');
        $metode = trim($col[5] ?? 'TUNAI');
        $bukti = trim($col[6] ?? '');
        if ($s_id === $no_siswa && $thn == $tahun_aktif) {
            $payment_history[$bln] = [
                'lunas' => true, 'nominal' => $nom, 'tanggal' => $time,
                'metode' => $metode, 'bukti' => $bukti
            ];
            $total_dibayar += $nom;
        }
    }
}

// --- Baca antrean verifikasi (pending) ---
$pending_bulan = [];
$verif_raw = sheets_read_verification();
if (!empty($verif_raw)) {
    foreach ($verif_raw as $i => $row) {
        if ($i === 0 || empty($row[0])) continue;
        if (trim($row[1]) === $no_siswa && trim($row[8] ?? '') === 'Menunggu') {
            $pending_bulan[trim($row[3] ?? '')] = true;
        }
    }
}

// QRIS diubah ke Base64 agar tembus Vercel
$qrImageUrl = 'data:image/jpeg;base64,' . base64_encode(file_get_contents(__DIR__ . '/assets/qris.jpeg'));
$qrImageExists = true; 

$upload_message = '';
$upload_message_type = 'info';

// ---------------- UPLOAD BUKTI ----------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_bukti') {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        $upload_message = 'Token keamanan tidak valid.';
        $upload_message_type = 'danger';
    } elseif (!isset($_FILES['bukti_file']) || $_FILES['bukti_file']['error'] !== UPLOAD_ERR_OK) {
        $upload_message = 'File bukti tidak valid atau gagal diupload.';
        $upload_message_type = 'danger';
    } else {
        $file = $_FILES['bukti_file'];
        $bulan_terpilih = $_POST['bulan_bayar'] ?? [];
        $nominal_per_bulan = (int)($_POST['nominal_per_bulan'] ?? 0);

        if (empty($bulan_terpilih) || !is_array($bulan_terpilih) || $nominal_per_bulan <= 0) {
            $upload_message = 'Pilih minimal satu bulan dan masukkan nominal yang valid.';
            $upload_message_type = 'danger';
        } elseif ($file['size'] > 5 * 1024 * 1024) {
            $upload_message = 'Ukuran file maksimal 5MB.';
            $upload_message_type = 'danger';
        } else {
            $allowedMimeExt = [
                'image/jpeg' => 'jpg',
                'image/png'  => 'png',
                'image/webp' => 'webp',
                'application/pdf' => 'pdf'
            ];
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mimeType = finfo_file($finfo, $file['tmp_name']);
            finfo_close($finfo);

            if (!isset($allowedMimeExt[$mimeType])) {
                $upload_message = 'Tipe file tidak diizinkan. Gunakan JPG, PNG, WEBP, atau PDF.';
                $upload_message_type = 'danger';
            } else {
                $fileExt = $allowedMimeExt[$mimeType];
                $fileName = 'bukti_' . $no_siswa . '_multi_' . date('YmdHis') . '.' . $fileExt;

                // --- PROSES KOMPRESI GAMBAR (DENGAN PENGAMAN GD) ---
                $tmpFilePath = $file['tmp_name'];
                $finalMimeType = $mimeType;

                // Cek apakah GD library tersedia di server
                if (function_exists('imagecreatefromjpeg') && in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'])) {
                    $image = null;
                    if ($mimeType === 'image/jpeg') $image = @imagecreatefromjpeg($tmpFilePath);
                    if ($mimeType === 'image/png')  $image = @imagecreatefrompng($tmpFilePath);
                    if ($mimeType === 'image/webp') $image = @imagecreatefromwebp($tmpFilePath);

                    if ($image !== false) {
                        $width = imagesx($image);
                        $height = imagesy($image);
                        
                        if ($width > 800) {
                            $newWidth = 800;
                            $newHeight = floor($height * ($newWidth / $width));
                            $newImage = imagecreatetruecolor($newWidth, $newHeight);
                            
                            if ($mimeType === 'image/png') {
                                imagealphablending($newImage, false);
                                imagesavealpha($newImage, true);
                                $transparent = imagecolorallocatealpha($newImage, 255, 255, 255, 127);
                                imagefilledrectangle($newImage, 0, 0, $newWidth, $newHeight, $transparent);
                            }
                            
                            imagecopyresampled($newImage, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
                            imagedestroy($image);
                            $image = $newImage;
                        }

                        $compressedPath = sys_get_temp_dir() . '/compressed_' . uniqid() . '.jpg';
                        imagejpeg($image, $compressedPath, 60);
                        imagedestroy($image);

                        $tmpFilePath = $compressedPath;
                        $fileName = str_replace('.' . $fileExt, '.jpg', $fileName);
                        $finalMimeType = 'image/jpeg';
                    }
                }
                // ----------------------------------------

                $uploadResult = sheets_upload_file_to_drive($tmpFilePath, $fileName, $finalMimeType);

                if (($uploadResult['success'] ?? false) && !empty($uploadResult['fileUrl'])) {
                    $fileUrl = $uploadResult['fileUrl'];
                    $idVerifikasiBase = 'VER' . date('YmdHis') . mt_rand(100, 999);
                    $waktuRequest = date('Y-m-d H:i:s');
                    $disimpan = 0;

                    foreach ($bulan_terpilih as $bln) {
                        if (!in_array($bln, $list_bulan, true)) continue;
                        if (isset($payment_history[$bln])) continue; // skip yg sudah lunas
                        if (isset($pending_bulan[$bln])) continue;    // skip yg pending

                        $idVerifikasi = $idVerifikasiBase . '_' . strtoupper(substr($bln, 0, 3));
                        $verifData = [
                            $idVerifikasi, $no_siswa, $nama_siswa, $bln, $tahun_aktif,
                            $nominal_per_bulan, 'QRIS', $fileUrl, 'Menunggu',
                            $waktuRequest, '', ''
                        ];
                        $verifResult = sheets_append_verification($verifData);
                        if (empty($verifResult['error'])) $disimpan++;
                    }

                    if ($disimpan > 0) {
                        $total_nominal = $nominal_per_bulan * $disimpan;
                        $upload_message = 'Bukti transfer untuk ' . $disimpan . ' bulan berhasil diupload. Total: Rp ' . number_format($total_nominal, 0, ',', '.') . '. Menunggu verifikasi admin.';
                        $upload_message_type = 'success';
                    } else {
                        $upload_message = 'Semua bulan yang dipilih sudah lunas atau sedang menunggu verifikasi.';
                        $upload_message_type = 'warning';
                    }
                } else {
                    $upload_message = 'Gagal upload: ' . ($uploadResult['error'] ?? 'Kesalahan tidak diketahui');
                    $upload_message_type = 'danger';
                }
            }
        }
    }
    rotate_csrf_token();
}

$csrf_token = ensure_csrf_token();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kartu SPP Digital - <?= htmlspecialchars($nama_siswa); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <link rel="icon" type="image/jpeg" href="data:image/jpeg;base64,<?= base64_encode(file_get_contents(__DIR__ . '/assets/Logo_Tapak_Suci_Galunggung.jpeg')); ?>">
    <style>
        :root{--primary-dark:#8B0000;--primary-light:#a00000;--accent-gold:#FFD700;--bg-light:#f4f6f9;--text-dark:#212529;--text-muted:#6c757d;--success:#198754;--warning:#ffc107;--danger:#dc3545;--info:#0dcaf0;}
        body{background:var(--bg-light);font-family:'Segoe UI',system-ui,sans-serif;color:var(--text-dark);}
        .navbar-custom{background:linear-gradient(135deg,var(--primary-dark),var(--primary-light));border-bottom:4px solid var(--accent-gold);box-shadow:0 4px 20px rgba(139,0,0,.3);}
        .navbar-brand{color:#fff!important;font-weight:700;text-transform:uppercase;letter-spacing:.5px;}
        .navbar-brand img{width:32px;height:32px;object-fit:cover;}
        
        .btn-warning{background:var(--accent-gold);border-color:var(--accent-gold);color:var(--primary-dark);font-weight:600;}
        .btn-warning:hover{background:#f1c40f;border-color:#f1c40f;}
        
        /* Warna paten untuk tombol Unduh QRIS */
        .btn-outline-warning {
            background-color: var(--accent-gold);
            border-color: var(--accent-gold);
            color: var(--primary-dark);
            font-weight: 600;
        }

        .card-spp{border:none;border-radius:20px;box-shadow:0 10px 30px rgba(0,0,0,.08);overflow:hidden;}
        .card-header-custom{background:linear-gradient(135deg,var(--primary-dark),var(--primary-light));color:#fff;border:none;padding:1.25rem 1.5rem;}
        .card-header-custom h6{color:#fff;margin:0;font-size:.95rem;font-weight:700;display:flex;align-items:center;gap:.75rem;}
        .card-body-custom{padding:1.75rem;}
        .qris-container{border:2px dashed #dee2e6;border-radius:16px;background:#f8f9fa;display:flex;align-items:center;justify-content:center;margin:0 auto 1.5rem;max-width:280px;min-height:280px;overflow:hidden;}
        .qris-container img{max-width:100%;max-height:280px;object-fit:contain;border-radius:12px;}
        .qris-empty-state{text-align:center;padding:2.5rem 1rem;color:var(--text-muted);}
        .qris-empty-state i{font-size:56px;color:#dee2e6;margin-bottom:1rem;}
        .form-label{font-size:.875rem;font-weight:700;color:var(--text-dark);margin-bottom:.5rem;text-transform:uppercase;letter-spacing:.4px;}
        .form-control{border:1.5px solid #dee2e6;border-radius:10px;padding:.75rem 1rem;font-size:.95rem;}
        .form-control:focus{border-color:var(--primary-dark);box-shadow:0 0 0 .2rem rgba(139,0,0,.15);}
        .form-check-input:checked{background-color:var(--primary-dark);border-color:var(--primary-dark);}
        .bulan-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(75px,1fr));gap:.75rem;}
        .bulan-item{display:flex;flex-direction:column;align-items:center;}
        .bulan-item .form-check{margin:0;display:flex;flex-direction:column;align-items:center;}
        .bulan-item .form-check-input{width:22px;height:22px;margin-bottom:.25rem;}
        .bulan-item.disabled{opacity:.5;}
        .total-info{background:linear-gradient(135deg,#e3f2fd,#bbdefb);border:1px solid #90caf9;border-radius:12px;padding:1.25rem;text-align:center;margin:1.5rem 0;}
        .total-info .total-label{font-size:.8rem;color:#1565c0;font-weight:700;text-transform:uppercase;letter-spacing:.5px;}
        .total-info .total-value{font-size:2rem;font-weight:800;color:#0d47a1;}
        .alert-custom{border:none;border-radius:12px;padding:1rem 1.25rem;box-shadow:0 4px 12px rgba(0,0,0,.05);}
        .alert-success-custom{background:#d1e7dd;color:#0f5132;border-left:4px solid var(--success);}
        .alert-danger-custom{background:#f8d7da;color:#842029;border-left:4px solid var(--danger);}
        .alert-info-custom{background:#d1ecf1;color:#055160;border-left:4px solid var(--info);}
        .alert-warning-custom{background:#fff3cd;color:#664d00;border-left:4px solid var(--warning);}
        .table-history{border:none;border-radius:16px;overflow:hidden;box-shadow:0 4px 12px rgba(0,0,0,.05);}
        .table-history thead{background:var(--primary-dark);color:#fff;}
        .table-history thead th{border:none;padding:1rem;font-weight:700;font-size:.8rem;text-transform:uppercase;letter-spacing:.5px;}
        .table-history tbody tr{border-bottom:1px solid #e9ecef;}
        .table-history tbody tr:hover{background:#f8f9fa;}
        .table-history tbody td{border:none;padding:1rem;vertical-align:middle;}
        .month-badge{font-size:.75rem;font-weight:700;text-transform:uppercase;letter-spacing:.5px;padding:5px 10px;border-radius:8px;text-align:center;background:#f8f9fa;}
        .status-badge-sm{font-size:.7rem;padding:5px 12px;border-radius:20px;font-weight:700;}
        .status-lunas-sm{background:#d1e7dd;color:#0f5132;}
        .status-belum-sm{background:#f8d7da;color:#842029;}
        .status-pending-sm{background:#fff3cd;color:#664d00;}
        .metode-badge-sm{font-size:.7rem;padding:4px 10px;border-radius:8px;font-weight:700;text-transform:uppercase;}
        .metode-qris{background:#e3f2fd;color:#0d47a1;}
        .metode-tunai{background:#f1f8e9;color:#33691e;}
        .footer-text{color:var(--text-muted);font-size:.8rem;text-align:center;padding:1rem;margin-top:2rem;}
        @media(max-width:576px){.container{max-width:100%;padding:0 1rem;}.card-body-custom{padding:1.25rem;}.qris-container{max-width:220px;min-height:220px;}}
                .drop-zone {
            border: 2px dashed #adb5bd;
            border-radius: 10px;
            padding: 20px;
            text-align: center;
            background-color: #f8f9fa;
            cursor: pointer;
            transition: all 0.2s ease;
        }
        .drop-zone.dragover {
            background-color: #e9ecef;
            border-color: var(--primary-dark);
        }
        .drop-zone input[type="file"] {
            display: none;
        }
    </style>
</head>
<body>
    <nav class="navbar navbar-dark navbar-custom py-3 shadow-sm">
        <div class="container d-flex justify-content-between align-items-center flex-wrap gap-2">
            <span class="navbar-brand mb-0 d-flex align-items-center" style="font-size:15px;">
                <img src="data:image/jpeg;base64,<?= base64_encode(file_get_contents(__DIR__ . '/assets/Logo_Tapak_Suci_Galunggung.jpeg')); ?>" alt="Logo" class="rounded-circle me-2" style="width: 32px; height: 32px; object-fit: cover;">
                KARTU SPP DIGITAL SISWA
            </span>
            <?php if ($isAdmin): ?>
                <div class="d-flex gap-2 flex-wrap">
                    <a href="verifikasi.php" class="btn btn-outline-warning btn-sm"><i class="bi bi-file-earmark-check me-1"></i> Verifikasi Bukti</a>
                    <a href="index.php" class="btn btn-warning btn-sm fw-semibold rounded-pill px-3"><i class="bi bi-arrow-left me-1"></i> Dashboard Admin</a>
                    <a href="logout.php" class="btn btn-danger btn-sm"><i class="bi bi-box-arrow-right me-1"></i> Keluar</a>
                </div>
            <?php else: ?>
                <a href="logout.php" class="btn btn-light btn-sm fw-semibold rounded-pill px-3 text-danger border-danger"><i class="bi bi-box-arrow-left me-1"></i> Kembali ke Login</a>
            <?php endif; ?>
        </div>
    </nav>

    <div class="container my-4" style="max-width:700px;">
        <?php if ($upload_message): ?>
            <div class="alert alert-custom alert-<?= $upload_message_type === 'success' ? 'success-custom' : ($upload_message_type === 'danger' ? 'danger-custom' : ($upload_message_type === 'warning' ? 'warning-custom' : 'info-custom')); ?> fade show shadow-sm" role="alert">
                <i class="bi bi-<?= $upload_message_type === 'success' ? 'check-circle' : ($upload_message_type === 'danger' ? 'exclamation-triangle' : ($upload_message_type === 'warning' ? 'exclamation-triangle' : 'info-circle')); ?> me-2"></i>
                <?= htmlspecialchars($upload_message); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <!-- Info Siswa -->
        <div class="card card-spp bg-white mb-4">
            <div class="card-body-custom">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <div>
                        <span class="text-muted small text-uppercase fw-bold d-block mb-1">Nama Lengkap Siswa</span>
                        <h3 class="fw-bold text-dark mb-1"><?= htmlspecialchars($nama_siswa); ?></h3>
                        <span class="badge bg-dark rounded-pill px-3 py-2">Nomor ID: #<?= htmlspecialchars($no_siswa); ?></span>
                    </div>
                    <div class="text-end">
                        <span class="text-muted small text-uppercase fw-bold d-block mb-1">Total Dana Masuk (<?= $tahun_aktif; ?>)</span>
                        <h4 class="fw-bold text-success m-0">Rp <?= number_format($total_dibayar, 0, ',', '.'); ?></h4>
                    </div>
                </div>
            </div>
        </div>

        <!-- QRIS -->
        <div class="card card-spp bg-white mb-4">
            <div class="card-header-custom">
                <h6><i class="bi bi-qr-code me-2"></i>Pembayaran QRIS</h6>
            </div>
            <div class="card-body-custom text-center">
                <?php if ($qrImageExists): ?>
                    <div class="qris-container">
                        <img src="<?= htmlspecialchars($qrImageUrl); ?>" alt="QRIS">
                    </div>
                    <div class="text-muted small">Scan QRIS di atas untuk pembayaran.</div>
                    <div class="mt-3">
                        <a href="<?= htmlspecialchars($qrImageUrl); ?>" download="QRIS_Tapak_Suci_Galunggung.png" class="btn btn-outline-warning btn-sm">
                            <i class="bi bi-download me-1"></i> Unduh QRIS
                        </a>
                    </div>
                <?php else: ?>
                    <div class="qris-empty-state">
                        <i class="bi bi-qr-code"></i>
                        <div style="font-weight:700;color:var(--text-dark);margin-top:.75rem;">QRIS Belum Dikonfigurasi</div>
                        <div class="text-muted small">Admin: letakkan gambar QRIS di <code>assets/qris.jpeg</code>.</div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Upload Bukti -->
        <div class="card card-spp bg-white mb-4">
            <div class="card-header-custom">
                <h6><i class="bi bi-upload me-2"></i>Upload Bukti Transfer</h6>
            </div>
            <div class="card-body-custom">
                <form method="POST" action="" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="upload_bukti">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token); ?>">

                    <div class="row g-3">
                        <!-- Pilih Bulan -->
                        <div class="col-12">
                            <label class="form-label">Pilih Bulan Iuran</label>
                            <div class="bulan-grid">
                                <?php foreach ($list_bulan as $idx => $b):
                                    $is_lunas = isset($payment_history[$b]);
                                    $is_pending = isset($pending_bulan[$b]);
                                    $disabled = $is_lunas || $is_pending;
                                ?>
                                    <div class="bulan-item <?= $disabled ? 'disabled' : ''; ?>">
                                        <div class="form-check">
                                            <input class="form-check-input bulanCheck" type="checkbox"
                                                name="bulan_bayar[]" value="<?= htmlspecialchars($b); ?>"
                                                id="bulan<?= $idx; ?>" <?= $disabled ? 'disabled' : ''; ?>>
                                            <label class="form-check-label" for="bulan<?= $idx; ?>">
                                                <?= substr($b, 0, 3); ?>
                                                <?php if ($is_lunas): ?><br><small class="text-success">Lunas</small><?php endif; ?>
                                                <?php if ($is_pending): ?><br><small class="text-warning">Pending</small><?php endif; ?>
                                            </label>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <!-- Pilih Nominal (Dropdown) -->
                        <div class="col-12 col-md-6">
                            <label class="form-label">Nominal / Bulan (Rp)</label>
                            <select name="nominal_per_bulan" class="form-select form-control" required>
                                <option value="">-- Pilih Nominal --</option>
                                <option value="40000">Rp 40.000</option>
                                <option value="50000">Rp 50.000</option>
                                <option value="60000">Rp 60.000</option>
                            </select>
                        </div>

                        <!-- File Bukti (Drag and Drop) -->
<div class="col-12 col-md-6">
    <label class="form-label">File Bukti (JPG/PNG/WEBP/PDF, max 5MB)</label>
    <div class="drop-zone" id="dropZoneWali">
        <i class="bi bi-cloud-arrow-up fs-2 text-muted"></i>
        <div class="text-muted mt-2" id="fileNameDisplay">Tarik file ke sini atau <strong>Klik untuk memilih</strong></div>
        <input type="file" name="bukti_file" id="fileInputWali" accept=".jpg,.jpeg,.png,.webp,.pdf" required>
    </div>
</div>

                        <!-- Total Info -->
                        <div class="col-12">
                            <div class="total-info">
                                <div class="total-label">Total Pembayaran</div>
                                <div class="total-value" id="totalNominalDisplay">Rp 0</div>
                                <div style="font-size:.75rem;color:#1565c0;">untuk <span id="bulanCountDisplay">0</span> bulan</div>
                            </div>
                        </div>

                        <!-- Tombol Upload -->
                        <div class="col-12">
                            <button type="submit" class="btn btn-primary w-100 fw-semibold py-2"><i class="bi bi-cloud-arrow-up me-1"></i> Kirim Bukti Transfer</button>
                        </div>
                    </div>

                    <div class="alert alert-info-custom mt-3">
                        <i class="bi bi-info-circle me-1"></i>
                        Bukti akan masuk <strong>antrean verifikasi</strong>. Admin akan menyetujui dan menandai lunas.
                    </div>
                </form>
            </div>
        </div>

        <!-- Riwayat -->
        <div class="card card-spp bg-white">
            <div class="card-header-custom">
                <h6><i class="bi bi-clock-history me-2"></i>Riwayat Pembayaran (<?= $tahun_aktif; ?>)</h6>
            </div>
            <div class="card-body-custom p-0">
                <div class="table-responsive">
                    <table class="table-history table mb-0">
                        <thead>
                            <tr>
                                <th style="width:150px;">Bulan</th>
                                <th>Status</th>
                                <th class="text-end" style="width:150px;">Nominal</th>
                                <th class="text-center" style="width:110px;">Metode</th>
                                <th class="text-center" style="width:130px;">Tanggal</th>
                                <?php if ($isAdmin): ?>
                                    <th class="text-center" style="width:120px;">Bukti</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($list_bulan as $bulan):
                                $is_lunas = isset($payment_history[$bulan]);
                                $is_pending = isset($pending_bulan[$bulan]);
                            ?>
                                <tr class="<?= $is_lunas ? 'bg-light' : ''; ?>">
                                    <td class="month-badge"><?= $bulan; ?></td>
                                    <td>
                                        <?php if ($is_lunas): ?>
                                            <span class="status-badge-sm status-lunas-sm"><i class="bi bi-check-circle-fill me-1"></i> LUNAS</span>
                                        <?php elseif ($is_pending): ?>
                                            <span class="status-badge-sm status-pending-sm"><i class="bi bi-hourglass-split me-1"></i> MENUNGGU</span>
                                        <?php else: ?>
                                            <span class="status-badge-sm status-belum-sm"><i class="bi bi-x-circle-fill me-1"></i> BELUM</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end fw-bold">
                                        Rp <?= $is_lunas ? number_format($payment_history[$bulan]['nominal'], 0, ',', '.') : '0'; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($is_lunas): ?>
                                            <span class="metode-badge-sm metode-<?= strtolower($payment_history[$bulan]['metode']); ?>"><?= htmlspecialchars($payment_history[$bulan]['metode']); ?></span>
                                        <?php else: ?><span class="text-muted small">-</span><?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($is_lunas): ?>
                                            <span class="text-muted small"><?= date('d/m/Y', strtotime($payment_history[$bulan]['tanggal'])); ?></span>
                                        <?php else: ?><span class="text-muted small">-</span><?php endif; ?>
                                    </td>
                                    <?php if ($isAdmin): ?>
                                        <td class="text-center">
                                            <?php if ($is_lunas && !empty($payment_history[$bulan]['bukti'])): ?>
                                                <a href="<?= htmlspecialchars($payment_history[$bulan]['bukti']); ?>" target="_blank" class="btn btn-sm btn-outline-primary"><i class="bi bi-file-earmark-image"></i></a>
                                            <?php else: ?><span class="text-muted small">-</span><?php endif; ?>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <p class="footer-text">Sistem Pencatatan Otomatis Real-time Terintegrasi Core Cloud Sheets</p>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        const bulanChecks = document.querySelectorAll('.bulanCheck');
        const nominalInput = document.querySelector('select[name="nominal_per_bulan"]'); // Ubah ke select
        const totalDisplay = document.getElementById('totalNominalDisplay');
        const countDisplay = document.getElementById('bulanCountDisplay');

        function hitungTotal() {
            let checked = 0;
            bulanChecks.forEach(cb => { if (cb.checked) checked++; });
            const nominal = parseInt(nominalInput.value) || 0;
            const total = checked * nominal;
            countDisplay.textContent = checked;
            totalDisplay.textContent = 'Rp ' + total.toLocaleString('id-ID');
        }
        bulanChecks.forEach(cb => cb.addEventListener('change', hitungTotal));
        nominalInput.addEventListener('change', hitungTotal); // Ubah ke 'change'
                // --- FITUR DRAG AND DROP (WALI) ---
        const dropZoneWali = document.getElementById('dropZoneWali');
        const fileInputWali = document.getElementById('fileInputWali');
        const fileNameDisplay = document.getElementById('fileNameDisplay');

        if (dropZoneWali) {
            dropZoneWali.addEventListener('click', () => fileInputWali.click());

            dropZoneWali.addEventListener('dragover', (e) => {
                e.preventDefault();
                dropZoneWali.classList.add('dragover');
            });

            dropZoneWali.addEventListener('dragleave', () => {
                dropZoneWali.classList.remove('dragover');
            });

            dropZoneWali.addEventListener('drop', (e) => {
                e.preventDefault();
                dropZoneWali.classList.remove('dragover');
                if (e.dataTransfer.files.length) {
                    fileInputWali.files = e.dataTransfer.files;
                    updateFileName();
                }
            });

            fileInputWali.addEventListener('change', updateFileName);

            function updateFileName() {
                if (fileInputWali.files.length > 0) {
                    fileNameDisplay.innerHTML = `<strong class="text-success"><i class="bi bi-check-circle"></i> ${fileInputWali.files[0].name}</strong>`;
                } else {
                    fileNameDisplay.innerHTML = 'Tarik file ke sini atau <strong>Klik untuk memilih</strong>';
                }
            }
        }
    </script>
</body>
</html>