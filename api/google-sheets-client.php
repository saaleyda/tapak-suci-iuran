<?php
// ==============================================================================
// KONFIGURASI UTAMA KONEKSI GOOGLE SHEETS & DRIVE (APPS SCRIPT)
// ==============================================================================
// Prioritas 1: Environment Variable Vercel
// Prioritas 2: Environment Variable System
// Prioritas 3: Manual URL (Nilai Default)
$script_url = getenv('GOOGLE_SCRIPT_URL') ?: ($_ENV['GOOGLE_SCRIPT_URL'] ?? null) ?: 'https://script.google.com/macros/s/AKfycbwsbKVcLC2aIwlpcuSMRc6LkHdZXfDNDbtesH3AJYhRZJ5l7ZB1exFSgNG9xsTgfmgZkQ/exec';

define('WEB_APP_URL', $script_url);

// ==============================================================================
// TRANSIENT CACHE BERBASIS FILE (/tmp) - 300 DETIK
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
 * Fungsi untuk membaca data dari sheet.
 */
function sheets_read($range) {
    $cache_file = sheets_cache_file($range);

    // 1. Coba baca dari transient cache jika masih segar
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
    $curlError = curl_error($ch);
    $curlErrno = curl_errno($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $curlErrno !== 0) {
        throw new RuntimeException('Google Sheets read cURL gagal (' . $curlErrno . '): ' . $curlError);
    }
    if ($httpCode < 200 || $httpCode >= 300) {
        throw new RuntimeException('Google Sheets read menerima HTTP ' . $httpCode . '.');
    }

    $data = json_decode($response, true);
    if (!is_array($data)) {
        throw new RuntimeException('Google Sheets read mengembalikan JSON tidak valid.');
    }
    if (!empty($data['error'])) {
        throw new RuntimeException('Google Sheets read gagal: ' . $data['error']);
    }
    if (!isset($data['values']) || !is_array($data['values'])) {
        throw new RuntimeException('Google Sheets read tidak mengembalikan data values yang valid.');
    }

    $values = $data['values'];

    // Simpan hasil segar ke transient cache.
    @file_put_contents(
        $cache_file,
        json_encode(['cached_at' => time(), 'values' => $values]),
        LOCK_EX
    );

    return $values;
}

/**
 * Fungsi untuk Tambah, Ubah, Hapus Data di Google Sheets.
 */
function sheets_append($range, $data, $action = 'append', $keyId = null) {
    $payload = json_encode([
        'sheet'  => $range,
        'action' => $action,
        'keyId'  => $keyId,
        'values' => $data
    ]);
    if ($payload === false) {
        throw new RuntimeException('Data untuk Google Sheets tidak dapat diubah menjadi JSON.');
    }

    $ch = curl_init(WEB_APP_URL);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);

    $response = curl_exec($ch);
    $curlError = curl_error($ch);
    $curlErrno = curl_errno($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $curlErrno !== 0) {
        throw new RuntimeException('Google Sheets write cURL gagal (' . $curlErrno . '): ' . $curlError);
    }
    if ($httpCode < 200 || $httpCode >= 300) {
        throw new RuntimeException('Google Sheets write menerima HTTP ' . $httpCode . '.');
    }

    $result = json_decode($response, true);
    if (!is_array($result)) {
        throw new RuntimeException('Google Sheets write mengembalikan JSON tidak valid.');
    }
    if (!empty($result['error'])) {
        throw new RuntimeException('Google Sheets write gagal: ' . $result['error']);
    }
    if (empty($result['success'])) {
        throw new RuntimeException('Google Sheets tidak mengonfirmasi operasi ' . $action . ' berhasil.');
    }
    $result['http_code'] = $httpCode;

    // Invalidasi cache hanya setelah Apps Script mengonfirmasi operasi berhasil.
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

function sheets_read_verification() {
    return sheets_read('Verifikasi_bukti');
}

function sheets_append_verification($data) {
    return sheets_append('Verifikasi_bukti', $data, 'append');
}

function sheets_update_verification($idVerifikasi, $status, $adminProses = null, $waktuProses = null) {
    $rows = sheets_read('Verifikasi_bukti');
    if (empty($rows)) {
        return ['error' => 'Data verifikasi kosong'];
    }

    $rowIndex = null;
    foreach ($rows as $i => $row) {
        if ($i === 0) continue;
        if (isset($row[0]) && trim($row[0]) === $idVerifikasi) {
            $rowIndex = $i;
            break;
        }
    }

    if ($rowIndex === null) {
        return ['error' => 'ID verifikasi tidak ditemukan'];
    }

    $fullRow = array_slice($rows[$rowIndex] ?? [], 0, 12);
    while (count($fullRow) < 12) { $fullRow[] = ''; }

    // Kolom I (index 8) = Status
    $fullRow[8] = $status;
    // Kolom K (index 10) = Waktu_Proses
    if ($waktuProses !== null)  { $fullRow[10] = $waktuProses; }
    // Kolom L (index 11) = Admin_Proses
    if ($adminProses !== null) { $fullRow[11] = $adminProses; }

    return sheets_append('Verifikasi_bukti', $fullRow, 'update', $idVerifikasi);
}

/**
 * ==============================================================================
// FUNGSI UPLOAD: Mengubah file menjadi Base64 (TANPA GOOGLE DRIVE)
// ==============================================================================
 */
function sheets_upload_file_to_drive($filePath, $fileName, $mimeType = 'application/octet-stream') {
    if (!is_file($filePath)) {
        return ['success' => false, 'error' => 'File tidak ditemukan'];
    }

    // Batasi ukuran file maksimal 1MB agar aman untuk Google Sheets
    $fileSize = @filesize($filePath);
    if ($fileSize === false || $fileSize <= 0 || $fileSize > 1 * 1024 * 1024) {
        return ['success' => false, 'error' => 'Ukuran file maksimal 1MB. Mohon kompres foto Anda terlebih dahulu.'];
    }

    // Ubah file menjadi Base64 (teks)
    $fileContent = file_get_contents($filePath);
    $base64Data = base64_encode($fileContent);

    // Kembalikan sebagai Data URL yang bisa langsung dibuka di browser
    return [
        'success' => true,
        'fileUrl' => 'data:' . $mimeType . ';base64,' . $base64Data
    ];
}
?>