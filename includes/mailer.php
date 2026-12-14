<?php
require_once __DIR__ . '/validator.php';
/**
 * Pengirim email tanpa pustaka luar (tidak perlu Composer).
 *
 * Urutan transport:
 *  1. Mode berkas  : bila variabel lingkungan PRESENSI_MAIL_DIR diisi, email ditulis sebagai berkas .eml (untuk uji/pengembangan).
 *  2. SMTP         : bila Konfigurasi > Email > Server SMTP diisi (mis. smtp.gmail.com:587 + STARTTLS + App Password).
 *  3. mail() PHP   : cadangan bila SMTP kosong (di XAMPP biasanya perlu sendmail dikonfigurasi dulu).
 *
 * Semua fungsi kirim mengembalikan [bool berhasil, string pesan galat]. Kegagalan kirim tidak pernah melempar
 * pengecualian, supaya persetujuan/penolakan tetap tersimpan walau email gagal (admin dapat "Kirim ulang").
 */

function email_konfig(): array
{
    $port = (int)get_config('smtp_port', '587');
    $enk  = get_config('smtp_enkripsi', 'tls');
    $user = get_config('smtp_user', '');
    $dari = trim(get_config('email_pengirim', ''));
    if ($dari === '' && validasi_email_format($user) === null) {
        $dari = $user;
    }
    return [
        'host' => trim(get_config('smtp_host', '')),
        'port' => ($port >= 1 && $port <= 65535) ? $port : 587,
        'enkripsi' => in_array($enk, ['tls', 'ssl', 'none'], true) ? $enk : 'tls',
        'user' => $user,
        'pass' => get_config('smtp_pass', ''),
        'dari' => $dari !== '' ? $dari : 'noreply@localhost.localdomain',
        'nama' => trim((string)preg_replace('/[\r\n]+/', ' ', get_config('email_nama_pengirim', ''))) ?: APP_NAME,
    ];
}

/** Hapus CR/LF agar tidak bisa menyisipkan header tambahan (header injection). */
function email_bersih_header(string $s): string
{
    return trim((string)preg_replace('/[\r\n\x00]+/', ' ', $s));
}

function email_header_utf8(string $s): string
{
    $s = email_bersih_header($s);
    return preg_match('/[^\x20-\x7e]/', $s) ? mb_encode_mimeheader($s, 'UTF-8', 'B', "\r\n") : $s;
}

/** Susun pesan MIME multipart/alternative (teks + HTML). */
function email_susun(string $ke, string $namaKe, string $subjek, string $teks, string $html, array $k): array
{
    $batas = 'b' . bin2hex(random_bytes(12));
    $domain = explode('@', $k['dari'])[1] ?? 'localhost';
    $kepala = [
        'Date: ' . date('r'),
        'From: ' . email_header_utf8($k['nama']) . ' <' . email_bersih_header($k['dari']) . '>',
        'To: ' . ($namaKe !== '' ? email_header_utf8($namaKe) . ' ' : '') . '<' . email_bersih_header($ke) . '>',
        'Subject: ' . email_header_utf8($subjek),
        'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . $domain . '>',
        'MIME-Version: 1.0',
        'Content-Type: multipart/alternative; boundary="' . $batas . '"',
        'X-Auto-Response-Suppress: All',
    ];
    $bagian = function (string $tipe, string $isi) use ($batas): string {
        return '--' . $batas . "\r\nContent-Type: $tipe; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($isi), 76, "\r\n");
    };
    $badan = $bagian('text/plain', $teks) . $bagian('text/html', $html) . '--' . $batas . "--\r\n";
    return [implode("\r\n", $kepala), $badan];
}

/** Kirim satu email. $namaKe boleh kosong. */
function kirim_email(string $ke, string $namaKe, string $subjek, string $teks, string $html): array
{
    $ke = trim($ke);
    if (validasi_email_format($ke) !== null) {
        return [false, 'Alamat email tujuan tidak valid.'];
    }
    $k = email_konfig();
    [$kepala, $badan] = email_susun($ke, $namaKe, $subjek, $teks, $html, $k);

    // 1. Mode berkas (uji / pengembangan)
    $dir = getenv('PRESENSI_MAIL_DIR') ?: '';
    if ($dir !== '') {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            return [false, 'Folder email uji tidak dapat dibuat.'];
        }
        $t = microtime(true);
        $nama = $dir . '/' . date('Ymd-His', (int)$t) . sprintf('-%06d-', (int)(($t - floor($t)) * 1000000)) . bin2hex(random_bytes(2)) . '.eml';
        return @file_put_contents($nama, $kepala . "\r\n\r\n" . $badan) !== false ? [true, ''] : [false, 'Gagal menulis berkas email uji.'];
    }

    // 2. SMTP
    if ($k['host'] !== '') {
        return email_smtp($k, $ke, $kepala, $badan);
    }

    // 3. mail() bawaan PHP
    if (!function_exists('mail')) {
        return [false, 'Server email belum diatur. Isi Konfigurasi > Email di panel Super Admin.'];
    }
    // mail() menambah header To & Subject sendiri; pisahkan dari $kepala
    $tanpa = preg_grep('/^(To|Subject):/i', explode("\r\n", $kepala), PREG_GREP_INVERT);
    $ok = @mail($ke, email_header_utf8($subjek), $badan, implode("\r\n", $tanpa));
    return $ok ? [true, ''] : [false, 'mail() PHP gagal. Atur server SMTP di Konfigurasi > Email.'];
}

