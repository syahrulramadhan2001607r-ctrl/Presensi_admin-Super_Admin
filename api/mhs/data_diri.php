<?php
/** POST /api/mhs/data_diri.php — ubah nama & kelas milik sendiri. NIM tidak dapat diubah. Body JSON: {"nama","kelas"} */
define('API_MODE', true);
require_once __DIR__ . '/../../includes/api_bootstrap.php';
require_once __DIR__ . '/../../includes/mhs_api.php';

api_wajib_metode('POST');
try {
    $m  = api_mahasiswa();
    $in = api_json_body();
    $nama  = trim((string)preg_replace('/\s+/u', ' ', (string)($in['nama'] ?? '')));
    $kelas = mb_strtoupper(trim((string)preg_replace('/\s+/u', ' ', (string)($in['kelas'] ?? ''))));
    if (mb_strlen($nama) < 3 || mb_strlen($nama) > 100 || !preg_match('/^[\p{L}][\p{L} .\'\-]*$/u', $nama)) {
        api_out(422, ['status' => 'data_tidak_valid', 'pesan' => 'Nama harus 3-100 karakter dan hanya berisi huruf, spasi, titik, apostrof, atau tanda hubung.']);
    }
    if (!kelas_ada($kelas)) {
        api_out(422, ['status' => 'kelas_tidak_ditemukan', 'pesan' => 'Kelas tidak terdaftar. Hubungi admin untuk membuat kelas.']);
    }
    q('UPDATE mahasiswa SET nama = ?, kelas = ? WHERE id = ?', [$nama, $kelas, $m['id']]);
    audit_mhs($m['nim'], 'data_diri_ubah', $nama . ' ' . $kelas);
    $m = q('SELECT * FROM mahasiswa WHERE id = ?', [$m['id']])->fetch();
    api_out(200, ['status' => 'ok', 'mahasiswa' => mhs_profil($m)]);
} catch (Throwable $e) {
    error_log('API mhs/data_diri: ' . $e->getMessage());
    api_out(500, ['status' => 'server_error']);
}
