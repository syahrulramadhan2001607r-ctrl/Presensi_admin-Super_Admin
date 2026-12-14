<?php
/**
 * POST /api/mhs/password.php
 * Body JSON: {"lama":"...","baru":"..."}  — sesi login lain milik akun ini otomatis dicabut.
 */
define('API_MODE', true);
require_once __DIR__ . '/../../includes/api_bootstrap.php';
require_once __DIR__ . '/../../includes/mhs_api.php';

api_wajib_metode('POST');
try {
    $m  = api_mahasiswa();
    $in = api_json_body();
    $lama = (string)($in['lama'] ?? '');
    $baru = (string)($in['baru'] ?? '');

    $akun = q('SELECT password_hash FROM mahasiswa_akun WHERE mahasiswa_id = ?', [$m['id']])->fetch();
    if (!$akun || !password_verify($lama, $akun['password_hash'])) {
        audit_mhs($m['nim'], 'password_ubah', '', 'gagal');
        api_out(200, ['status' => 'password_lama_salah', 'pesan' => 'Password lama salah.']);
    }
    if ($err = password_mhs_error($baru)) {
        api_out(200, ['status' => 'password_lemah', 'pesan' => $err]);
    }
    if (hash_equals($lama, $baru)) {
        api_out(200, ['status' => 'password_lemah', 'pesan' => 'Password baru harus berbeda dari password lama.']);
    }
    q('UPDATE mahasiswa_akun SET password_hash = ? WHERE mahasiswa_id = ?', [password_hash($baru, PASSWORD_DEFAULT), $m['id']]);
    q('DELETE FROM mahasiswa_token WHERE mahasiswa_id = ? AND id <> ?', [$m['id'], $m['token_id']]);
    audit_mhs($m['nim'], 'password_ubah');
    api_out(200, ['status' => 'ok']);
} catch (Throwable $e) {
    error_log('API mhs/password: ' . $e->getMessage());
    api_out(500, ['status' => 'server_error']);
}
