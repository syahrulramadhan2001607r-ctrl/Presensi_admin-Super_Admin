<?php
require_once __DIR__ . '/ai_client.php';
/**
 * Pembantu untuk API aplikasi mahasiswa (Flutter).
 * Dimuat SETELAH includes/api_bootstrap.php (butuh api_out(), q(), dsb.).
 *
 * Autentikasi: header "Authorization: Bearer <token>" (token 64 hex dari api/mhs/login.php).
 */

const MHS_TOKEN_TTL_DAYS   = 30;
const MHS_TOKEN_MAX_AKUN   = 5;   // jumlah perangkat/sesi login sekaligus per mahasiswa
const MHS_FOTO_MAKS        = 3;   // foto per percobaan presensi
const MHS_FOTO_MAKS_BYTES  = 1572864; // 1,5 MB per foto

/** Wajibkan metode HTTP tertentu. */
function api_wajib_metode(string $metode): void
{
    if ($_SERVER['REQUEST_METHOD'] !== $metode) {
        header('Allow: ' . $metode);
        api_out(405, ['status' => 'metode_tidak_diizinkan']);
    }
}

/** Baca body JSON (maks 8 KB); berhenti dengan 400/413 bila tidak valid. */
function api_json_body(): array
{
    $raw = file_get_contents('php://input', false, null, 0, 8193);
    if ($raw === false || strlen($raw) > 8192) {
        api_out(413, ['status' => 'payload_terlalu_besar']);
    }
    $in = json_decode($raw, true);
    if (!is_array($in)) {
        api_out(400, ['status' => 'permintaan_tidak_valid', 'pesan' => 'Body harus berupa JSON.']);
    }
    return $in;
}

/** Ambil token Bearer dari header (kosong bila tidak ada). */
function api_bearer_token(): string
{
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (stripos($h, 'Bearer ') === 0) {
        return trim(substr($h, 7));
    }
    return trim((string)($_SERVER['HTTP_X_DEVICE_TOKEN'] ?? ''));
}

/** Catat aktivitas mahasiswa ke audit_log (tanpa sesi login web). */
function audit_mhs(string $nim, string $aksi, string $target = '', string $hasil = 'berhasil'): void
{
    try {
        q('INSERT INTO audit_log (actor_id, actor_username, aksi, target, hasil, ip) VALUES (?,?,?,?,?,?)', [
            null,
            mb_substr('mhs:' . $nim, 0, 50),
            mb_substr($aksi, 0, 80),
            mb_substr($target, 0, 255),
            mb_substr($hasil, 0, 20),
            client_ip(),
        ]);
    } catch (Throwable $e) {
        // kegagalan audit tidak boleh menghentikan alur utama
    }
}

/**
 * Autentikasi mahasiswa dari token. Mengembalikan baris mahasiswa (+ token_id)
 * atau menghentikan dengan 401 belum_login.
 */
function api_mahasiswa(): array
{
    $token = api_bearer_token();
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        api_out(401, ['status' => 'belum_login']);
    }
    $sekarang = date('Y-m-d H:i:s');
    $row = q('SELECT t.id AS token_id, m.*
              FROM mahasiswa_token t
              JOIN mahasiswa m       ON m.id = t.mahasiswa_id
              JOIN mahasiswa_akun a  ON a.mahasiswa_id = m.id
              WHERE t.token_hash = ? AND t.expires_at > ? AND m.status_aktif = 1',
        [hash('sha256', $token), $sekarang])->fetch();
    if (!$row) {
        api_out(401, ['status' => 'belum_login']);
    }
    q('UPDATE mahasiswa_token SET last_used = ? WHERE id = ?', [$sekarang, $row['token_id']]);
    return $row;
}

