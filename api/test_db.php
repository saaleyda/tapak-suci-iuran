<?php
require_once __DIR__ . '/db.php';

header('Content-Type: application/json');

try {
    $pdo = db();
    $stmt = $pdo->query("SELECT COUNT(*) AS total FROM master_siswa");
    $row = $stmt->fetch();

    echo json_encode([
        'status' => 'success',
        'message' => 'Koneksi Supabase berhasil!',
        'total_siswa' => (int)$row['total'],
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => $e->getMessage(),
    ]);
}