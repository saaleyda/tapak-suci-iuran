<?php
// ==============================================================================
// KONFIGURASI UTAMA KONEKSI GOOGLE SHEETS & DRIVE (APPS SCRIPT)
// ==============================================================================
// Prioritas 1: Environment Variable Vercel
// Prioritas 2: Environment Variable System
// Prioritas 3: Manual URL (Nilai Default)
$script_url = getenv('GOOGLE_SCRIPT_URL') ?: ($_ENV['GOOGLE_SCRIPT_URL'] ?? null) ?: 'https://script.google.com/macros/s/AKfycbxElHI7NAvE3KeojdYdC8TvV6O8M2iomKgxKYAT1HYMdIHfYLmwY3yrDQhRkfpnbfHlFQ/exec';

define('WEB_APP_URL', $script_url);

// ==============================================================================
// TRANSIENT CACHE BERBASIS FILE (/tmp) - 45 DETIK
// ==============================================================================
if (!defined('SHEETS_CACHE_TTL')) {
    define('SHEETS_CACHE_TTL', 300); // detik
}
if (!defined('SHEETS_CACHE_DIR')) {
    $tmpDir = function_exists('sys_get_temp_dir') ? sys_get_temp_dir() : '/tmp';
    if (empty($tmpDir)) { $tmpDir = '/tmp'; }
    define('SHEETS_CACHE_DIR', $tmpDir);
}

/**
 * Bangun path file cache untuk satu nama sheet/range.
 */
function sheets_cache_file($range) {
    $dir = rtrim(SHEETS_CACHE_DIR, "/\\");
    return $dir . DIRECTORY_SEPARATOR . 'sheets_cache_' . md5((string)$range) . '.json';
}

/**
 * Hapus cache. Jika $range null -> hapus SEMUA cache sheets_*.
 */
function sheets_cache_clear($range = null) {
    if ($range !== null) {
        $file = sheets_cache_file($range);
        if (is_file($file)) { @unlink($file); }
        return;
    }
    $dir = rtrim(SHEETS_CACHE_DIR, "/\\");
    $files = @glob($dir . DIRECTORY_SEPARATOR . 'sheets_cache_*.json');
    if (is_array($files)) {
        foreach ($files as $f) { @unlink($f); }
    }
}

/**
 * Fungsi untuk membaca data dari sheet (dengan transient file cache 45 detik)
 * Mengembalikan array 2D ([[header], [row1], ...]) atau [] jika gagal/kosong.
 */
function sheets_read($range) {
    $cache_file = sheets_cache_file($range);

    // 1. Coba baca dari transient cache jika masih segar (< 45 detik)
    if (is_file($cache_file)) {
        $age = time() - (int)@filemtime($cache_file);
        if ($age >= 0 && $age < SHEETS_CACHE_TTL) {
            $cached = @file_get_contents($cache_file);
            if ($cached !== false) {
                $decoded_cache = json_decode($cached, true);
                if (is_array($decoded_cache) && isset($decoded_cache['values']) && is_array($decoded_cache['values'])) {
                    return $decoded_cache['values'];
                }
                @unlink($cache_file);
            }
        }
    }

    // 2. Cache kedaluwarsa / tidak ada -> ambil dari Google Apps Script
    $url = WEB_APP_URL . '?sheet=' . urlencode($range) . '&time=' . time();
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    $response = curl_exec($ch);
    if (curl_errno($ch)) {
        curl_close($ch);
        // Fallback: cache basi jika ada
        if (is_file($cache_file)) {
            $stale = @file_get_contents($cache_file);
            if ($stale !== false) {
                $decoded_stale = json_decode($stale, true);
                if (is_array($decoded_stale) && isset($decoded_stale['values']) && is_array($decoded_stale['values'])) {
                    return $decoded_stale['values'];
                }
            }
        }
        return [];
    }
    curl_close($ch);

    $data = json_decode($response, true);
    $values = isset($data['values']) ? $data['values'] : [];

    // 3. Simpan hasil segar ke transient cache
    @file_put_contents(
        $cache_file,
        json_encode(['cached_at' => time(), 'values' => $values]),
        LOCK_EX
    );

    return $values;
}

/**
 * Fungsi untuk Tambah, Ubah, Hapus Data di Google Sheets.
 * $action: 'append' | 'update' | 'delete'
 * $keyId: ID kolom pertama untuk update/delete
 * Mengembalikan response JSON dari Apps Script (decode assoc) atau [].
 */
function sheets_append($range, $data, $action = 'append', $keyId = null) {
    $payload = json_encode([
        'sheet'  => $range,
        'action' => $action,
        'keyId'  => $keyId,
        'values' => $data
    ]);

    $ch = curl_init(WEB_APP_URL);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $result = json_decode($response, true);
    if (!is_array($result)) { $result = []; }
    $result['http_code'] = $httpCode;

    // Invalidasi cache otomatis setelah tulis
    $action_lower = strtolower(trim((string)$action));
    if (in_array($action_lower, ['append', 'update', 'delete'], true)) {
        sheets_cache_clear();
    }

    return $result;
}

