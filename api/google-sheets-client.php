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
 * Jalankan request HTTP memakai cURL dan fallback stream untuk respons 404.
 */
function sheets_http_request($url, $method = 'GET', $payload = null, $retryPostOn404 = false) {
    $method = strtoupper($method);
    $ch = curl_init($url);
    if ($ch === false) {
        throw new RuntimeException('cURL tidak dapat diinisialisasi.');
    }

    $headers = ['Accept: application/json'];
    if ($method === 'POST') {
        $headers[] = 'Content-Type: application/json';
    }
    $redirectLocation = '';

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_USERAGENT => 'Mozilla/5.0',
        CURLOPT_ENCODING => '',
        CURLOPT_TIMEOUT => ($method === 'POST') ? 30 : 15,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => function ($curl, $header) use (&$redirectLocation) {
            if (stripos($header, 'Location:') === 0) {
                $redirectLocation = trim(substr($header, strlen('Location:')));
            }
            return strlen($header);
        },
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    }

    $response = curl_exec($ch);
    $curlError = curl_error($ch);
    $curlErrno = curl_errno($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $effectiveUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);

    $result = [
        'response' => $response,
        'http_code' => $httpCode,
        'effective_url' => $effectiveUrl !== '' ? $effectiveUrl : $url,
        'curl_errno' => $curlErrno,
        'curl_error' => $curlError,
        'fallback_error' => '',
        'fallback_effective_url' => '',
        'redirect_url' => $redirectLocation,
    ];

    if ($method === 'GET' && ($response === false || $curlErrno !== 0
        || $httpCode < 200 || $httpCode >= 300)) {
        $fallback = sheets_http_stream_request($url, 'GET');
        if ($fallback['response'] !== false && $fallback['http_code'] >= 200 && $fallback['http_code'] < 300) {
            return $fallback;
        }
        $result['fallback_effective_url'] = $fallback['effective_url'];
        $result['fallback_error'] = $fallback['curl_error'];
        if ($fallback['http_code'] > 0) {
            $result['fallback_error'] .= ' (HTTP ' . $fallback['http_code'] . ')';
        }
        if ($fallback['response'] !== false) {
            $result['fallback_response'] = $fallback['response'];
        }
    } elseif ($method === 'POST' && ($httpCode === 404 || ($httpCode >= 300 && $httpCode < 400))) {
        if ($httpCode >= 300 && $httpCode < 400 && $redirectLocation !== '') {
            $fallbackUrl = sheets_resolve_redirect_url($url, $redirectLocation);
            $fallback = sheets_http_stream_request($fallbackUrl, 'GET');
        } elseif ($result['effective_url'] !== $url) {
            // POST kemungkinan telah diproses; hanya ambil respons redirect, jangan kirim ulang POST.
            $fallback = sheets_http_stream_request($result['effective_url'], 'GET');
        } elseif ($retryPostOn404) {
            $fallback = sheets_http_stream_request($url, 'POST', $payload);
        } else {
            // Jangan ulangi append setelah respons ambigu karena dapat mencatat transaksi ganda.
            $result['fallback_error'] = 'POST fallback dilewati untuk mencegah pengulangan operasi non-idempoten.';
            return $result;
        }
        if ($fallback['response'] !== false && $fallback['http_code'] >= 200 && $fallback['http_code'] < 300) {
            return $fallback;
        }
        $result['fallback_effective_url'] = $fallback['effective_url'];
        $result['fallback_error'] = $fallback['curl_error'];
        if ($fallback['http_code'] > 0) {
            $result['fallback_error'] .= ' (HTTP ' . $fallback['http_code'] . ')';
        }
        if ($fallback['response'] !== false) {
            $result['fallback_response'] = $fallback['response'];
        }
    }

    return $result;
}

/**
 * Ubah URL redirect relatif menjadi URL absolut.
 */
