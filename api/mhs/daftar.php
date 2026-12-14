<?php
/**
 * POST /api/mhs/daftar.php  (publik)
 * Body: multipart/form-data (aplikasi): nim, nama, kelas, email, password, perangkat, foto[] (3-8 foto wajah; wajib bila
 *       verifikasi wajah dan "Pendaftar wajib foto wajah" aktif di Konfigurasi). JSON tanpa foto tetap diterima bila foto tidak wajib.
 * Foto diperiksa layanan AI (wajah asli, cukup jumlah), disimpan sementara, dan didaftarkan ke layanan AI saat admin menyetujui.
 *
 * Mode persetujuan (bawaan, Konfigurasi > "Pendaftaran harus disetujui admin" aktif):
 *   200 {"status":"menunggu_persetujuan","pesan":...}  -> data masuk antrean menu Pendaftaran di panel; TIDAK ada token.
 *   Admin/Super Admin menyetujui atau menolak; hasilnya dikirim ke email pendaftar.
 * Mode langsung (persetujuan dimatikan Super Admin):
 *   200 {"status":"ok","token":...,"mahasiswa":{...}}  -> akun dibuat dan langsung login.
 *
 * Galat: 422 data_tidak_valid (+ "galat": {kolom: pesan}), 422 kelas_tidak_ditemukan, 409 nim_sudah_terdaftar |
 *        pendaftaran_menunggu | email_sudah_dipakai, 429 terlalu_banyak_pendaftaran, 403 pendaftaran_ditutup.
 */
define('API_MODE', true);
require_once __DIR__ . '/../../includes/api_bootstrap.php';
require_once __DIR__ . '/../../includes/mhs_api.php';
require_once __DIR__ . '/../../includes/daftar_api.php';

const DAFTAR_MAKS_PER_IP_JAM = 5;

