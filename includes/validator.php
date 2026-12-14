<?php
/**
 * Validator pendaftaran mahasiswa (email, NIM, nama, kelas, password).
 * Dipakai API (api/mhs/daftar.php), panel admin, dan halaman Konfigurasi.
 * Semua fungsi mengembalikan null bila valid, atau pesan galat (string) bila tidak.
 * Aturan yang sama dicerminkan di aplikasi Flutter (lib/validator.dart) hanya untuk kenyamanan;
 * server tetap menjadi penentu.
 */

/** Domain email sekali-pakai yang ditolak. Tambahkan sesuai kebutuhan. */
const EMAIL_DOMAIN_DITOLAK = [
    'mailinator.com', 'guerrillamail.com', 'guerrillamail.net', '10minutemail.com', 'tempmail.com', 'temp-mail.org',
    'yopmail.com', 'trashmail.com', 'sharklasers.com', 'getnada.com', 'throwawaymail.com', 'maildrop.cc', 'dispostable.com',
];

/** Huruf kecil + buang spasi tepi. Dipakai untuk menyimpan dan membandingkan email. */
function email_normal(string $email): string
{
    return mb_strtolower(trim($email), 'UTF-8');
}

/** Format email saja (tanpa aturan domain kampus / MX). Dipakai juga untuk email pengirim. */
function validasi_email_format(string $email): ?string
{
    $email = trim($email);
    if ($email === '') {
        return 'Email wajib diisi.';
    }
    if (strlen($email) > 120) {
        return 'Email maksimal 120 karakter.';
    }
    if (preg_match('/[\x00-\x20\x7f<>(),;:\\\\"\[\]]/', $email)) {
        return 'Email tidak boleh mengandung spasi atau karakter khusus.';
    }
    if (substr_count($email, '@') !== 1 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return 'Format email tidak valid, contoh: nama@kampus.ac.id.';
    }
    [$lokal, $domain] = explode('@', $email);
    if (strlen($lokal) > 64 || $lokal[0] === '.' || substr($lokal, -1) === '.') {
        return 'Bagian sebelum @ pada email tidak valid.';
    }
    // domain: label huruf/angka/minus, minimal dua label, TLD huruf 2-24
    if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/i', $domain)) {
        return 'Domain email tidak valid.';
    }
    return null;
}

/**
 * Validasi email pendaftar: format + domain sekali-pakai + (opsional) domain kampus + (opsional) cek MX.
 * Pengaturan dari Super Admin: email_domain_diizinkan (daftar dipisah koma), email_cek_mx (1/0).
 */
function validasi_email(string $email): ?string
{
    if (($e = validasi_email_format($email)) !== null) {
        return $e;
    }
    $domain = explode('@', email_normal($email))[1];
    if (in_array($domain, EMAIL_DOMAIN_DITOLAK, true)) {
        return 'Email sekali-pakai tidak diterima. Gunakan email aktif milik Anda.';
    }
    $izin = array_filter(array_map('trim', explode(',', mb_strtolower(get_config('email_domain_diizinkan', ''), 'UTF-8'))));
    if ($izin) {
        $cocok = false;
        foreach ($izin as $d) {
            $d = ltrim($d, '@.');
            if ($domain === $d || (substr($domain, -strlen($d) - 1) === '.' . $d)) {
                $cocok = true;
                break;
            }
        }
        if (!$cocok) {
            return 'Gunakan email dengan domain: ' . implode(', ', array_map(fn($d) => '@' . ltrim($d, '@.'), $izin)) . '.';
        }
    }
    if (get_config('email_cek_mx', '0') === '1' && function_exists('checkdnsrr')) {
        if (!checkdnsrr($domain . '.', 'MX') && !checkdnsrr($domain . '.', 'A')) {
            return 'Domain email tidak ditemukan. Periksa penulisan email Anda.';
        }
    }
    return null;
}

function validasi_nim(string $nim): ?string
{
    if ($nim === '') {
        return 'NIM wajib diisi.';
    }
    if (!preg_match('/^[0-9]{5,20}$/', $nim)) {
        return 'NIM harus berupa angka 5-20 digit.';
    }
    return null;
}

function validasi_nama(string $nama): ?string
{
    $n = mb_strlen($nama);
    if ($n === 0) {
        return 'Nama wajib diisi.';
    }
    if ($n < 3 || $n > 100) {
        return 'Nama harus 3-100 karakter.';
    }
    if (!preg_match('/^[\p{L}][\p{L} .\'\-]*$/u', $nama)) {
        return 'Nama hanya boleh berisi huruf, spasi, titik, apostrof, atau tanda hubung.';
    }
    return null;
}

function validasi_kelas_format(string $kelas): ?string
{
    if ($kelas === '') {
        return 'Kelas wajib diisi.';
    }
    if (mb_strlen($kelas) > 50 || !preg_match('/^[A-Z0-9][A-Z0-9 ._\-]*$/', $kelas)) {
        return 'Nama kelas tidak valid, contoh: IK24-A.';
    }
    return null;
}

/** Password pendaftar: 8-72 karakter, ada huruf dan angka, tidak sama dengan NIM atau bagian depan email. */
function validasi_password_daftar(string $pw, string $nim = '', string $email = ''): ?string
{
    if (strlen($pw) > 72) {
        return 'Password maksimal 72 karakter.';
    }
    if (($e = password_error($pw)) !== null) {
        return $e;
    }
    if ($nim !== '' && $pw === $nim) {
        return 'Password tidak boleh sama dengan NIM.';
    }
    if ($email !== '' && strcasecmp($pw, explode('@', $email)[0]) === 0) {
        return 'Password tidak boleh sama dengan bagian depan email.';
    }
    return null;
}

/** Alasan penolakan dari admin: 5-200 karakter. */
function validasi_alasan_tolak(string $alasan): ?string
{
    $n = mb_strlen($alasan);
    if ($n < 5 || $n > 200) {
        return 'Alasan penolakan wajib diisi (5-200 karakter) karena akan dikirim ke mahasiswa.';
    }
    return null;
}

/**
 * Bersihkan + validasi seluruh input pendaftaran.
 * Mengembalikan [data bersih, galat per kolom]. Galat kosong = lolos.
 * Pemeriksaan ke database (kelas ada, NIM/email sudah dipakai) dilakukan pemanggil.
 */
function validasi_pendaftaran(array $in): array
{
    $d = [
        'nim'      => trim((string)($in['nim'] ?? '')),
        'nama'     => trim((string)preg_replace('/\s+/u', ' ', (string)($in['nama'] ?? ''))),
        'kelas'    => mb_strtoupper(trim((string)preg_replace('/\s+/u', ' ', (string)($in['kelas'] ?? ''))), 'UTF-8'),
        'email'    => email_normal((string)($in['email'] ?? '')),
        'password' => (string)($in['password'] ?? ''),
    ];
    $galat = [];
    foreach ([
        'nim'      => validasi_nim($d['nim']),
        'nama'     => validasi_nama($d['nama']),
        'email'    => validasi_email($d['email']),
        'kelas'    => validasi_kelas_format($d['kelas']),
        'password' => validasi_password_daftar($d['password'], $d['nim'], $d['email']),
    ] as $kolom => $pesan) {
        if ($pesan !== null) {
            $galat[$kolom] = $pesan;
        }
    }
    return [$d, $galat];
}
