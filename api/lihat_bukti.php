<?php
// ==============================================================================
// LIHAT_BUKTI.PHP - Menampilkan bukti transfer berdasarkan ID verifikasi
// ==============================================================================
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/google-sheets-client.php';

require_admin();

$idVerif = trim($_GET['id'] ?? '');
if (empty($idVerif)) {
    http_response_code(400);
    die("ID verifikasi tidak ditemukan.");
}

// Cari file_url di Google Sheets (Verifikasi_luran)
$verif_raw = sheets_read_verification();
$fileUrl = '';

if (!empty($verif_raw)) {
    foreach ($verif_raw as $i => $row) {
        if ($i === 0 || empty($row[0])) continue;
        if (trim($row[0]) === $idVerif) {
            $fileUrl = trim($row[7] ?? ''); // kolom ke-7 (index 7) = file_url
            break;
        }
    }
}

if (empty($fileUrl)) {
    http_response_code(404);
    die("Bukti transfer tidak ditemukan.");
}

// Jika berupa URL biasa (http/https), redirect langsung
if (preg_match('#^https?://#i', $fileUrl)) {
    header('Location: ' . $fileUrl);
    exit;
}

// Jika berupa Base64 Data URI, tampilkan sebagai gambar dalam HTML
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bukti Transfer - <?= htmlspecialchars($idVerif); ?></title>
    <style>
        html, body {
            margin: 0;
            padding: 0;
            height: 100%;
            background: #111;
            display: flex;
            justify-content: center;
            align-items: center;
        }
        img {
            max-width: 100%;
            max-height: 100vh;
            object-fit: contain;
            border-radius: 8px;
        }
        .fallback {
            color: #fff;
            font-family: sans-serif;
            text-align: center;
            padding: 2rem;
        }
    </style>
</head>
<body>
    <img src="<?= htmlspecialchars($fileUrl); ?>" alt="Bukti Transfer"
         onerror="this.style.display='none'; document.getElementById('err').style.display='block';">
    <div id="err" class="fallback" style="display:none;">
        Gagal memuat gambar bukti.
    </div>
</body>
</html>