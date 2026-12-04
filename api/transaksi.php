<?php
// ==============================================================================
// TRANSAKSI.PHP - Log Transaksi Iuran (Admin only)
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

$siswa_raw = sheets_read('Master_siswa');
$transaksi_raw = sheets_read('Transaksi_luran');

$siswa_map = [];
if (!empty($siswa_raw)) {
    foreach ($siswa_raw as $index => $s) {
        if ($index === 0 || empty($s[0])) continue;
        $siswa_map[trim($s[0])] = [
            'nama' => trim($s[1] ?? 'Tanpa Nama'),
            'status' => trim($s[2] ?? 'Aktif')
        ];
    }
}

$list_transaksi = [];
if (!empty($transaksi_raw)) {
    foreach ($transaksi_raw as $index => $tx) {
        if ($index === 0 || empty($tx[0])) continue;

        $id_siswa = trim($tx[0]);
        $bulan    = trim($tx[1] ?? '-');
        $tahun    = trim($tx[2] ?? '-');
        $nominal  = (int)trim($tx[3] ?? 0);
        $waktu    = trim($tx[4] ?? '-');
        $metode   = trim($tx[5] ?? 'TUNAI');
        $bukti_url = trim($tx[6] ?? '');

        $tanggal_format = '-';
        if ($waktu !== '-' && !empty($waktu)) {
            $ts = strtotime(str_replace('/', '-', $waktu));
            $tanggal_format = ($ts !== false) ? date('d M Y • H:i', $ts) . ' WIB' : $waktu;
        }

        $siswaInfo = $siswa_map[$id_siswa] ?? ['nama' => 'Siswa Non-Aktif', 'status' => 'Tidak Diketahui'];

        $list_transaksi[] = [
            'tanggal'    => $tanggal_format,
            'id_siswa'   => $id_siswa,
            'nama_siswa' => $siswaInfo['nama'],
            // fix #31: $siswa_status tidak dipakai di UI -> dihapus
            'periode'    => "$bulan $tahun",
            'nominal'    => $nominal,
            'metode'     => $metode,
            'bukti_url'  => $bukti_url,
        ];
    }
    $list_transaksi = array_reverse($list_transaksi);
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Log Transaksi Iuran - Tapak Suci</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <link rel="icon" type="image/jpeg" href="assets/Logo_Tapak_Suci_Galunggung.jpeg">
    <style>
        :root {
            --primary-dark:#8B0000; --primary-light:#a00000; --accent-gold:#FFD700;
            --bg-light:#f4f6f9; --text-dark:#212529; --text-muted:#6c757d;
        }
        body { background:var(--bg-light); font-family:'Segoe UI',system-ui,sans-serif; }
        .navbar-tx { background:linear-gradient(135deg,var(--primary-dark),var(--primary-light));
            border-bottom:4px solid var(--accent-gold); box-shadow:0 4px 20px rgba(139,0,0,.3); }
        .navbar-brand { color:#fff!important; font-weight:700; text-transform:uppercase; }
        .card-table { background:#fff; border:none; border-radius:16px;
            box-shadow:0 8px 24px rgba(0,0,0,.08); overflow:hidden; }
        .card-header-tx { background:#fff; border-bottom:1px solid #e9ecef; padding:1rem 1.5rem; }
        .table-tx thead { background:#f8f9fa; }
        .table-tx thead th { border:none; padding:1rem; font-weight:600; font-size:.85rem;
            text-transform:uppercase; letter-spacing:.5px; color:var(--text-muted); }
        .table-tx tbody tr { border-bottom:1px solid #e9ecef; transition:background .2s; }
        .table-tx tbody tr:hover { background:#f8f9fa; }
        .table-tx tbody td { border:none; padding:1rem; vertical-align:middle; }
        .search-box { background:#fff; border:1px solid #dee2e6; border-radius:10px; padding:.5rem 1rem; }
        .search-box:focus { border-color:var(--primary-dark); box-shadow:0 0 0 .2rem rgba(139,0,0,.15); }
        .metode-badge { font-size:10px; padding:3px 8px; border-radius:6px;
            font-weight:600; text-transform:uppercase; }
        .m-qris { background:#e3f2fd; color:#0d47a1; }
        .m-tunai { background:#f1f8e9; color:#33691e; }
        .empty-state { text-align:center; padding:3rem 1rem; color:var(--text-muted); }
        .empty-state i { font-size:48px; color:#dee2e6; margin-bottom:1rem; }
        .footer-text { color:var(--text-muted); font-size:.8rem; text-align:center;
            padding:1rem; margin-top:1rem; }
    </style>
</head>
<body>
    <nav class="navbar navbar-dark navbar-tx py-3 shadow-sm">
        <div class="container-fluid px-4 d-flex flex-wrap gap-2 align-items-center">
            <span class="navbar-brand mb-0 d-flex align-items-center" style="font-size:16px;">
                <i class="bi bi-journal-text text-warning me-2"></i>
                JURNAL BUKU KAS TRANSAKSI
            </span>
            <div class="d-flex gap-2 flex-wrap ms-auto">
                <a href="index.php" class="btn btn-outline-light btn-sm"><i class="bi bi-grid-1x2-fill me-1"></i> Dashboard</a>
                <a href="verifikasi.php" class="btn btn-outline-warning btn-sm"><i class="bi bi-file-earmark-check me-1"></i> Verifikasi</a>
                <a href="logout.php" class="btn btn-danger btn-sm"><i class="bi bi-box-arrow-right me-1"></i> Keluar</a>
            </div>
        </div>
    </nav>

    <div class="container py-4">
        <div class="row mb-4 g-2">
            <div class="col-12">
                <div class="input-group search-box">
                    <span class="input-group-text bg-white border-end-0"><i class="bi bi-search text-muted"></i></span>
                    <input type="text" id="txSearchInput" class="form-control border-start-0" placeholder="Cari tanggal, ID, nama siswa, periode, atau metode...">
                </div>
            </div>
        </div>

        <div class="card card-table">
            <div class="card-header-tx d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h6 class="mb-0 fw-bold text-dark"><i class="bi bi-journal-text me-2"></i>Log Transaksi Iuran</h6>
                <span class="badge bg-primary"><?= count($list_transaksi); ?> Transaksi</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <?php if (!empty($list_transaksi)): ?>
                        <table class="table table-tx table mb-0" id="txTable">
                            <thead>
                                <tr>
                                    <th style="width:200px;">Waktu Transaksi</th>
                                    <th style="width:90px;">ID Siswa</th>
                                    <th class="text-start ps-4">Nama Lengkap Siswa</th>
                                    <th style="width:160px;">Periode Iuran</th>
                                    <th class="text-end pe-4" style="width:140px;">Nominal</th>
                                    <th class="text-center" style="width:100px;">Metode</th>
                                    <th class="text-center" style="width:130px;">Bukti</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($list_transaksi as $tx): ?>
                                    <tr>
                                        <td class="font-monospace text-muted" style="font-size:13px;"><?= htmlspecialchars($tx['tanggal']); ?></td>
                                        <td class="fw-bold text-secondary">#<?= htmlspecialchars($tx['id_siswa']); ?></td>
                                        <td class="text-start fw-semibold text-dark ps-4"><?= htmlspecialchars($tx['nama_siswa']); ?></td>
                                        <td><span class="badge bg-light text-dark border px-3 py-2 rounded-pill fw-medium"><?= htmlspecialchars($tx['periode']); ?></span></td>
                                        <td class="text-end fw-bold text-success pe-4">Rp <?= number_format($tx['nominal'], 0, ',', '.'); ?></td>
                                        <td class="text-center">
                                            <span class="metode-badge <?= $tx['metode'] === 'QRIS' ? 'm-qris' : 'm-tunai'; ?>"><?= htmlspecialchars($tx['metode']); ?></span>
                                        </td>
                                        <td class="text-center">
                                            <?php if (!empty($tx['bukti_url'])): ?>
                                                <a href="<?= htmlspecialchars($tx['bukti_url']); ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary"><i class="bi bi-file-earmark-image me-1"></i> Lihat</a>
                                            <?php else: ?>
                                                <span class="text-muted small">-</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php else: ?>
                        <div class="empty-state">
                            <i class="bi bi-journal-text"></i>
                            <h5 class="mt-3 mb-2">Belum Ada Transaksi</h5>
                            <p class="mb-0">Belum ada riwayat transaksi iuran yang tercatat.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <p class="footer-text">Sistem Pencatatan Otomatis Real-time Terintegrasi Core Cloud Sheets</p>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        document.getElementById('txSearchInput').addEventListener('keyup', function() {
            const filter = this.value.toLowerCase();
            document.querySelectorAll('#txTable tbody tr').forEach(row => {
                const date = row.cells[0]?.textContent.toLowerCase() || '';
                const id = row.cells[1]?.textContent.toLowerCase() || '';
                const name = row.cells[2]?.textContent.toLowerCase() || '';
                const periode = row.cells[3]?.textContent.toLowerCase() || '';
                row.style.display = (date.includes(filter) || id.includes(filter) || name.includes(filter) || periode.includes(filter)) ? '' : 'none';
            });
        });
    </script>
</body>
</html>