<?php
/**
 * POST /api/mhs/daftar_cek.php  (publik, JSON)  Body: {"nim","nama","kelas","email","password"}
 * Memeriksa isian pendaftaran TANPA menyimpan apa pun, supaya aplikasi menampilkan galat per kolom sebelum membuka kamera.
 *   200 {"status":"ok","perlu_foto":true,"foto_min":3,"foto_maks":8}  | galat yang sama dengan daftar.php (422 / 409)
 */
define('API_MODE', true);
require_once __DIR__ . '/../../includes/api_bootstrap.php';
require_once __DIR__ . '/../../includes/mhs_api.php';
require_once __DIR__ . '/../../includes/daftar_api.php';

api_wajib_metode('POST');
try {
    if (get_config('daftar_terbuka', '1') !== '1') {
        api_out(403, ['status' => 'pendaftaran_ditutup', 'pesan' => 'Pendaftaran mandiri ditutup. Hubungi admin akademik.']);
    }
    [, $galat] = daftar_periksa_input(api_json_body());
    if ($galat) {
        api_out($galat[0], $galat[1]);
    }
    api_out(200, ['status' => 'ok', 'perlu_foto' => daftar_perlu_foto(), 'foto_min' => AI_FOTO_MIN, 'foto_maks' => AI_FOTO_MAKS]);
} catch (Throwable $e) {
    error_log('API mhs/daftar_cek: ' . $e->getMessage());
    api_out(500, ['status' => 'server_error']);
}
