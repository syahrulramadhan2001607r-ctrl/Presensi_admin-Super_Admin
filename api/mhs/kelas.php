<?php
/** GET /api/mhs/kelas.php (publik) — daftar kelas untuk pilihan di layar Daftar. */
define('API_MODE', true);
require_once __DIR__ . '/../../includes/api_bootstrap.php';
require_once __DIR__ . '/../../includes/mhs_api.php';

api_wajib_metode('GET');
try {
    $rows = q('SELECT k.nama, p.nama AS prodi FROM kelas k LEFT JOIN prodi p ON p.id = k.prodi_id ORDER BY k.nama')->fetchAll();
    api_out(200, ['status' => 'ok', 'kelas' => array_map(fn($r) => ['nama' => $r['nama'], 'prodi' => (string)($r['prodi'] ?? '')], $rows)]);
} catch (Throwable $e) {
    error_log('API mhs/kelas: ' . $e->getMessage());
    api_out(500, ['status' => 'server_error']);
}
