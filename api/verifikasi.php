<?php
// ==============================================================================
// VERIFIKASI.PHP - Antrean Verifikasi Bukti Transfer (Admin only)
// ==============================================================================
date_default_timezone_set('Asia/Jakarta');

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");
header("X-Content-Type-Options: nosniff");
header("X-Frame-Options: DENY");

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/google-sheets-client.php';

require_admin(); // fix #16

$csrf_token = ensure_csrf_token();
$flash_message = get_flash();

// ==============================================================================
// POST HANDLERS
// ==============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        set_flash('Token keamanan tidak valid.');
        redirect('verifikasi.php');
    }

    $action = $_POST['action'] ?? '';

    // ---------- APPROVE ----------
    if ($action === 'approve_verif') {
        $idVerifikasi = clean_raw($_POST['id_verifikasi'] ?? '');
        $idSiswa      = clean_raw($_POST['id_siswa'] ?? '');
        $bulan        = clean_raw($_POST['bulan'] ?? '');
        $tahun        = clean_raw($_POST['tahun'] ?? '');
        $nominal      = (int)($_POST['nominal'] ?? 0);
        $metode       = clean_raw($_POST['metode'] ?? 'QRIS');
        $fileUrl      = clean_raw($_POST['file_url'] ?? '');

        if (!empty($idVerifikasi) && !empty($idSiswa) && !empty($bulan) && $nominal > 0) {
            // fix #28: cek transaksi existing, jangan sampai double
            $tx_raw = sheets_read('Transaksi_luran');
            $sudah_ada = false;
            if (!empty($tx_raw)) {
                foreach ($tx_raw as $i => $col) {
                    if ($i === 0 || empty($col[0])) continue;
                    if (trim($col[0]) === $idSiswa
                        && trim($col[1] ?? '') === $bulan
                        && trim($col[2] ?? '') == $tahun) {
                        $sudah_ada = true;
                        break;
                    }
                }
            }

            $timestamp = date('Y-m-d H:i:s');

            if ($sudah_ada) {
                // tetap update status verifikasi, tapi tidak append transaksi
                sheets_update_verification($idVerifikasi, 'Disetujui', 'Admin (system)', $timestamp);
                set_flash("Transaksi siswa #$idSiswa bulan $bulan sudah ada. Verifikasi ditandai disetujui tanpa duplikasi.");
            } else {
                // fix #5: simpan file_url ke kolom bukti
                sheets_append('Transaksi_luran', [
                    $idSiswa, $bulan, $tahun, $nominal, $timestamp, $metode, $fileUrl
                ]);
                sheets_update_verification($idVerifikasi, 'Disetujui', 'Admin (system)', $timestamp);
                set_flash("Bukti disetujui. Transaksi #$idSiswa bulan $bulan dicatat LUNAS.");
            }
            sheets_cache_clear();
        } else {
            set_flash('Data verifikasi tidak lengkap.');
        }
        rotate_csrf_token();
        redirect('verifikasi.php'); // fix #43: PRG
    }

    // ---------- REJECT ----------
    if ($action === 'reject_verif') {
        $idVerifikasi = clean_raw($_POST['id_verifikasi'] ?? '');
        $alasan = clean_raw($_POST['alasan'] ?? 'Ditolak oleh admin');

        if (!empty($idVerifikasi)) {
            sheets_update_verification($idVerifikasi, 'Ditolak', 'Admin (system)', date('Y-m-d H:i:s'));
            set_flash('Verifikasi ditolak. Alasan: ' . $alasan);
        } else {
            set_flash('ID verifikasi tidak valid.');
        }
        rotate_csrf_token();
        redirect('verifikasi.php'); // fix #43: PRG
    }

    rotate_csrf_token();
    redirect('verifikasi.php');
}

// ==============================================================================
// BACA ANTREAN
// ==============================================================================
$verif_raw = sheets_read_verification();
$list_verifikasi = [];

