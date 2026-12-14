<?php
/**
 * POST /api/mhs/login.php
 * Body JSON : {"nim":"2021001","password":"...","perangkat":"Samsung A52 (opsional)"}
 * Respons   : 200 {"status":"ok","token":"<64 hex>","mahasiswa":{...}}
 *             401 login_gagal | 429 terlalu_banyak_percobaan | 400 permintaan_tidak_valid
 */
define('API_MODE', true);
require_once __DIR__ . '/../../includes/api_bootstrap.php';
require_once __DIR__ . '/../../includes/mhs_api.php';

api_wajib_metode('POST');

try {
    $in  = api_json_body();
    $nim = trim((string)($in['nim'] ?? ''));
    $pw  = (string)($in['password'] ?? '');
    $perangkat = mb_substr(trim((string)($in['perangkat'] ?? '')), 0, 100);

    if ($nim === '' || $pw === '' || strlen($nim) > 30 || strlen($pw) > 200) {
        api_out(400, ['status' => 'permintaan_tidak_valid', 'pesan' => 'NIM dan password wajib diisi.']);
    }

    $ip    = client_ip();
    $kunci = mb_substr('mhs:' . $nim, 0, 50);
    if (login_failures($kunci, $ip) >= LOGIN_MAX_ATTEMPTS) {
        audit_mhs($nim, 'login_diblokir', '', 'ditolak');
        api_out(429, ['status' => 'terlalu_banyak_percobaan',
            'pesan' => 'Terlalu banyak percobaan gagal. Coba lagi dalam ' . LOGIN_WINDOW_MINUTES . ' menit.']);
    }

    $row = q('SELECT m.*, a.password_hash FROM mahasiswa m
              JOIN mahasiswa_akun a ON a.mahasiswa_id = m.id WHERE m.nim = ? LIMIT 1', [$nim])->fetch();

    // password_verify tetap dijalankan walau akun tidak ada (menyamakan waktu respons)
    $dummy = '$2y$10$Zbx4hyFB.10kLtGG16hEFOO3iuKgClaOQkX5zO6jQyUdi6OGIKfsy';
    $ok = password_verify($pw, $row['password_hash'] ?? $dummy);

    // Belum jadi mahasiswa tetapi punya pendaftaran: beri tahu statusnya, HANYA bila password cocok
    // (supaya orang lain tidak bisa mengintip status NIM seseorang).
    if (!$row) {
        $pend = q('SELECT status, alasan_tolak, password_hash FROM pendaftaran_mhs WHERE nim = ? ORDER BY id DESC LIMIT 1', [$nim])->fetch();
        if ($pend && $pend['password_hash'] && password_verify($pw, $pend['password_hash'])) {
            if ($pend['status'] === 'menunggu') {
                api_out(403, ['status' => 'pendaftaran_menunggu',
                    'pesan' => 'Pendaftaran Anda masih menunggu persetujuan admin. Hasilnya akan dikirim ke email Anda.']);
            }
            if ($pend['status'] === 'ditolak') {
                api_out(403, ['status' => 'pendaftaran_ditolak',
                    'pesan' => 'Pendaftaran Anda ditolak. Alasan: ' . (string)$pend['alasan_tolak'] . ' Silakan daftar ulang dengan data yang benar.']);
            }
        }
    }

    if (!$row || !$ok || (int)$row['status_aktif'] !== 1) {
        q('INSERT INTO login_attempts (ip, username) VALUES (?,?)', [$ip, $kunci]);
        audit_mhs($nim, 'login_gagal', '', 'gagal');
        api_out(401, ['status' => 'login_gagal',
            'pesan' => 'NIM atau password salah, atau akun belum diaktifkan. Hubungi admin bila masalah berlanjut.']);
    }

    // Berhasil
    q('DELETE FROM login_attempts WHERE username = ? AND ip = ?', [$kunci, $ip]);
    $sekarang = date('Y-m-d H:i:s');
    q('DELETE FROM mahasiswa_token WHERE mahasiswa_id = ? AND expires_at <= ?', [$row['id'], $sekarang]);

    $token = bin2hex(random_bytes(32));
    q('INSERT INTO mahasiswa_token (mahasiswa_id, token_hash, perangkat, created_at, last_used, expires_at) VALUES (?,?,?,?,?,?)', [
        $row['id'], hash('sha256', $token), $perangkat !== '' ? $perangkat : null, $sekarang, $sekarang,
        date('Y-m-d H:i:s', time() + MHS_TOKEN_TTL_DAYS * 86400),
    ]);
    // batasi jumlah token aktif: hapus yang paling lama
    $lebih = q('SELECT id FROM mahasiswa_token WHERE mahasiswa_id = ? ORDER BY id DESC LIMIT 1000 OFFSET ' . MHS_TOKEN_MAX_AKUN,
        [$row['id']])->fetchAll(PDO::FETCH_COLUMN);
    foreach ($lebih as $tid) {
        q('DELETE FROM mahasiswa_token WHERE id = ?', [$tid]);
    }
    q('UPDATE mahasiswa_akun SET last_login = ? WHERE mahasiswa_id = ?', [$sekarang, $row['id']]);
    audit_mhs($nim, 'login', $perangkat);

    api_out(200, ['status' => 'ok', 'token' => $token, 'mahasiswa' => mhs_profil($row)]);
} catch (Throwable $e) {
    error_log('API mhs/login: ' . $e->getMessage());
    api_out(500, ['status' => 'server_error']);
}
