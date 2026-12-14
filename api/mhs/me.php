<?php
/** GET /api/mhs/me.php — profil mahasiswa yang sedang login + jam server. */
define('API_MODE', true);
require_once __DIR__ . '/../../includes/api_bootstrap.php';
require_once __DIR__ . '/../../includes/mhs_api.php';

api_wajib_metode('GET');
try {
    $m = api_mahasiswa();
    api_out(200, ['status' => 'ok', 'mahasiswa' => mhs_profil($m), 'waktu_server' => date('c')]);
} catch (Throwable $e) {
    error_log('API mhs/me: ' . $e->getMessage());
    api_out(500, ['status' => 'server_error']);
}