/** Baca balasan SMTP (mendukung baris lanjutan "250-..."). Mengembalikan [kode, teks]. */
function smtp_baca($s): array
{
    $teks = '';
    while (($baris = fgets($s, 1024)) !== false) {
        $teks .= $baris;
        if (strlen($baris) < 4 || $baris[3] === ' ') {
            break;
        }
    }
    return [(int)substr($teks, 0, 3), trim($teks)];
}

function smtp_perintah($s, string $cmd, array $kodeOk): array
{
    if ($cmd !== '') {
        fwrite($s, $cmd . "\r\n");
    }
    [$kode, $teks] = smtp_baca($s);
    return [in_array($kode, $kodeOk, true), $teks];
}

function email_smtp(array $k, string $ke, string $kepala, string $badan): array
{
    $alamat = ($k['enkripsi'] === 'ssl' ? 'ssl://' : 'tcp://') . $k['host'] . ':' . $k['port'];
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $s = @stream_socket_client($alamat, $no, $str, 10, STREAM_CLIENT_CONNECT, $ctx);
    if (!$s) {
        return [false, "Tidak dapat terhubung ke {$k['host']}:{$k['port']} ($str)."];
    }
    stream_set_timeout($s, 15);
    try {
        [$ok, $t] = smtp_perintah($s, '', [220]);
        if (!$ok) {
            return [false, 'Server SMTP menolak koneksi: ' . $t];
        }
        $helo = preg_replace('/[^a-z0-9.\-]/i', '', gethostname() ?: 'localhost') ?: 'localhost';
        [$ok, $t] = smtp_perintah($s, 'EHLO ' . $helo, [250]);
        if (!$ok) {
            return [false, 'EHLO ditolak: ' . $t];
        }
        if ($k['enkripsi'] === 'tls') {
            [$ok, $t] = smtp_perintah($s, 'STARTTLS', [220]);
            if (!$ok || !@stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                return [false, 'STARTTLS gagal. Periksa port (biasanya 587) dan pengaturan enkripsi.'];
            }
            [$ok, $t] = smtp_perintah($s, 'EHLO ' . $helo, [250]);
            if (!$ok) {
                return [false, 'EHLO setelah STARTTLS ditolak: ' . $t];
            }
        }
        if ($k['user'] !== '') {
            [$ok, $t] = smtp_perintah($s, 'AUTH LOGIN', [334]);
            if ($ok) {
                [$ok, $t] = smtp_perintah($s, base64_encode($k['user']), [334]);
            }
            if ($ok) {
                [$ok, $t] = smtp_perintah($s, base64_encode($k['pass']), [235]);
            }
            if (!$ok) {
                return [false, 'Login SMTP ditolak. Periksa username/password (Gmail: pakai App Password). ' . $t];
            }
        }
        [$ok, $t] = smtp_perintah($s, 'MAIL FROM:<' . email_bersih_header($k['dari']) . '>', [250]);
        if (!$ok) {
            return [false, 'Pengirim ditolak: ' . $t];
        }
        [$ok, $t] = smtp_perintah($s, 'RCPT TO:<' . email_bersih_header($ke) . '>', [250, 251]);
        if (!$ok) {
            return [false, 'Penerima ditolak server: ' . $t];
        }
        [$ok, $t] = smtp_perintah($s, 'DATA', [354]);
        if (!$ok) {
            return [false, 'DATA ditolak: ' . $t];
        }
        // dot-stuffing: baris yang diawali "." digandakan
        $isi = preg_replace('/^\./m', '..', $kepala . "\r\n\r\n" . $badan);
        fwrite($s, $isi . "\r\n.\r\n");
        [$kode, $t] = smtp_baca($s);
        if ($kode !== 250) {
            return [false, 'Server menolak isi email: ' . $t];
        }
        smtp_perintah($s, 'QUIT', [221]);
        return [true, ''];
    } finally {
        @fclose($s);
    }
}

