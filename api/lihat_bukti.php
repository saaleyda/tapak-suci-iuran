<?php
$file = $_GET['f'] ?? '';
if (empty($file)) {
    die("File tidak ditemukan");
}
// Tampilkan gambar langsung dari teks Base64
echo "<html><body><img src='" . htmlspecialchars($file) . "' style='max-width:100%; height:auto;'></body></html>";
?>