<?php
/** POST /api/mhs/logout.php — mencabut token yang sedang dipakai. */
define('API_MODE', true);
require_once __DIR__ . '/../../includes/api_bootstrap.php';
require_once __DIR__ . '/../../includes/mhs_api.php';

api_wajib_metode('POST');
try {
    $m = api_mahasiswa();
    q('DELETE FROM mahasiswa_token WHERE id = ?', [$m['token_id']]);
    audit_mhs($m['nim'], 'logout');
    api_out(200, ['status' => 'ok']);
} catch (Throwable $e) {
    error_log('API mhs/logout: ' . $e->getMessage());
    api_out(500, ['status' => 'server_error']);
}