api_wajib_metode('POST');
try {
    if (get_config('daftar_terbuka', '1') !== '1') {
        api_out(403, ['status' => 'pendaftaran_ditutup', 'pesan' => 'Pendaftaran mandiri ditutup. Hubungi admin akademik.']);
    }
    $in = daftar_ambil_input();
    $perangkat = mb_substr(trim((string)($in['perangkat'] ?? '')), 0, 100);

    [$d, $galat] = daftar_periksa_input($in);
    if ($galat) {
        api_out($galat[0], $galat[1]);
    }
    ['nim' => $nim, 'nama' => $nama, 'kelas' => $kelas, 'email' => $email, 'password' => $pw] = $d;

    // Foto wajah (wajib bila verifikasi wajah aktif): diperiksa layanan AI lebih dulu agar foto yang jelas tidak layak ditolak sekarang
    $a = ai_ambil_foto('foto', AI_FOTO_MAKS);
    if ($a['galat'] !== null) {
        api_out(422, ['status' => 'foto_tidak_valid', 'pesan' => $a['galat']]);
    }
    $foto = $a['foto'];
    if (daftar_perlu_foto()) {
        if (count($foto) < AI_FOTO_MIN) {
            api_out(422, ['status' => 'foto_kurang', 'pesan' => 'Kirim minimal ' . AI_FOTO_MIN . ' foto wajah (depan, sedikit ke kiri, sedikit ke kanan).']);
        }
        $r = ai_cek($foto);
        if (!$r['ok']) {
            error_log('AI cek gagal: ' . $r['error']);
            api_out(503, ['status' => 'layanan_pengenalan_tidak_tersedia', 'pesan' => 'Layanan pengenalan wajah belum aktif. Coba lagi nanti atau hubungi admin.']);
        }
        $st = (string)($r['data']['status'] ?? '');
        if ($st !== 'layak') {
            [$kode, $pesan] = daftar_pesan_foto($st);
            api_out(422, ['status' => $kode, 'pesan' => $pesan]);
        }
    } elseif (!wajah_wajib()) {
        $foto = []; // verifikasi wajah dimatikan: foto tidak disimpan
    }

    $perluAcc = get_config('daftar_perlu_acc', '1') === '1';
    $sekarang = date('Y-m-d H:i:s');

    if ($perluAcc) {
        $ip = client_ip();
        $jam = date('Y-m-d H:i:s', time() - 3600);
        if ((int)q('SELECT COUNT(*) FROM pendaftaran_mhs WHERE ip = ? AND created_at >= ?', [$ip, $jam])->fetchColumn() >= DAFTAR_MAKS_PER_IP_JAM) {
            audit_mhs($nim, 'daftar_diblokir', '', 'ditolak');
            api_out(429, ['status' => 'terlalu_banyak_pendaftaran', 'pesan' => 'Terlalu banyak pendaftaran dari perangkat ini. Coba lagi satu jam lagi.']);
        }
        q('INSERT INTO pendaftaran_mhs (nim, nama, kelas, email, password_hash, status, ip, created_at) VALUES (?,?,?,?,?,?,?,?)',
            [$nim, $nama, $kelas, $email, password_hash($pw, PASSWORD_DEFAULT), 'menunggu', $ip, $sekarang]);
        $pid = (int)db()->lastInsertId();
        if ($foto) {
            try {
                $n = pendaftaran_foto_simpan($pid, $foto);
            } catch (Throwable $e) {
                $n = 0;
                error_log('simpan foto pendaftaran: ' . $e->getMessage());
            }
            if ($n < AI_FOTO_MIN) {
                q('DELETE FROM pendaftaran_mhs WHERE id = ?', [$pid]);
                pendaftaran_foto_hapus($pid);
                api_out(500, ['status' => 'server_error', 'pesan' => 'Foto tidak dapat disimpan di server. Hubungi admin.']);
            }
            q('UPDATE pendaftaran_mhs SET jumlah_foto = ? WHERE id = ?', [$n, $pid]);
        }
        audit_mhs($nim, 'daftar_menunggu', $nama . ' ' . $kelas);
        api_out(200, ['status' => 'menunggu_persetujuan', 'email' => $email,
            'pesan' => 'Pendaftaran terkirim. Admin akan memeriksa data Anda, lalu hasilnya dikirim ke ' . $email . '.']);
    }

    // ---- Mode langsung (persetujuan dimatikan) ----
    $db = db();
    $db->beginTransaction();
    try {
        q('INSERT INTO mahasiswa (nim, nama, kelas, email, status_aktif, created_at) VALUES (?,?,?,?,1,?)', [$nim, $nama, $kelas, $email, $sekarang]);
        $id = (int)$db->lastInsertId();
        q('INSERT INTO mahasiswa_akun (mahasiswa_id, password_hash) VALUES (?,?)', [$id, password_hash($pw, PASSWORD_DEFAULT)]);
        $db->commit();
    } catch (PDOException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if (q('SELECT 1 FROM mahasiswa WHERE nim = ?', [$nim])->fetchColumn()) {
            api_out(409, ['status' => 'nim_sudah_terdaftar', 'pesan' => 'NIM ini sudah terdaftar. Silakan login.']);
        }
        throw $e;
    }
    if ($foto) { // mode langsung: wajah didaftarkan sekarang
        $r = ai_daftar($nim, $nama, $foto);
        if ($r['ok'] && ($r['data']['status'] ?? '') === 'terdaftar') {
            q('INSERT INTO mahasiswa_wajah (mahasiswa_id, jumlah_foto, terdaftar_pada) VALUES (?,?,?)',
                [$id, (int)($r['data']['foto_valid'] ?? count($foto)), $sekarang]);
        }
    }
    $m = q('SELECT * FROM mahasiswa WHERE id = ?', [$id])->fetch();
    $token = bin2hex(random_bytes(32));
    q('INSERT INTO mahasiswa_token (mahasiswa_id, token_hash, perangkat, created_at, last_used, expires_at) VALUES (?,?,?,?,?,?)', [
        $id, hash('sha256', $token), $perangkat !== '' ? $perangkat : null, $sekarang, $sekarang,
        date('Y-m-d H:i:s', time() + MHS_TOKEN_TTL_DAYS * 86400),
    ]);
    audit_mhs($nim, 'daftar', $nama . ' ' . $kelas);
    api_out(200, ['status' => 'ok', 'token' => $token, 'mahasiswa' => mhs_profil($m)]);
} catch (Throwable $e) {
    error_log('API mhs/daftar: ' . $e->getMessage());
    api_out(500, ['status' => 'server_error']);
}
