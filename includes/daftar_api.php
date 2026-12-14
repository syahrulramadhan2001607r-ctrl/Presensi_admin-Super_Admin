<?php
/**
 * Pemeriksaan data pendaftaran yang dipakai bersama oleh api/mhs/daftar.php dan api/mhs/daftar_cek.php,
 * supaya aplikasi bisa memberi tahu galat per kolom SEBELUM membuka kamera.
 */
require_once __DIR__ . '/validator.php';
require_once __DIR__ . '/pendaftaran_foto.php';

/** Pendaftar wajib melampirkan foto wajah? (verifikasi wajah aktif DAN opsi foto saat daftar aktif) */
function daftar_perlu_foto(): bool
{
    return wajah_wajib() && get_config('daftar_foto_wajib', '1') === '1';
}

/** Data input pendaftaran: dari form multipart (aplikasi) atau JSON (klien lama / uji). */
function daftar_ambil_input(): array
{
    $tipe = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    return str_starts_with($tipe, 'multipart/form-data') || $_POST ? $_POST : api_json_body();
}

/**
 * Validasi isi + cek duplikat. @return array{0:array,1:?array} [data, null] bila lolos, atau [data, [kode HTTP, isi respons]].
 */
function daftar_periksa_input(array $in): array
{
    [$d, $galat] = validasi_pendaftaran($in);
    if ($galat) {
        return [$d, [422, ['status' => 'data_tidak_valid', 'pesan' => implode(' ', array_values($galat)), 'galat' => $galat]]];
    }
    if (!kelas_ada($d['kelas'])) {
        $daftar = q('SELECT nama FROM kelas ORDER BY nama')->fetchAll(PDO::FETCH_COLUMN);
        return [$d, [422, ['status' => 'kelas_tidak_ditemukan', 'galat' => ['kelas' => 'Kelas tidak terdaftar.'],
            'pesan' => 'Kelas tidak terdaftar.' . ($daftar ? ' Kelas yang tersedia: ' . implode(', ', $daftar) . '.' : ' Hubungi admin untuk membuat kelas.')]]];
    }
    if (q('SELECT 1 FROM mahasiswa WHERE nim = ?', [$d['nim']])->fetchColumn()) {
        return [$d, [409, ['status' => 'nim_sudah_terdaftar', 'galat' => ['nim' => 'NIM ini sudah terdaftar.'],
            'pesan' => 'NIM ini sudah terdaftar. Silakan login, atau hubungi admin bila bukan Anda yang mendaftar.']]];
    }
    if (q("SELECT 1 FROM pendaftaran_mhs WHERE nim = ? AND status = 'menunggu'", [$d['nim']])->fetchColumn()) {
        return [$d, [409, ['status' => 'pendaftaran_menunggu', 'galat' => ['nim' => 'Pendaftaran NIM ini sedang diproses.'],
            'pesan' => 'Pendaftaran dengan NIM ini sudah dikirim dan sedang menunggu persetujuan admin. Hasilnya dikirim ke email pendaftar.']]];
    }
    if (q('SELECT 1 FROM mahasiswa WHERE LOWER(email) = ?', [$d['email']])->fetchColumn()
        || q("SELECT 1 FROM pendaftaran_mhs WHERE LOWER(email) = ? AND status = 'menunggu'", [$d['email']])->fetchColumn()) {
        return [$d, [409, ['status' => 'email_sudah_dipakai', 'galat' => ['email' => 'Email ini sudah dipakai.'],
            'pesan' => 'Email ini sudah dipakai akun/pendaftaran lain. Gunakan email Anda sendiri.']]];
    }
    return [$d, null];
}

/** Pesan untuk status penolakan dari layanan AI saat foto diperiksa. */
function daftar_pesan_foto(string $status): array
{
    $pesan = [
        'foto_kurang'     => 'Foto wajah yang terbaca kurang dari ' . AI_FOTO_MIN . '. Ulangi di tempat yang terang dengan wajah terlihat jelas.',
        'tidak_ada_wajah' => 'Wajah tidak terdeteksi pada foto. Ulangi dengan wajah menghadap kamera.',
        'spoof'           => 'Foto terindikasi bukan wajah asli. Gunakan kamera langsung, bukan foto atau layar.',
    ];
    $kode = $status === 'spoof' ? 'spoof_terdeteksi' : ($status !== '' ? $status : 'foto_tidak_valid');
    return [$kode, $pesan[$status] ?? 'Foto tidak dapat diproses.'];
}