function sheets_resolve_redirect_url($baseUrl, $redirectUrl) {
    if (preg_match('#^https?://#i', $redirectUrl)) {
        return $redirectUrl;
    }

    $base = parse_url($baseUrl);
    if (!$base || empty($base['scheme']) || empty($base['host'])) {
        return $redirectUrl;
    }
    $origin = $base['scheme'] . '://' . $base['host'];
    if (isset($base['port'])) {
        $origin .= ':' . $base['port'];
    }
    if (strpos($redirectUrl, '//') === 0) {
        return $base['scheme'] . ':' . $redirectUrl;
    }
    if (strpos($redirectUrl, '/') === 0) {
        return $origin . $redirectUrl;
    }

    $basePath = $base['path'] ?? '/';
    $directory = substr($basePath, 0, strrpos($basePath, '/') + 1);
    return $origin . $directory . $redirectUrl;
}

/**
 * Fallback berbasis stream PHP, mengikuti redirect dan mempertahankan body error.
 */
function sheets_http_stream_request($url, $method = 'GET', $payload = null) {
    $headers = ['Accept: application/json'];
    if ($method === 'POST') {
        $headers[] = 'Content-Type: application/json';
    }

    $options = [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'timeout' => 30,
        'ignore_errors' => true,
        'follow_location' => 1,
        'max_redirects' => 10,
        'user_agent' => 'Mozilla/5.0',
    ];
    if ($method === 'POST') {
        $options['content'] = $payload;
    }

    $context = stream_context_create(['http' => $options]);
    if (function_exists('error_clear_last')) {
        error_clear_last();
    }
    $stream = @fopen($url, 'rb', false, $context);
    $response = false;
    $effectiveUrl = $url;
    if (is_resource($stream)) {
        $response = stream_get_contents($stream);
        $metadata = stream_get_meta_data($stream);
        if (!empty($metadata['uri'])) {
            $effectiveUrl = $metadata['uri'];
        }
        fclose($stream);
    }

    $httpCode = 0;
    $responseHeaders = $http_response_header ?? [];
    foreach ($responseHeaders as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})\b/i', $header, $matches)) {
            $httpCode = (int)$matches[1];
        }
    }

    $lastError = error_get_last();
    return [
        'response' => $response,
        'http_code' => $httpCode,
        'effective_url' => $effectiveUrl,
        'curl_errno' => 0,
        'curl_error' => ($response === false && !empty($lastError['message']))
            ? 'Stream fallback gagal: ' . $lastError['message']
            : '',
        'fallback_error' => '',
        'fallback_effective_url' => $effectiveUrl,
        'redirect_url' => '',
    ];
}

/**
 * Format error transport tanpa membuang konteks redirect maupun body respons.
 */
function sheets_http_error_message($operation, $url, array $result) {
    $body = $result['response'] ?? false;
    if ((!is_string($body) || $body === '') && isset($result['fallback_response'])) {
        $body = $result['fallback_response'];
    }
    $body = is_string($body) ? substr(trim($body), 0, 1000) : '';
    $body = preg_replace('/[\r\n\t]+/', ' ', $body);

    return $operation . ' gagal'
        . '; original_url=' . $url
        . '; effective_url=' . ($result['effective_url'] ?? '')
        . '; http_code=' . (int)($result['http_code'] ?? 0)
        . '; curl_errno=' . (int)($result['curl_errno'] ?? 0)
        . '; curl_error=' . ($result['curl_error'] ?? '')
        . '; redirect_url=' . ($result['redirect_url'] ?? '')
        . '; fallback_effective_url=' . ($result['fallback_effective_url'] ?? '')
        . '; fallback_error=' . ($result['fallback_error'] ?? '')
        . '; response_body=' . $body;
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
    $request = sheets_http_request($url, 'GET');
    $response = $request['response'];
    if ($response === false || $request['curl_errno'] !== 0
        || $request['http_code'] < 200 || $request['http_code'] >= 300) {
        throw new RuntimeException(sheets_http_error_message('Google Sheets read', $url, $request));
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

    $request = sheets_http_request(
        WEB_APP_URL,
        'POST',
        $payload,
        strtolower(trim((string)$action)) === 'update'
    );
    $response = $request['response'];
    if ($response === false || $request['curl_errno'] !== 0
        || $request['http_code'] < 200 || $request['http_code'] >= 300) {
        throw new RuntimeException(sheets_http_error_message('Google Sheets write', WEB_APP_URL, $request));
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
    $result['http_code'] = $request['http_code'];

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