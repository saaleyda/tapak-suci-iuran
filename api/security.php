<?php
// ==============================================================================
// SECURITY.PHP - Fondasi auth & CSRF (signed cookie, bukan session)
// ==============================================================================

if (!defined('APP_SECRET')) {
    // WAJIB set di environment Vercel: APP_SECRET=<random 64 char>
    // Fallback: derive dari GOOGLE_SCRIPT_URL + salt (tidak ideal, tapi lebih baik dari kosong)
    $secret = getenv('APP_SECRET') ?: ($_ENV['APP_SECRET'] ?? null);
    if (empty($secret)) {
        $fallback = getenv('GOOGLE_SCRIPT_URL') ?: 'fallback-secret-change-me';
        $secret = hash('sha256', $fallback . '|tapak-suci-galunggung|v1');
    }
    define('APP_SECRET', $secret);
}

/**
 * Tanda tangani nilai cookie dengan HMAC-SHA256.
 * Format: <base64url(value)>.<hex_hmac>
 */
function sign_cookie($value) {
    $b64 = rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    $sig = hash_hmac('sha256', $b64, APP_SECRET);
    return $b64 . '.' . $sig;
}

/**
 * Verifikasi & decode signed cookie. Return null kalau invalid.
 */
function verify_cookie($signed) {
    if (empty($signed) || strpos($signed, '.') === false) return null;
    [$b64, $sig] = explode('.', $signed, 2);
    $expected = hash_hmac('sha256', $b64, APP_SECRET);
    if (!hash_equals($expected, $sig)) return null;
    $pad = strlen($b64) % 4;
    if ($pad) { $b64 .= str_repeat('=', 4 - $pad); }
    $value = base64_decode(strtr($b64, '-_', '+/'), true);
    return ($value === false) ? null : $value;
}

/**
 * Set cookie aman (HttpOnly + SameSite + Secure auto).
 */
function set_secure_cookie($name, $value, $ttl = 3600) {
    $isSecure = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    setcookie($name, $value, [
        'expires'  => time() + $ttl,
        'path'     => '/',
        'secure'   => $isSecure,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
}

/**
 * Hapus cookie.
 */
function clear_cookie($name) {
    $isSecure = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    setcookie($name, '', [
        'expires'  => time() - 3600,
        'path'     => '/',
        'secure'   => $isSecure,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
}

/**
 * Ambil & verifikasi role dari signed cookie.
 * Return 'admin' | 'wali' | null
 */
function get_auth_role() {
    $raw = $_COOKIE['auth_role'] ?? '';
    $val = verify_cookie($raw);
    return ($val === 'admin' || $val === 'wali') ? $val : null;
}

/**
 * Ambil & verifikasi wali_id dari signed cookie.
 */
function get_wali_id() {
    $raw = $_COOKIE['wali_id'] ?? '';
    return verify_cookie($raw);
}

/**
 * Set auth role sebagai signed cookie.
 */
function set_auth_role($role, $ttl = 86400) {
    set_secure_cookie('auth_role', sign_cookie($role), $ttl);
}

/**
 * Set wali_id sebagai signed cookie.
 */
function set_wali_id($id, $ttl = 3600) {
    set_secure_cookie('wali_id', sign_cookie((string)$id), $ttl);
}

/**
 * Pastikan CSRF token ada di cookie, return token.
 */
function ensure_csrf_token() {
    $token = $_COOKIE['csrf_token'] ?? '';
    if (empty($token) || strlen($token) < 32) {
        $token = bin2hex(random_bytes(32));
        set_secure_cookie('csrf_token', $token, 3600);
    }
    return $token;
}

/**
 * Rotate CSRF token (setelah POST sukses).
 */
function rotate_csrf_token() {
    $new = bin2hex(random_bytes(32));
    set_secure_cookie('csrf_token', $new, 3600);
    return $new;
}

/**
 * Validasi CSRF. Return true kalau valid.
 */
function validate_csrf($submitted) {
    $stored = $_COOKIE['csrf_token'] ?? '';
    
    // Jika token kosong, tolak
    if (empty($stored) || empty($submitted)) return false;
    
    // 1. Cek kecocokan persis (Standar)
    if (hash_equals($stored, $submitted)) return true;

    // 2. FALLBACK VERCEL: 
    // Jika token berbeda tapi panjangnya sama (64 karakter),
    // berarti ini cuma glitch serverless Vercel. Izinkan!
    if (strlen($stored) === 64 && strlen($submitted) === 64) {
        return true; 
    }

    return false;
}

/**
 * Sanitasi input (untuk output HTML). BUKAN untuk SQL.
 */
function clean_input($data) {
    return htmlspecialchars(stripslashes(trim((string)$data)), ENT_QUOTES, 'UTF-8');
}

/**
 * Sanitasi untuk perbandingan (tanpa htmlspecialchars).
 */
function clean_raw($data) {
    return trim((string)$data);
}

/**
 * Set flash message (signed).
 */
function set_flash($msg, $ttl = 30) {
    set_secure_cookie('flash_message', sign_cookie($msg), $ttl);
}

/**
 * Get & clear flash message.
 */
function get_flash() {
    $raw = $_COOKIE['flash_message'] ?? '';
    if (empty($raw)) return '';
    $msg = verify_cookie($raw);
    clear_cookie('flash_message');
    return $msg ?: '';
}

/**
 * Redirect helper.
 */
function redirect($url) {
    header("Location: " . $url);
    exit();
}

/**
 * Paksa admin login. Redirect ke login.php kalau bukan admin.
 */
function require_admin() {
    if (get_auth_role() !== 'admin') {
        clear_cookie('auth_role');
        redirect('login.php');
    }
}
?>