// ------------------------------------------------------------------ Templat surat

/** Bungkus HTML surat. Semua isi dinamis HARUS sudah di-escape dengan e(). */
function email_bungkus(string $judul, string $isiHtml): string
{
    return '<!DOCTYPE html><html lang="id"><body style="margin:0;background:#f4f7fa;font-family:Arial,Helvetica,sans-serif;color:#1b2a38">'
        . '<div style="max-width:560px;margin:0 auto;padding:24px 16px">'
        . '<div style="background:#0b6fa8;color:#fff;padding:18px 24px;border-radius:12px 12px 0 0;font-size:18px;font-weight:bold">' . e(APP_NAME) . '<div style="font-size:12px;font-weight:normal;opacity:.9;margin-top:2px">' . e(APP_INSTITUSI) . '</div></div>'
        . '<div style="background:#fff;padding:24px;border:1px solid #e3eaf0;border-top:0;border-radius:0 0 12px 12px;line-height:1.55;font-size:15px">'
        . '<h2 style="margin:0 0 14px;font-size:18px">' . e($judul) . '</h2>' . $isiHtml
        . '<p style="margin:22px 0 0;color:#5b6b7a;font-size:12px">Email ini dikirim otomatis. Jangan membalas email ini. '
        . 'Jika Anda tidak merasa mendaftar, abaikan saja.</p></div></div></body></html>';
}

/** Surat pendaftaran DISETUJUI. $p = baris pendaftaran_mhs. Mengembalikan [subjek, teks, html]. */
function email_surat_diterima(array $p): array
{
    $subjek = 'Pendaftaran Anda disetujui - ' . APP_NAME;
    $teks = "Halo {$p['nama']},\n\nPendaftaran akun {$p['nim']} (kelas {$p['kelas']}) di " . APP_NAME . " telah DISETUJUI admin.\n"
        . "Silakan buka aplikasi dan masuk memakai NIM serta password yang Anda buat saat mendaftar.\n"
        . "Setelah masuk, daftarkan wajah Anda sekali dari beranda sebelum melakukan presensi.\n\nSalam,\nAdmin Akademik\n";
    $html = email_bungkus('Pendaftaran disetujui',
        '<p>Halo <b>' . e($p['nama']) . '</b>,</p>'
        . '<p>Pendaftaran akun Anda telah <b style="color:#17702d">disetujui</b>.</p>'
        . '<table style="border-collapse:collapse;margin:8px 0 14px"><tr><td style="padding:3px 14px 3px 0;color:#5b6b7a">NIM</td><td><b>' . e($p['nim']) . '</b></td></tr>'
        . '<tr><td style="padding:3px 14px 3px 0;color:#5b6b7a">Kelas</td><td><b>' . e($p['kelas']) . '</b></td></tr></table>'
        . '<p>Silakan buka aplikasi dan masuk memakai <b>NIM</b> serta <b>password yang Anda buat saat mendaftar</b>. '
        . 'Setelah masuk, daftarkan wajah Anda sekali dari beranda sebelum melakukan presensi.</p>');
    return [$subjek, $teks, $html];
}

/** Surat pendaftaran DITOLAK. */
function email_surat_ditolak(array $p): array
{
    $subjek = 'Pendaftaran Anda belum dapat disetujui - ' . APP_NAME;
    $alasan = (string)($p['alasan_tolak'] ?? '');
    $teks = "Halo {$p['nama']},\n\nMohon maaf, pendaftaran akun {$p['nim']} di " . APP_NAME . " belum dapat disetujui.\n"
        . "Alasan: $alasan\n\nAnda dapat mendaftar kembali dengan data yang benar, atau menghubungi admin akademik bila ada pertanyaan.\n\nSalam,\nAdmin Akademik\n";
    $html = email_bungkus('Pendaftaran belum dapat disetujui',
        '<p>Halo <b>' . e($p['nama']) . '</b>,</p>'
        . '<p>Mohon maaf, pendaftaran akun dengan NIM <b>' . e($p['nim']) . '</b> <b style="color:#a02525">belum dapat disetujui</b>.</p>'
        . '<div style="background:#fdeeee;border-left:4px solid #d64545;padding:10px 14px;margin:10px 0;border-radius:4px"><b>Alasan:</b> ' . e($alasan) . '</div>'
        . '<p>Anda dapat mendaftar kembali dengan data yang benar, atau menghubungi admin akademik bila ada pertanyaan.</p>');
    return [$subjek, $teks, $html];
}