/** Data mahasiswa yang aman dikirim ke aplikasi. */
function mhs_profil(array $m): array
{
    $w = wajah_terdaftar_row((int)$m['id']);
    return [
        'nim'             => (string)$m['nim'],
        'nama'            => (string)$m['nama'],
        'kelas'           => (string)$m['kelas'],
        'wajah_terdaftar' => $w !== null,
        'jumlah_foto'     => (int)($w['jumlah_foto'] ?? 0),
        'wajah_wajib'     => wajah_wajib(),
    ];
}

/** Aturan password aplikasi mahasiswa: 6-72 karakter. */
function password_mhs_error(string $pw): ?string
{
    $n = strlen($pw);
    if ($n < 6 || $n > 72) {
        return 'Password harus 6-72 karakter.';
    }
    return null;
}

/** Nama kelas ada di master kelas? */
function kelas_ada(string $kelas): bool
{
    return $kelas !== '' && (bool)q('SELECT 1 FROM kelas WHERE nama = ?', [$kelas])->fetchColumn();
}

/** Mata kuliah (baris) yang diambil kelas ini. */
function matakuliah_kelas_ini(string $kelas): array
{
    return q('SELECT mk.* FROM matakuliah mk JOIN matakuliah_kelas k ON k.matakuliah_id = mk.id WHERE k.kelas = ? ORDER BY mk.nama', [$kelas])->fetchAll();
}

/** Boleh mahasiswa ini mengikuti sesi tersebut? (kelas cocok, atau sesi semua-kelas milik mata kuliah kelasnya) */
function mhs_boleh_sesi(array $s, array $m): bool
{
    if ((int)$s['status_aktif'] !== 1) {
        return false;
    }
    if ($s['kelas'] !== '') {
        return $s['kelas'] === $m['kelas'];
    }
    if (empty($s['matakuliah_id'])) {
        return true;
    }
    return (bool)q('SELECT 1 FROM matakuliah_kelas WHERE matakuliah_id = ? AND kelas = ?', [(int)$s['matakuliah_id'], $m['kelas']])->fetchColumn();
}

/** Satu baris sesi menjadi JSON untuk aplikasi. $p = baris presensi mahasiswa pada sesi ini (atau null). */
/** Area absen sesi untuk aplikasi (null = memakai area bawaan server / tanpa batas). */
function wilayah_json(array $s): ?array
{
    $w = wilayah_by_id(isset($s['wilayah_id']) ? (int)$s['wilayah_id'] : null);
    if ($w === null) {
        return null;
    }
    return ['id' => (int)$w['id'], 'nama' => (string)$w['nama'], 'lat' => (float)$w['lat'], 'lng' => (float)$w['lng'], 'radius_m' => (int)$w['radius_m']];
}

function sesi_json(array $s, ?array $p, string $namaMk = ''): array
{
    $hadir = $p !== null && in_array($p['status'], STATUS_HADIR, true);
    return [
        'id'              => (int)$s['id'],
        'matakuliah_id'   => $s['matakuliah_id'] === null ? null : (int)$s['matakuliah_id'],
        'matakuliah'      => $namaMk,
        'pertemuan_ke'    => $s['pertemuan_ke'] === null ? null : (int)$s['pertemuan_ke'],
        'nama'            => (string)$s['nama'],
        'tanggal'         => substr((string)$s['tanggal'], 0, 10),
        'jam_mulai'       => jam_hm($s['jam_mulai']),
        'jam_selesai'     => jam_hm($s['jam_selesai']),
        'batas_tepat_waktu' => date('H:i', batas_tepat_waktu($s)),
        'kelas'           => (string)$s['kelas'],
        'status'          => sesi_status($s),
        'sisa_detik'      => sisa_detik_sesi($s),
        'mulai_dalam_detik' => mulai_dalam_detik($s),
        'terkunci'        => galat_urutan_absensi($s) !== null,
        'pesan_terkunci'  => galat_urutan_absensi($s),
        'sudah_presensi'  => $hadir,
        'status_presensi' => $p['status'] ?? null,
        'waktu_presensi'  => $hadir ? date('c', strtotime($p['waktu'])) : null,
        'wilayah'         => wilayah_json($s),
    ];
}
