<?php
/**
 * Pendaftaran wajah dari aplikasi mahasiswa.
 *
 * GET  /api/mhs/wajah.php            status: {terdaftar, jumlah_foto, wajah_wajib}
 * POST /api/mhs/wajah.php            multipart, foto[] (3-8 foto JPEG/PNG: depan, kiri, kanan, dll.)
 *
 * Respons "status" pada POST:
 *   terdaftar | sudah_terdaftar (409; minta admin reset) | foto_kurang | tidak_ada_wajah | spoof_terdeteksi (422)
 *   layanan_pengenalan_tidak_tersedia (503)
 * Wajah yang sudah terdaftar tidak bisa ditimpa dari aplikasi. Admin memakai "Reset wajah" di panel.
 */
define('API_MODE', true);
require_once __DIR__ . '/../../includes/api_bootstrap.php';
require_once __DIR__ . '/../../includes/mhs_api.php';
require_once __DIR__ . '/../../includes/ai_client.php';

try {
    $m = api_mahasiswa();
    $row = wajah_terdaftar_row((int)$m['id']);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        api_out(200, ['status' => 'ok', 'terdaftar' => $row !== null, 'jumlah_foto' => (int)($row['jumlah_foto'] ?? 0),
                      'terdaftar_pada' => $row['terdaftar_pada'] ?? null, 'wajah_wajib' => wajah_wajib()]);
    }
    api_wajib_metode('POST');

    if ($row) {
        api_out(409, ['status' => 'sudah_terdaftar', 'pesan' => 'Wajah Anda sudah terdaftar. Untuk menggantinya, minta admin mereset data wajah.']);
    }
    $a = ai_ambil_foto('foto', AI_FOTO_MAKS);
    if ($a['galat'] !== null) {
        api_out(422, ['status' => 'foto_tidak_valid', 'pesan' => $a['galat']]);
    }
    if (count($a['foto']) < AI_FOTO_MIN) {
        api_out(422, ['status' => 'foto_kurang', 'pesan' => 'Kirim minimal ' . AI_FOTO_MIN . ' foto wajah (depan, sedikit ke kiri, sedikit ke kanan).']);
    }

    $r = ai_daftar((string)$m['nim'], (string)$m['nama'], $a['foto']);
    if (!$r['ok']) {
        error_log('AI daftar gagal: ' . $r['error']);
        api_out(503, ['status' => 'layanan_pengenalan_tidak_tersedia', 'pesan' => 'Layanan pengenalan wajah belum aktif. Hubungi admin.']);
    }
    $st = (string)($r['data']['status'] ?? '');
    $pesan = [
        'foto_kurang'      => 'Foto wajah yang terbaca kurang dari ' . AI_FOTO_MIN . '. Ulangi di tempat yang terang dengan wajah terlihat jelas.',
        'tidak_ada_wajah'  => 'Wajah tidak terdeteksi pada foto. Ulangi dengan wajah menghadap kamera.',
        'spoof_terdeteksi' => 'Foto terindikasi bukan wajah asli. Gunakan kamera langsung, bukan foto atau layar.',
    ];
    if ($st === 'spoof') {
        $st = 'spoof_terdeteksi';
    }
    if ($st !== 'terdaftar') {
        api_out(422, ['status' => $st !== '' ? $st : 'foto_tidak_valid', 'pesan' => $pesan[$st] ?? 'Foto tidak dapat diproses.',
                      'foto_valid' => (int)($r['data']['foto_valid'] ?? 0)]);
    }

    $n = (int)($r['data']['foto_valid'] ?? count($a['foto']));
    q('INSERT INTO mahasiswa_wajah (mahasiswa_id, jumlah_foto, terdaftar_pada) VALUES (?,?,?)', [$m['id'], $n, date('Y-m-d H:i:s')]);
    audit_mhs($m['nim'], 'wajah_daftar', $n . ' foto');
    api_out(200, ['status' => 'terdaftar', 'jumlah_foto' => $n, 'pesan' => 'Wajah berhasil didaftarkan.']);
} catch (Throwable $e) {
    error_log('API mhs/wajah: ' . $e->getMessage());
    api_out(500, ['status' => 'server_error']);
}