/**
 * ==============================================================================
// FUNGSI: ANTREAN VERIFIKASI BUKTI TRANSFER
// ==============================================================================
 */

/**
 * Baca antrean verifikasi bukti transfer dari sheet Verifikasi_bukti.
 * Mengembalikan array 2D atau [].
 */
function sheets_read_verification() {
    return sheets_read('Verifikasi_bukti');
}

/**
 * Tambah permintaan verifikasi bukti ke antrean.
 * $data: [id_verifikasi, id_siswa, nama_siswa, bulan, tahun, nominal, metode,
 *         file_bukti_url, status, waktu_request, waktu_proses, admin_proses]
 */
function sheets_append_verification($data) {
    return sheets_append('Verifikasi_bukti', $data, 'append');
}

/**
 * Update status verifikasi (Disetujui / Ditolak) di sheet Verifikasi_bukti.
 * Mencari baris berdasarkan id_verifikasi di kolom pertama.
 */
function sheets_update_verification($idVerifikasi, $status, $adminProses = null, $waktuProses = null) {
    $rows = sheets_read('Verifikasi_bukti');
    if (empty($rows)) {
        return ['error' => 'Data verifikasi kosong'];
    }

    $rowIndex = null;
    foreach ($rows as $i => $row) {
        if ($i === 0) continue; // skip header
        if (isset($row[0]) && trim($row[0]) === $idVerifikasi) {
            $rowIndex = $i; // 0-based index including header
            break;
        }
    }

    if ($rowIndex === null) {
        return ['error' => 'ID verifikasi tidak ditemukan'];
    }

    // Apps Script 'update' action expects keyId + values for the row to replace
    // We need to fetch full row, update fields, then send back.
    $fullRow = isset($rows[$rowIndex]) ? $rows[$rowIndex] : [];
    // Ensure enough columns (12)
    while (count($fullRow) < 12) { $fullRow[] = ''; }

    $fullRow[8] = $status;           // status (kolom index 8)
    if ($adminProses !== null) { $fullRow[10] = $adminProses; } // admin_proses (index 10)
    if ($waktuProses !== null)  { $fullRow[11] = $waktuProses; } // waktu_proses (index 11)

    return sheets_append('Verifikasi_bukti', $fullRow, 'update', $idVerifikasi);
}

/**
 * ==============================================================================
// FUNGSI: UPLOAD FILE BUKTI KE GOOGLE DRIVE MELALUI APPS SCRIPT
// ==============================================================================
 */

/**
 * Kirim file bukti transfer ke Apps Script untuk disimpan di Google Drive.
 * $filePath: path lokal file yang di-upload
 * $fileName: nama file yang akan disimpan di Drive
 * $mimeType: mime type file (contoh: image/jpeg, image/png, application/pdf)
 * Mengembalikan ['success'=>true, 'fileUrl'=>..., 'fileId'=>...] atau ['success'=>false, 'error'=>...]
 */
function sheets_upload_file_to_drive($filePath, $fileName, $mimeType = 'application/octet-stream') {
    if (!is_file($filePath)) {
        return ['success' => false, 'error' => 'File tidak ditemukan: ' . $filePath];
    }

    // fix #19: guard ukuran file (max 5MB) sebelum dibaca ke memori
    $fileSize = @filesize($filePath);
    if ($fileSize === false || $fileSize <= 0) {
        return ['success' => false, 'error' => 'File kosong atau tidak terbaca'];
    }
    if ($fileSize > 5 * 1024 * 1024) {
        return ['success' => false, 'error' => 'Ukuran file melebihi 5MB'];
    }

    $fileContent = file_get_contents($filePath);
    if ($fileContent === false) {
        return ['success' => false, 'error' => 'Gagal membaca file'];
    }

    // Build multipart/form-data request manually
    $boundary = '----PHPFormBoundary' . uniqid();
    $body = '';

    // Field: action
    $body .= "--{$boundary}\r\n";
    $body .= 'Content-Disposition: form-data; name="action"' . "\r\n\r\n";
    $body .= 'upload_drive' . "\r\n";

    // Field: file_name
    $body .= "--{$boundary}\r\n";
    $body .= 'Content-Disposition: form-data; name="file_name"' . "\r\n\r\n";
    $body .= $fileName . "\r\n";

    // Field: file (binary)
    $body .= "--{$boundary}\r\n";
    $body .= 'Content-Disposition: form-data; name="file"; filename="' . $fileName . '"' . "\r\n";
    $body .= 'Content-Type: ' . $mimeType . "\r\n";
    $body .= 'Content-Transfer-Encoding: binary' . "\r\n\r\n";
    $body .= $fileContent . "\r\n";
    $body .= "--{$boundary}--\r\n";

    $ch = curl_init(WEB_APP_URL);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: multipart/form-data; boundary=' . $boundary,
        'Content-Length: ' . strlen($body)
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $result = json_decode($response, true);
    if (!is_array($result)) {
        return [
            'success' => false,
            'error' => 'Respons Apps Script tidak valid (HTTP ' . $httpCode . ')'
        ];
    }

    $result['http_code'] = $httpCode;
    return $result;
}
?>