if (!empty($verif_raw)) {
    foreach ($verif_raw as $index => $row) {
        if ($index === 0 || empty($row[0])) continue;

        $id_verif      = trim($row[0]);
        $id_siswa      = trim($row[1] ?? '');
        $nama_siswa    = trim($row[2] ?? '-');
        $bulan         = trim($row[3] ?? '-');
        $tahun         = trim($row[4] ?? '-');
        $nominal       = (int)trim($row[5] ?? 0);
        $metode        = trim($row[6] ?? 'QRIS');
        $file_url      = trim($row[7] ?? '');
        $status        = trim($row[8] ?? 'Menunggu');
        $waktu_request = trim($row[9] ?? '-');

        $waktu_format = '-';
        if ($waktu_request !== '-' && !empty($waktu_request)) {
            $ts = strtotime(str_replace('/', '-', $waktu_request));
            $waktu_format = ($ts !== false) ? date('d M Y • H:i', $ts) . ' WIB' : $waktu_request;
        }

        $list_verifikasi[] = [
            'id_verif'      => $id_verif,
            'id_siswa'      => $id_siswa,
            'nama_siswa'    => $nama_siswa,
            'bulan'         => $bulan,
            'tahun'         => $tahun,
            'nominal'       => $nominal,
            'metode'        => $metode,
            'file_url'      => $file_url,
            'status'        => $status,
            'waktu_request' => $waktu_format,
        ];
    }
    $list_verifikasi = array_reverse($list_verifikasi);
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verifikasi Bukti Transfer - Tapak Suci</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <link rel="icon" type="image/jpeg" href="data:image/jpeg;base64,<?= base64_encode(file_get_contents(__DIR__ . '/assets/Logo_Tapak_Suci_Galunggung.jpeg')); ?>">
    <style>
        :root {
            --primary-dark:#8B0000; --primary-light:#a00000; --accent-gold:#FFD700;
            --bg-light:#f4f6f9; --text-dark:#212529; --text-muted:#6c757d;
        }
        body { background:var(--bg-light); font-family:'Segoe UI',system-ui,sans-serif; }
        .navbar-v { background:linear-gradient(135deg,var(--primary-dark),var(--primary-light));
            border-bottom:4px solid var(--accent-gold); box-shadow:0 4px 20px rgba(139,0,0,.3); }
        .navbar-brand { color:#fff!important; font-weight:700; text-transform:uppercase; }
        .card-verif { background:#fff; border:none; border-radius:16px;
            box-shadow:0 8px 24px rgba(0,0,0,.08); overflow:hidden; }
        .card-header-v { background:#fff; border-bottom:1px solid #e9ecef; padding:1rem 1.5rem; }
        .table-verif thead { background:#f8f9fa; }
        .table-verif thead th { border:none; padding:1rem; font-weight:600; font-size:.85rem;
            text-transform:uppercase; letter-spacing:.5px; color:var(--text-muted); }
        .table-verif tbody tr { border-bottom:1px solid #e9ecef; }
        .table-verif tbody tr:hover { background:#f8f9fa; }
        .table-verif tbody td { border:none; padding:1rem; vertical-align:middle; }
        .status-badge-sm { font-size:.75rem; padding:5px 12px; border-radius:20px; font-weight:600; }
        .st-menunggu { background:#fff3cd; color:#664d00; }
        .st-disetuju { background:#d1e7dd; color:#0f5132; }
        .st-ditolak  { background:#f8d7da; color:#842029; }
        .metode-badge { font-size:10px; padding:3px 8px; border-radius:6px;
            font-weight:600; text-transform:uppercase; }
        .m-qris { background:#e3f2fd; color:#0d47a1; }
        .m-tunai { background:#f1f8e9; color:#33691e; }
        .empty-state { text-align:center; padding:3rem 1rem; color:var(--text-muted); }
        .empty-state i { font-size:48px; color:#dee2e6; margin-bottom:1rem; }
        .alert-custom { border:none; border-radius:10px; padding:1rem 1.25rem;
            box-shadow:0 4px 12px rgba(0,0,0,.05); }
        .alert-success-custom { background:#d1e7dd; color:#0f5132; border-left:4px solid #198754; }
        .alert-danger-custom  { background:#f8d7da; color:#842029; border-left:4px solid #dc3545; }
        .alert-warning-custom { background:#fff3cd; color:#664d00; border-left:4px solid #ffc107; }
        .alert-info-custom    { background:#d1ecf1; color:#055160; border-left:4px solid #0dcaf0; }
        .footer-text { color:var(--text-muted); font-size:.8rem; text-align:center;
            padding:1rem; margin-top:1rem; }
        .modal .form-control[readonly] { background:#f8f9fa; }
    </style>
</head>
<body>
    <nav class="navbar navbar-dark navbar-v py-3 shadow-sm">
        <div class="container-fluid px-4 d-flex flex-wrap gap-2 align-items-center">
            <span class="navbar-brand mb-0 d-flex align-items-center" style="font-size:16px;">
                <i class="bi bi-file-earmark-check text-warning me-2"></i>
                ANTREAN VERIFIKASI BUKTI
            </span>
            <div class="d-flex gap-2 flex-wrap ms-auto">
                <a href="index.php" class="btn btn-outline-light btn-sm"><i class="bi bi-arrow-left me-1"></i> Dashboard</a>
                <a href="transaksi.php" class="btn btn-outline-light btn-sm"><i class="bi bi-list-stars me-1"></i> Log Transaksi</a>
                <a href="logout.php" class="btn btn-danger btn-sm"><i class="bi bi-box-arrow-right me-1"></i> Keluar</a>
            </div>
        </div>
    </nav>

    <div class="container py-4">
        <?php if ($flash_message): ?>
            <?php
            $flash_type = 'info-custom';
            $flash_icon = 'info-circle';
            if (stripos($flash_message, 'disetujui') !== false || stripos($flash_message, 'ditolak') !== false) {
                $flash_type = stripos($flash_message, 'ditolak') !== false ? 'warning-custom' : 'success-custom';
                $flash_icon = stripos($flash_message, 'ditolak') !== false ? 'exclamation-triangle' : 'check-circle';
            } elseif (stripos($flash_message, 'tidak valid') !== false || stripos($flash_message, 'tidak lengkap') !== false) {
                $flash_type = 'danger-custom';
                $flash_icon = 'exclamation-triangle';
            }
            ?>
            <div class="alert alert-custom alert-<?= $flash_type; ?> fade show shadow-sm" role="alert">
                <i class="bi bi-<?= $flash_icon; ?> me-2"></i><?= htmlspecialchars($flash_message); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <div class="card card-verif">
            <div class="card-header-v d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h6 class="mb-0 fw-bold text-dark"><i class="bi bi-clock-history me-2"></i>Permintaan Verifikasi Masuk</h6>
                <span class="badge bg-primary"><?= count($list_verifikasi); ?> Item</span>
            </div>
            <div class="card-body p-0">
                <?php if (empty($list_verifikasi)): ?>
                    <div class="empty-state">
                        <i class="bi bi-inbox"></i>
                        <h5 class="mt-3 mb-2">Tidak Ada Antrean Verifikasi</h5>
                        <p class="mb-0">Semua bukti transfer telah diproses.</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-verif table mb-0">
                            <thead>
                                <tr>
                                    <th style="width:150px;">Waktu</th>
                                    <th style="width:80px;">ID Siswa</th>
                                    <th class="text-start ps-4">Nama Siswa</th>
                                    <th style="width:150px;">Bulan / Tahun</th>
                                    <th class="text-end pe-4" style="width:130px;">Nominal</th>
                                    <th class="text-center" style="width:90px;">Metode</th>
                                    <th class="text-center" style="width:120px;">Bukti</th>
                                    <th class="text-center" style="width:120px;">Status</th>
                                    <th class="text-center" style="width:150px;">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($list_verifikasi as $v): ?>
                                    <tr>
                                        <td class="font-monospace text-muted" style="font-size:12px;"><?= htmlspecialchars($v['waktu_request']); ?></td>
                                        <td class="fw-bold text-secondary">#<?= htmlspecialchars($v['id_siswa']); ?></td>
                                        <td class="text-start fw-semibold text-dark ps-4"><?= htmlspecialchars($v['nama_siswa']); ?></td>
                                        <td><span class="badge bg-light text-dark border px-3 py-2 rounded-pill fw-medium"><?= htmlspecialchars($v['bulan']); ?> <?= htmlspecialchars($v['tahun']); ?></span></td>
                                        <td class="text-end fw-bold text-success pe-4">Rp <?= number_format($v['nominal'], 0, ',', '.'); ?></td>
                                        <td class="text-center">
                                            <span class="metode-badge <?= $v['metode'] === 'QRIS' ? 'm-qris' : 'm-tunai'; ?>"><?= htmlspecialchars($v['metode']); ?></span>
                                        </td>
                                        <td class="text-center">
                                            <?php if (!empty($v['file_url'])): ?>
                                                <button type="button" class="btn btn-sm btn-outline-primary btn-lihat-bukti" 
                                                    data-img="<?= htmlspecialchars($v['file_url']); ?>" 
                                                    data-bs-toggle="modal" 
                                                    data-bs-target="#modalBukti">
                                                    <i class="bi bi-file-earmark-image me-1"></i> Lihat
                                                </button>
                                            <?php else: ?>
                                                <span class="text-muted small">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center">
                                            <?php if ($v['status'] === 'Menunggu'): ?>
                                                <span class="status-badge-sm st-menunggu">Menunggu</span>
                                            <?php elseif ($v['status'] === 'Disetujui'): ?>
                                                <span class="status-badge-sm st-disetuju">Disetujui</span>
                                            <?php else: ?>
                                                <span class="status-badge-sm st-ditolak">Ditolak</span>
                                            <?php endif; ?>
                                        </td>
                                                                                <td class="text-center">
                                            <?php if ($v['status'] === 'Menunggu'): ?>
                                                <div class="d-flex justify-content-center gap-2">
                                                    <button type="button" class="btn btn-sm btn-success btn-approve"
                                                        data-id="<?= htmlspecialchars($v['id_verif']); ?>"
                                                        data-siswa="<?= htmlspecialchars($v['id_siswa']); ?>"
                                                        data-nama="<?= htmlspecialchars($v['nama_siswa']); ?>"
                                                        data-bulan="<?= htmlspecialchars($v['bulan']); ?>"
                                                        data-tahun="<?= htmlspecialchars($v['tahun']); ?>"
                                                        data-nominal="<?= $v['nominal']; ?>"
                                                        data-metode="<?= htmlspecialchars($v['metode']); ?>"
                                                        data-file="<?= htmlspecialchars($v['file_url']); ?>"
                                                        data-bs-toggle="modal" data-bs-target="#modalApprove">
                                                        <i class="bi bi-check-circle me-1"></i>ACC
                                                    </button>
                                                    <button type="button" class="btn btn-sm btn-danger btn-reject"
                                                        data-id="<?= htmlspecialchars($v['id_verif']); ?>"
                                                        data-bs-toggle="modal" data-bs-target="#modalReject">
                                                        <i class="bi bi-x-circle me-1"></i>Tolak
                                                    </button>
                                                </div>
                                            <?php else: ?>
                                                <span class="text-muted small"><?= htmlspecialchars($v['status']); ?></span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <p class="footer-text">Sistem Pencatatan Otomatis Real-time Terintegrasi Core Cloud Sheets</p>
    </div>

    <!-- Modal Lihat Bukti -->
    <div class="modal fade" id="modalBukti" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content border-0 rounded-4 shadow">
                <div class="modal-header bg-dark text-white rounded-top-4">
                    <h5 class="modal-title fw-bold"><i class="bi bi-image me-2"></i>Bukti Transfer</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body text-center p-3" style="background-color:#f8f9fa;">
                    <!-- Tag img akan diisi oleh JavaScript -->
                    <img id="imgBukti" src="" alt="Bukti Transfer" class="img-fluid rounded" style="max-height: 70vh; object-fit: contain;">
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Approve -->
    <div class="modal fade" id="modalApprove" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content border-0 rounded-4 shadow" method="POST" action="">
                <input type="hidden" name="action" value="approve_verif">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token); ?>">
                <input type="hidden" name="id_verifikasi" id="vaIdVerifikasi">
                <input type="hidden" name="id_siswa" id="vaIdSiswa">
                <input type="hidden" name="bulan" id="vaBulan">
                <input type="hidden" name="tahun" id="vaTahun">
                <input type="hidden" name="nominal" id="vaNominal">
                <input type="hidden" name="metode" id="vaMetode">
                <input type="hidden" name="file_url" id="vaFileUrl">
                <div class="modal-header bg-success text-white rounded-top-4">
                    <h5 class="modal-title fw-bold"><i class="bi bi-check-circle me-2"></i>Setujui Verifikasi</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-4">
                    <p class="mb-3">Yakin menyetujui bukti transfer berikut?</p>
                    <div class="row g-3">
                        <div class="col-6">
                            <label class="form-label small fw-semibold">ID Siswa</label>
                            <input type="text" class="form-control" id="vaDisplayIdSiswa" readonly>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Nama Siswa</label>
                            <input type="text" class="form-control" id="vaDisplayNama" readonly>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Bulan / Tahun</label>
                            <input type="text" class="form-control" id="vaDisplayBulan" readonly>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Nominal</label>
                            <input type="text" class="form-control" id="vaDisplayNominal" readonly>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Metode</label>
                            <input type="text" class="form-control" id="vaDisplayMetode" readonly>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Bukti</label>
                            <div id="vaDisplayBukti"></div>
                        </div>
                    </div>
                    <div class="alert alert-info mt-3 mb-0">
                        <i class="bi bi-info-circle me-1"></i>
                        Setelah disetujui, transaksi dicatat ke <strong>Log Transaksi</strong> beserta URL bukti. Siswa ditandai LUNAS untuk bulan tersebut.
                    </div>
                </div>
                <div class="modal-footer border-0">
                    <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-success btn-sm fw-semibold"><i class="bi bi-check-circle me-1"></i> Ya, Setujui</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Reject -->
    <div class="modal fade" id="modalReject" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content border-0 rounded-4 shadow" method="POST" action="">
                <input type="hidden" name="action" value="reject_verif">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token); ?>">
                <input type="hidden" name="id_verifikasi" id="vrIdVerifikasi">
                <div class="modal-header bg-danger text-white rounded-top-4">
                    <h5 class="modal-title fw-bold"><i class="bi bi-x-circle me-2"></i>Tolak Verifikasi</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-4">
                    <p class="mb-3">Masukkan alasan penolakan:</p>
                    <textarea name="alasan" class="form-control" rows="3" placeholder="Contoh: Gambar bukti tidak jelas / nominal tidak sesuai" required></textarea>
                </div>
                <div class="modal-footer border-0">
                    <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-danger btn-sm fw-semibold"><i class="bi bi-x-circle me-1"></i> Ya, Tolak</button>
                </div>
            </form>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        document.querySelectorAll('.btn-approve').forEach(btn => {
            btn.addEventListener('click', function() {
                document.getElementById('vaIdVerifikasi').value = this.getAttribute('data-id');
                document.getElementById('vaIdSiswa').value = this.getAttribute('data-siswa');
                document.getElementById('vaBulan').value = this.getAttribute('data-bulan');
                document.getElementById('vaTahun').value = this.getAttribute('data-tahun');
                document.getElementById('vaNominal').value = this.getAttribute('data-nominal');
                document.getElementById('vaMetode').value = this.getAttribute('data-metode');
                document.getElementById('vaFileUrl').value = this.getAttribute('data-file');

                document.getElementById('vaDisplayIdSiswa').value = '#' + this.getAttribute('data-siswa');
                document.getElementById('vaDisplayNama').value = this.getAttribute('data-nama');
                document.getElementById('vaDisplayBulan').value = this.getAttribute('data-bulan') + ' ' + this.getAttribute('data-tahun');
                document.getElementById('vaDisplayNominal').value = 'Rp ' + parseInt(this.getAttribute('data-nominal')).toLocaleString('id-ID');
                document.getElementById('vaDisplayMetode').value = this.getAttribute('data-metode');

                const file = this.getAttribute('data-file');
                const buktiEl = document.getElementById('vaDisplayBukti');
                if (file) {
                    buktiEl.innerHTML = '<button type="button" class="btn btn-sm btn-outline-primary btn-lihat-bukti" data-img="' + file + '" data-bs-toggle="modal" data-bs-target="#modalBukti"><i class="bi bi-file-earmark-image me-1"></i> Lihat Bukti</button>';
                } else {
                    buktiEl.innerHTML = '<span class="text-muted small">Tidak ada file</span>';
                }
            });
        });

        document.querySelectorAll('.btn-reject').forEach(btn => {
            btn.addEventListener('click', function() {
                document.getElementById('vrIdVerifikasi').value = this.getAttribute('data-id');
            });
        });

        // Fitur Modal Lihat Bukti (Termasuk yang di dalam Modal Approve)
        document.addEventListener('click', function(e) {
            if (e.target && e.target.closest('.btn-lihat-bukti')) {
                const imgSrc = e.target.closest('.btn-lihat-bukti').getAttribute('data-img');
                document.getElementById('imgBukti').src = imgSrc;
            }
        });

        // Cleanup modal backdrop
        document.querySelectorAll('.modal').forEach(modal => {
            modal.addEventListener('hidden.bs.modal', function() {
                document.querySelectorAll('.modal-backdrop').forEach(b => b.remove());
                document.body.classList.remove('modal-open');
                document.body.style.overflow = '';
                document.body.style.paddingRight = '';
            });
        });
    </script>
</body>
</html>