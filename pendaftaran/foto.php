<?php
/** Menampilkan foto wajah pendaftar yang masih menunggu, hanya untuk Admin/Super Admin yang login. */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/pendaftaran_foto.php';
require_login(['admin', 'superadmin']);

$id = (int)($_GET['id'] ?? 0);
$nama = basename((string)($_GET['f'] ?? ''));
$ada = q("SELECT 1 FROM pendaftaran_mhs WHERE id = ? AND status = 'menunggu'", [$id])->fetchColumn();
$path = pendaftaran_foto_dir($id) . '/' . $nama;
if (!$ada || !preg_match('/^\d+\.(jpg|png)$/', $nama) || !is_file($path)) {
    http_response_code(404);
    exit('Foto tidak ditemukan.');
}
header('Content-Type: ' . (str_ends_with($nama, '.png') ? 'image/png' : 'image/jpeg'));
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
readfile($path);
