<?php
/**
 * GET /api/mhs/ping.php  (publik)
 * Dipakai aplikasi untuk menguji alamat server di layar pengaturan.
 */
define('API_MODE', true);
require_once __DIR__ . '/../../includes/api_bootstrap.php';
require_once __DIR__ . '/../../includes/mhs_api.php';

api_wajib_metode('GET');
api_out(200, ['status' => 'ok', 'aplikasi' => APP_NAME, 'waktu_server' => date('c')]);
